<?php

namespace Modules\Mcp;

use App\Conversation;
use App\Thread;
use App\User;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use stdClass;

class ConversationTools
{
    const PAGE_SIZE = 25;

    public function definitions($canWrite = false)
    {
        $definitions = [
            $this->definition('list_mailboxes', 'List mailboxes you can access.', []),
            $this->definition('list_conversations', 'List published conversations in a mailbox, optionally filtering by subject. Use next_before_id to request the next page.', [
                'mailbox_id' => ['type' => 'integer', 'minimum' => 1],
                'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                'before_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['mailbox_id']),
            $this->definition('get_conversation', 'Read a published conversation and its published messages and notes, newest first. Use next_before_thread_id to request older messages.', [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'before_thread_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['conversation_id']),
        ];

        return $canWrite ? array_merge($definitions, app(ConversationWrites::class)->definitions()) : $definitions;
    }

    public function call(User $user, $name, stdClass $arguments, $canWrite = false)
    {
        $this->validate($name, $arguments, $canWrite);

        switch ($name) {
            case 'list_mailboxes':
                return ['mailboxes' => $user->mailboxesCanView()->map(function ($mailbox) {
                    return ['id' => $mailbox->id, 'name' => $mailbox->name];
                })->values()->all()];
            case 'list_conversations':
                return $this->listConversations($user, $arguments);
            case 'get_conversation':
                return $this->getConversation($user, $arguments);
            default:
                return app(ConversationWrites::class)->call($user, $name, $arguments);
        }
    }

    private function listConversations(User $user, stdClass $arguments)
    {
        if (!$user->hasAccessToMailbox($arguments->mailbox_id)) {
            throw new InvalidArgumentException('Mailbox unavailable.');
        }

        $query = Conversation::where('mailbox_id', $arguments->mailbox_id)
            ->where('state', Conversation::STATE_PUBLISHED);

        if (isset($arguments->before_id)) {
            $query->where('id', '<', $arguments->before_id);
        }
        if (isset($arguments->subject)) {
            $subject = strtr($arguments->subject, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("subject LIKE ? ESCAPE '!'", ['%'.$subject.'%']);
        }

        $items = [];
        $cursor = null;
        $gate = Gate::forUser($user);

        // Keep each request bounded while honoring custom assignee policy filters.
        foreach ($query->orderBy('id', 'desc')->limit(self::PAGE_SIZE + 1)->get() as $offset => $conversation) {
            if ($offset === self::PAGE_SIZE) {
                return ['conversations' => $items, 'next_before_id' => $cursor];
            }

            $cursor = $conversation->id;
            if ($gate->allows('view', $conversation)) {
                $items[] = $this->summary($conversation);
            }
        }

        return ['conversations' => $items, 'next_before_id' => null];
    }

    private function getConversation(User $user, stdClass $arguments)
    {
        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($arguments->conversation_id);
        if (!$conversation || Gate::forUser($user)->denies('view', $conversation)) {
            throw new InvalidArgumentException('Conversation unavailable.');
        }

        $query = $conversation->threads()->where('state', Thread::STATE_PUBLISHED)
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE, Thread::TYPE_CHAT]);
        if (isset($arguments->before_thread_id)) {
            $query->where('id', '<', $arguments->before_thread_id);
        }

        $threads = $query->orderBy('id', 'desc')->limit(self::PAGE_SIZE + 1)->get();
        $hasMore = $threads->count() > self::PAGE_SIZE;
        $threads = $threads->take(self::PAGE_SIZE);

        return [
            'conversation' => $this->summary($conversation),
            'threads' => $threads->map(function (Thread $thread) {
                $body = trim(\Helper::htmlToText((string) $thread->body));
                return [
                    'id' => $thread->id,
                    'type' => Thread::$types[$thread->type],
                    'created_at' => (string) $thread->created_at,
                    'body' => mb_substr($body, 0, 10000),
                    'body_truncated' => mb_strlen($body) > 10000,
                ];
            })->all(),
            'next_before_thread_id' => $hasMore ? $threads->last()->id : null,
        ];
    }

    private function summary(Conversation $conversation)
    {
        return [
            'id' => $conversation->id,
            'number' => $conversation->number,
            'mailbox_id' => $conversation->mailbox_id,
            'subject' => $conversation->subject,
            'status' => Conversation::statusCode($conversation->status),
            'updated_at' => (string) $conversation->updated_at,
            'url' => Conversation::conversationUrl($conversation->id, $conversation->folder_id),
        ];
    }

    private function definition($name, $description, array $properties, array $required = [])
    {
        return [
            'name' => $name,
            'description' => $description,
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            'inputSchema' => [
                'type' => 'object',
                'properties' => (object) $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
        ];
    }

    private function validate($name, stdClass $arguments, $canWrite)
    {
        $definitions = array_column($this->definitions($canWrite), 'inputSchema', 'name');
        if (!isset($definitions[$name])) {
            throw new InvalidArgumentException('Unknown tool.');
        }

        $schema = $definitions[$name];
        foreach ($schema['required'] as $required) {
            if (!property_exists($arguments, $required)) {
                throw new InvalidArgumentException('Missing argument: '.$required);
            }
        }
        foreach ($arguments as $key => $value) {
            $property = ((array) $schema['properties'])[$key] ?? null;
            if (!$property || !$this->matches($value, $property)) {
                throw new InvalidArgumentException('Invalid argument: '.$key);
            }
        }
    }

    private function matches($value, array $schema)
    {
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return false;
        }

        switch ($schema['type']) {
            case 'integer':
                return is_int($value) && $value >= $schema['minimum'];
            case 'boolean':
                return is_bool($value);
            case 'string':
                return is_string($value) && trim($value) !== ''
                    && mb_strlen($value) <= ($schema['maxLength'] ?? 200)
                    && (($schema['format'] ?? null) !== 'email' || filter_var($value, FILTER_VALIDATE_EMAIL));
            case 'array':
                if (!is_array($value) || count($value) > $schema['maxItems']) {
                    return false;
                }
                foreach ($value as $item) {
                    if (!$this->matches($item, $schema['items'])) {
                        return false;
                    }
                }
                return count(array_unique($value)) === count($value);
        }

        return false;
    }
}
