<?php

namespace Modules\Mcp;

use App\Conversation;
use App\Customer;
use App\Email;
use App\Events\UserAddedNote;
use App\Events\UserCreatedConversation;
use App\Events\UserCreatedConversationDraft;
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
        $cc = ['cc' => [
            'type' => 'array', 'maxItems' => 20, 'uniqueItems' => true, 'items' => $email,
            'description' => 'Explicit CC addresses. Defaults to none. Repeat the draft’s returned list in order when sending.',
        ]];
        $newConversation = [
            'mailbox_id' => $id,
            'customer_email' => $email,
            'subject' => $string + ['maxLength' => 998],
            'body' => $body,
        ];
        $confirm = ['type' => 'boolean', 'enum' => [true]];

        return [
            $this->definition('create_conversation', 'Create an active email conversation with an internal opening note.', $newConversation),
            $this->definition('draft_conversation', 'Draft a new outbound email for review. Use send_reply to confirm and send it.', $newConversation, false, false, false, $cc),
            $this->definition('add_note', 'Add a published internal note.', ['conversation_id' => $id, 'body' => $body]),
            $this->definition('draft_reply', 'Save a customer reply draft for review in FreeScout.', ['conversation_id' => $id, 'body' => $body], false, false, false, $cc),
            $this->definition('send_reply', 'Publish and queue an unchanged MCP reply or outbound draft. Confirm the recipient and all CC addresses returned by the draft.', [
                'conversation_id' => $id, 'thread_id' => $id, 'recipient' => $email, 'confirm' => $confirm,
            ], true, false, false, $cc),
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

    private function definition($name, $description, array $properties, $destructive = false, $idempotent = false, $external = false, array $optional = [])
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
            'inputSchema' => ['type' => 'object', 'properties' => $properties + $optional, 'required' => array_keys($properties), 'additionalProperties' => false],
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
        if ($name === 'create_conversation' || $name === 'draft_conversation') {
            return $this->create($user, $arguments, $name === 'draft_conversation');
        }
        if ($name === 'merge_conversations') {
            return $this->merge($user, $arguments->source_id, $arguments->target_id);
        }

        $permission = $name === 'delete_conversation' ? 'delete' : 'update';
        $conversation = $this->conversation($user, $arguments->conversation_id, $permission, true, $name === 'send_reply');

        switch ($name) {
            case 'add_note':
                return $this->addNote($user, $conversation, $arguments->body);
            case 'draft_reply':
                return $this->draft($user, $conversation, $arguments);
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

    private function conversation(User $user, $id, $permission, $lock = true, $allowDraft = false)
    {
        $states = $allowDraft ? [Conversation::STATE_PUBLISHED, Conversation::STATE_DRAFT] : [Conversation::STATE_PUBLISHED];
        $query = Conversation::whereIn('state', $states);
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

    private function create(User $user, stdClass $arguments, $outbound)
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
        $conversation->state = $outbound ? Conversation::STATE_DRAFT : Conversation::STATE_PUBLISHED;
        $conversation->status = Conversation::STATUS_ACTIVE;
        $conversation->preview = '';
        $conversation->updateFolder($mailbox);
        if ($outbound) {
            return $this->draft($user, $conversation, $arguments);
        }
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

    private function draft(User $user, Conversation $conversation, stdClass $arguments)
    {
        $first = $conversation->state == Conversation::STATE_DRAFT;
        $recipient = $conversation->customer_email;
        if (!$conversation->isEmail() || !$conversation->customer || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || Email::sanitizeEmail($recipient) !== $recipient) {
            throw new InvalidArgumentException('This conversation has no email recipient.');
        }

        $cc = array_map('strtolower', $arguments->cc ?? []);
        $excluded = array_merge([$recipient], array_map('strtolower', $conversation->mailbox->getEmails()));
        if (count(array_unique($cc)) !== count($cc) || array_intersect($cc, $excluded)
            || array_map([Email::class, 'sanitizeEmail'], $cc) !== $cc) {
            throw new InvalidArgumentException('Use distinct CC addresses other than the recipient and sending mailbox.');
        }
        $body = $this->html($arguments->body);
        if ($first) {
            $conversation->setPreview($body);
            $conversation->setCc($cc);
            $conversation->save();
        }

        $thread = Thread::create($conversation, Thread::TYPE_MESSAGE, $body, [
            'source_via' => Thread::PERSON_USER,
            'source_type' => Thread::SOURCE_TYPE_API,
            'created_by_user_id' => $user->id,
            'user_id' => $user->id,
            'customer_id' => $conversation->customer_id,
        ], false);
        $thread->first = $first;
        $thread->state = Thread::STATE_DRAFT;
        $thread->setTo($recipient);
        $thread->setCc($cc);
        $thread->setMeta('mcp_reply_draft', $this->draftHash($conversation, $thread));
        $thread->save();

        $conversation->addToFolder(Folder::TYPE_DRAFTS);
        event($first ? new UserCreatedConversationDraft($conversation, $thread) : new UserCreatedThreadDraft($conversation, $thread));

        return [
            'conversation_id' => $conversation->id, 'thread_id' => $thread->id, 'state' => 'draft',
            'subject' => $conversation->subject, 'recipient' => $recipient, 'cc' => $cc,
        ];
    }

    private function draftHash(Conversation $conversation, Thread $thread)
    {
        return hash('sha256', json_encode([
            (int) $conversation->id, (int) $conversation->mailbox_id, $conversation->subject,
            (bool) $thread->first, $thread->body, $thread->getToArray(), $thread->getCcArray(),
        ]));
    }

    private function send(User $user, Conversation $conversation, stdClass $arguments)
    {
        $first = $conversation->state == Conversation::STATE_DRAFT;
        $cc = $arguments->cc ?? [];
        $thread = $conversation->threads()->lockForUpdate()->find($arguments->thread_id);
        if (!$thread || $thread->state != Thread::STATE_DRAFT || $thread->type != Thread::TYPE_MESSAGE
            || $thread->created_by_user_id != $user->id || !$conversation->isEmail() || !$conversation->customer
            || $thread->customer_id != $conversation->customer_id || $thread->has_attachments
            || (bool) $thread->first !== $first || $thread->getCcArray() !== $cc || $thread->getBccArray()
            || ($first && ($conversation->created_by_user_id != $user->id || $conversation->getCcArray() !== $cc || $conversation->getBccArray()))
            || $thread->getToArray() !== [$arguments->recipient]
            || $conversation->customer_email !== $arguments->recipient) {
            throw new InvalidArgumentException('An unchanged draft and matching recipient and CC list are required.');
        }

        $hash = $thread->getMeta('mcp_reply_draft');
        // Earlier module versions signed only the body of replies without CC.
        if ($hash !== $this->draftHash($conversation, $thread)
            && ($first || $cc || $hash !== hash('sha256', $thread->body))) {
            throw new InvalidArgumentException('An unchanged MCP draft is required.');
        }

        $thread->user_id = $conversation->user_id;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->status = $conversation->status;
        $thread->created_at = now();
        $thread->save();

        if ($first) {
            $conversation->state = Conversation::STATE_PUBLISHED;
            $conversation->updateFolder();
        }
        $conversation->setCc($cc);
        $conversation->threads_count++;
        $conversation->setPreview($thread->body);
        $conversation->setLastReplyAt(date('Y-m-d H:i:s'), Conversation::PERSON_USER);
        $conversation->last_reply_from = Conversation::PERSON_USER;
        $conversation->user_updated_at = now();
        $conversation->save();
        $conversation->maybeRemoveFromDrafts();

        if ($first) {
            $conversation->mailbox->updateFoldersCounters();
        }
        event($first ? new UserCreatedConversation($conversation, $thread) : new UserReplied($conversation, $thread));
        $action = $first ? 'conversation.created_by_user' : 'conversation.user_replied';
        \Eventy::action($action.'_can_undo', $conversation, $thread);
        \Helper::backgroundAction($action, [$conversation, $thread], now()->addSeconds(Conversation::UNDO_TIMOUT));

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
