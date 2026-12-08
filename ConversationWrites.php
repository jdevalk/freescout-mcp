<?php

namespace Modules\Mcp;

use App\Conversation;
use App\Customer;
use App\Events\UserAddedNote;
use App\Events\UserCreatedThreadDraft;
use App\Events\UserReplied;
use App\Folder;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use stdClass;

class ConversationWrites
{
    public function definitions()
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $string = ['type' => 'string', 'minLength' => 1];
        $body = $string + ['maxLength' => 10000, 'description' => 'Plain text.'];
        $email = $string + ['format' => 'email', 'maxLength' => 191];
        $confirm = ['type' => 'boolean', 'enum' => [true]];

        return [
            $this->definition('create_conversation', 'Create an active email conversation with an internal opening note.', [
                'mailbox_id' => $id,
                'customer_email' => $email,
                'subject' => $string + ['maxLength' => 998],
                'body' => $body,
            ]),
            $this->definition('add_note', 'Add a published internal note.', ['conversation_id' => $id, 'body' => $body]),
            $this->definition('draft_reply', 'Save a customer reply draft for review in FreeScout.', ['conversation_id' => $id, 'body' => $body]),
            $this->definition('send_reply', 'Publish and queue an MCP-created reply draft for email delivery to the confirmed recipient.', [
                'conversation_id' => $id, 'thread_id' => $id, 'recipient' => $email, 'confirm' => $confirm,
            ], true),
            $this->definition('change_status', 'Change the conversation status.', [
                'conversation_id' => $id, 'status' => $string + ['enum' => array_values(Conversation::getStatuses())],
            ], false, true),
            $this->definition('assign_conversation', 'Set the assignee. Use 0 to unassign.', [
                'conversation_id' => $id, 'user_id' => ['type' => 'integer', 'minimum' => 0],
            ], false, true),
            $this->definition('set_conversation_tags', 'Replace all tags on a conversation. Use an empty array to clear them.', [
                'conversation_id' => $id,
                'tags' => ['type' => 'array', 'maxItems' => 50, 'uniqueItems' => true, 'items' => $string + ['maxLength' => 100]],
            ], true, true, true),
            $this->definition('move_conversation', 'Move the conversation to another mailbox.', [
                'conversation_id' => $id, 'mailbox_id' => $id,
            ], false, true),
            $this->definition('merge_conversations', 'Move the source conversation’s threads into the target and put the source in Deleted.', [
                'source_id' => $id, 'target_id' => $id, 'confirm' => $confirm,
            ], true),
            $this->definition('delete_conversation', 'Move the conversation to FreeScout’s recoverable Deleted folder.', [
                'conversation_id' => $id, 'confirm' => $confirm,
            ], true, true),
        ];
    }

    private function definition($name, $description, array $properties, $destructive = false, $idempotent = false, $external = false)
    {
        if (!$external) {
            $properties['request_id'] = [
                'type' => 'string', 'minLength' => 1, 'maxLength' => 128,
                'description' => 'Reuse this ID when retrying the same write.',
            ];
        }

        return [
            'name' => $name,
            'description' => $description,
            'annotations' => ['destructiveHint' => $destructive, 'idempotentHint' => $idempotent, 'openWorldHint' => $external || $name === 'send_reply'],
            'inputSchema' => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false],
        ];
    }

    public function call(User $user, $name, stdClass $arguments)
    {
        if ($name === 'set_conversation_tags') {
            $conversation = $this->conversation($user, $arguments->conversation_id, 'update', false);
            return app(ConversationTags::class)->replace($user, $conversation, $arguments->tags);
        }

        $key = hash('sha256', $arguments->request_id);
        $payload = (array) $arguments;
        ksort($payload);
        $fingerprint = hash('sha256', json_encode([$name, $payload]));

        return DB::transaction(function () use ($user, $name, $arguments, $key, $fingerprint) {
            // Serialize retries by this actor and reload their account before changing data.
            $user = User::where('id', $user->id)->lockForUpdate()->first();
            if (!$user || !$user->isActive()) {
                throw new InvalidArgumentException('User unavailable.');
            }

            $requests = DB::table('mcp_write_requests')->where('user_id', $user->id);
            $previous = (clone $requests)->where('request_key', $key)->first();
            if ($previous) {
                if ($previous->payload_hash !== $fingerprint) {
                    throw new InvalidArgumentException('That request_id already belongs to a different write.');
                }
                return json_decode($previous->result, true);
            }

            // Give FreeScout observers and module hooks the OAuth actor for this request.
            $auth = auth();
            $driver = $auth->getDefaultDriver();
            $auth->guard('mcp-write')->setUser($user);
            $auth->shouldUse('mcp-write');
            try {
                $result = $this->execute($user, $name, $arguments);
            } finally {
                $auth->shouldUse($driver);
            }

            $requests->insert([
                'user_id' => $user->id, 'request_key' => $key, 'payload_hash' => $fingerprint,
                'result' => json_encode($result), 'created_at' => time(),
            ]);

            return $result;
        });
    }

    private function execute(User $user, $name, stdClass $arguments)
    {
        if ($name === 'create_conversation') {
            return $this->create($user, $arguments);
        }
        if ($name === 'merge_conversations') {
            return $this->merge($user, $arguments->source_id, $arguments->target_id);
        }

        $permission = $name === 'delete_conversation' ? 'delete' : 'update';
        $conversation = $this->conversation($user, $arguments->conversation_id, $permission);

        switch ($name) {
            case 'add_note':
                return $this->addNote($user, $conversation, $arguments->body);
            case 'draft_reply':
                return $this->draft($user, $conversation, $arguments->body);
            case 'send_reply':
                return $this->send($user, $conversation, $arguments);
            case 'change_status':
                $status = array_search($arguments->status, Conversation::getStatuses(), true);
                if ($conversation->status != $status) {
                    $conversation->changeStatus($status, $user);
                }
                return ['conversation_id' => $conversation->id, 'status' => Conversation::statusCode($conversation->status)];
            case 'assign_conversation':
                $assignee = $arguments->user_id ? User::find($arguments->user_id) : null;
                if ($arguments->user_id && (!$assignee || !$assignee->isActive() || !$this->canViewMailbox($assignee, $conversation->mailbox))) {
                    throw new InvalidArgumentException('Assignee unavailable in this mailbox.');
                }
                if ($conversation->user_id != ($assignee->id ?? null)) {
                    $conversation->changeUser($assignee->id ?? Conversation::USER_UNASSIGNED, $user);
                }
                return ['conversation_id' => $conversation->id, 'user_id' => $conversation->user_id];
            case 'move_conversation':
                $mailbox = $this->mailbox($user, $arguments->mailbox_id);
                if ($conversation->mailbox_id != $mailbox->id) {
                    $conversation->moveToMailbox($mailbox, $user);
                }
                return ['conversation_id' => $conversation->id, 'mailbox_id' => $conversation->mailbox_id];
            case 'delete_conversation':
                $conversation->deleteToFolder($user);
                return ['conversation_id' => $conversation->id, 'state' => 'deleted'];
        }

        throw new InvalidArgumentException('Unknown write tool.');
    }

    private function conversation(User $user, $id, $permission, $lock = true)
    {
        $query = Conversation::where('state', Conversation::STATE_PUBLISHED);
        $conversation = ($lock ? $query->lockForUpdate() : $query)->find($id);
        if (!$conversation || Gate::forUser($user)->denies($permission, $conversation)) {
            throw new InvalidArgumentException('Conversation unavailable.');
        }

        return $conversation;
    }

    private function mailbox(User $user, $id)
    {
        $mailbox = Mailbox::find($id);
        if (!$mailbox || !$this->canViewMailbox($user, $mailbox)) {
            throw new InvalidArgumentException('Mailbox unavailable.');
        }

        return $mailbox;
    }

    private function canViewMailbox(User $user, Mailbox $mailbox)
    {
        return Gate::forUser($user)->allows('view', $mailbox);
    }

    private function create(User $user, stdClass $arguments)
    {
        $mailbox = $this->mailbox($user, $arguments->mailbox_id);
        $subject = trim(strip_tags($arguments->subject));
        if ($subject === '' || preg_match('/[\r\n]/', $subject)) {
            throw new InvalidArgumentException('A single-line subject is required.');
        }

        $email = strtolower($arguments->customer_email);
        $customer = Customer::create($email);
        if (!$customer) {
            throw new InvalidArgumentException('Customer email unavailable.');
        }

        $conversation = new Conversation();
        $conversation->mailbox_id = $mailbox->id;
        $conversation->type = Conversation::TYPE_EMAIL;
        $conversation->source_via = Conversation::PERSON_USER;
        $conversation->source_type = Conversation::SOURCE_TYPE_API;
        $conversation->customer_id = $customer->id;
        $conversation->customer_email = $email;
        $conversation->created_by_user_id = $user->id;
        $conversation->subject = $subject;
        $conversation->state = Conversation::STATE_PUBLISHED;
        $conversation->status = Conversation::STATUS_ACTIVE;
        $conversation->preview = '';
        $conversation->updateFolder($mailbox);
        $conversation->save();

        return $this->addNote($user, $conversation, $arguments->body, true);
    }

    private function addNote(User $user, Conversation $conversation, $body, $first = false)
    {
        $thread = Thread::create($conversation, Thread::TYPE_NOTE, $this->html($body), [
            'source_via' => Thread::PERSON_USER,
            'source_type' => Thread::SOURCE_TYPE_API,
            'created_by_user_id' => $user->id,
            'user_id' => $conversation->user_id,
            'customer_id' => $conversation->customer_id,
        ], false);
        $thread->first = $first;
        $thread->save();
        $conversation->mailbox->updateFoldersCounters();
        event(new UserAddedNote($conversation, $thread));
        \Eventy::action('conversation.note_added', $conversation, $thread);

        return ['conversation_id' => $conversation->id, 'thread_id' => $thread->id, 'number' => $conversation->number];
    }

    private function draft(User $user, Conversation $conversation, $body)
    {
        $recipient = $conversation->customer_email;
        if (!$conversation->isEmail() || !$conversation->customer || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('This conversation has no email recipient.');
        }

        $thread = Thread::create($conversation, Thread::TYPE_MESSAGE, $this->html($body), [
            'source_via' => Thread::PERSON_USER,
            'source_type' => Thread::SOURCE_TYPE_API,
            'created_by_user_id' => $user->id,
            'user_id' => $user->id,
            'customer_id' => $conversation->customer_id,
        ], false);
        $thread->state = Thread::STATE_DRAFT;
        $thread->setTo($recipient);
        $thread->setMeta('mcp_reply_draft', hash('sha256', $thread->body));
        $thread->save();

        $conversation->addToFolder(Folder::TYPE_DRAFTS);
        event(new UserCreatedThreadDraft($conversation, $thread));

        return ['conversation_id' => $conversation->id, 'thread_id' => $thread->id, 'recipient' => $recipient, 'state' => 'draft'];
    }

    private function send(User $user, Conversation $conversation, stdClass $arguments)
    {
        $thread = $conversation->threads()->lockForUpdate()->find($arguments->thread_id);
        if (!$thread || $thread->state != Thread::STATE_DRAFT || $thread->type != Thread::TYPE_MESSAGE
            || $thread->created_by_user_id != $user->id || !$conversation->isEmail() || !$conversation->customer
            || $thread->customer_id != $conversation->customer_id || $thread->has_attachments
            || $thread->getCcArray() || $thread->getBccArray()
            || $thread->getMeta('mcp_reply_draft') !== hash('sha256', $thread->body)
            || $thread->getToArray() !== [$arguments->recipient]
            || $conversation->customer_email !== $arguments->recipient) {
            throw new InvalidArgumentException('An unchanged draft and matching customer recipient are required.');
        }

        $thread->user_id = $conversation->user_id;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->status = $conversation->status;
        $thread->created_at = now();
        $thread->save();

        $conversation->threads_count++;
        $conversation->setPreview($thread->body);
        $conversation->setLastReplyAt(date('Y-m-d H:i:s'), Conversation::PERSON_USER);
        $conversation->last_reply_from = Conversation::PERSON_USER;
        $conversation->user_updated_at = now();
        $conversation->save();
        $conversation->maybeRemoveFromDrafts();

        event(new UserReplied($conversation, $thread));
        \Eventy::action('conversation.user_replied_can_undo', $conversation, $thread);
        \Helper::backgroundAction('conversation.user_replied', [$conversation, $thread], now()->addSeconds(Conversation::UNDO_TIMOUT));

        return ['conversation_id' => $conversation->id, 'thread_id' => $thread->id, 'state' => 'published'];
    }

    private function merge(User $user, $sourceId, $targetId)
    {
        if ($sourceId === $targetId) {
            throw new InvalidArgumentException('Choose two different conversations.');
        }

        $conversations = Conversation::whereIn('id', [$sourceId, $targetId])
            ->where('state', Conversation::STATE_PUBLISHED)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $source = $conversations->get($sourceId);
        $target = $conversations->get($targetId);
        $gate = Gate::forUser($user);
        if (!$source || !$target || $gate->denies('update', $target) || $gate->denies('update', $source) || $gate->denies('delete', $source)) {
            throw new InvalidArgumentException('Conversation unavailable.');
        }

        $target->mergeConversations($source, $user);

        return ['conversation_id' => $target->id, 'merged_conversation_id' => $source->id];
    }

    private function html($body)
    {
        return nl2br(e($body), false);
    }
}
