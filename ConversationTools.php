<?php

namespace Modules\Mcp;

use App\Conversation;
use App\Folder;
use App\Thread;
use App\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use stdClass;

class ConversationTools
{
    const PAGE_SIZE = 25;
    const THREAD_TYPES = [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE, Thread::TYPE_CHAT];

    public function definitions($canWrite = false)
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $text = ['type' => 'string', 'minLength' => 1, 'maxLength' => 200];
        $filters = [
            'mailbox_id' => $id,
            'folder' => ['type' => 'string', 'enum' => ['mine', 'unassigned']],
            'status' => ['type' => 'string', 'enum' => array_values(Conversation::getStatuses())],
            'assignee_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'FreeScout user ID, or 0 for unassigned across all statuses.'],
            'updated_since' => ['type' => 'string', 'description' => 'Inclusive. Use a returned updated_at or an ISO 8601 timestamp with timezone, e.g. 2026-01-01T00:00:00Z.'],
            'before_id' => $id,
        ];
        $definitions = [
            $this->definition('list_mailboxes', 'List mailboxes you can access.', []),
            $this->definition('list_conversations', 'List published conversations in a mailbox. Filters combine. Use next_before_id to request the next page.', $filters + [
                'subject' => $text + ['description' => 'Literal text in the subject only.'],
                'query' => $text + ['description' => 'Literal text in the subject, customer email, or published message and note bodies.'],
            ], ['mailbox_id']),
            $this->definition('list_customer_conversations', 'Find published conversations by exact customer email across accessible mailboxes or in one mailbox. Continue with next_before_id.', $filters + [
                'customer_email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 191],
            ], ['customer_email']),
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
            case 'list_customer_conversations':
                return $this->listConversations($user, $arguments);
            case 'get_conversation':
                return $this->getConversation($user, $arguments);
            default:
                return app(ConversationWrites::class)->call($user, $name, $arguments);
        }
    }

    private function listConversations(User $user, stdClass $arguments)
    {
        $query = Conversation::where('state', Conversation::STATE_PUBLISHED);
        if (isset($arguments->mailbox_id)) {
            if (!$user->hasAccessToMailbox($arguments->mailbox_id)) {
                throw new InvalidArgumentException('Mailbox unavailable.');
            }
            $query->where('mailbox_id', $arguments->mailbox_id);
        } else {
            $query->whereIn('mailbox_id', $user->mailboxesIdsCanView());
        }

        if (isset($arguments->before_id)) {
            $query->where('id', '<', $arguments->before_id);
        }
        if (isset($arguments->customer_email)) {
            $query->where('customer_email', strtolower($arguments->customer_email));
        }
        if (isset($arguments->folder)) {
            if ($arguments->folder === 'mine') {
                $query->where('user_id', $user->id)->whereIn('status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING]);
            } else {
                $query->whereIn('folder_id', Folder::select('id')->where('type', Folder::TYPE_UNASSIGNED));
            }
        }
        if (isset($arguments->status)) {
            Conversation::addStatusCondition($query, array_search($arguments->status, Conversation::getStatuses(), true));
        }
        if (isset($arguments->assignee_id)) {
            $query->where('user_id', $arguments->assignee_id ?: null);
        }
        if (isset($arguments->updated_since)) {
            $query->where('updated_at', '>=', $this->updatedSince($arguments->updated_since));
        }
        if (isset($arguments->subject)) {
            $query->whereRaw("subject LIKE ? ESCAPE '!'", [$this->pattern($arguments->subject)]);
        }
        if (isset($arguments->query)) {
            $this->search($query, $arguments->query);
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

    private function search($query, $text)
    {
        $pattern = $this->pattern($text);
        $html = $this->pattern(e($text));
        $query->where(function ($matches) use ($pattern, $html) {
            $matches->whereRaw("subject LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("customer_email LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('threads', function ($threads) use ($pattern, $html) {
                    $threads->where('state', Thread::STATE_PUBLISHED)->whereIn('type', self::THREAD_TYPES);
                    if ($pattern === $html) {
                        $threads->whereRaw("body LIKE ? ESCAPE '!'", [$pattern]);
                    } else {
                        $threads->whereRaw("(body LIKE ? ESCAPE '!' OR body LIKE ? ESCAPE '!')", [$pattern, $html]);
                    }
                });
        });
    }

    private function pattern($text)
    {
        return '%'.strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function updatedSince($value)
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $value);
        } else {
            throw new InvalidArgumentException('Invalid argument: updated_since');
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || !empty($errors['warning_count']) || !empty($errors['error_count'])) {
            throw new InvalidArgumentException('Invalid argument: updated_since');
        }

        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    private function getConversation(User $user, stdClass $arguments)
    {
        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($arguments->conversation_id);
        if (!$conversation || Gate::forUser($user)->denies('view', $conversation)) {
            throw new InvalidArgumentException('Conversation unavailable.');
        }

        $query = $conversation->threads()->where('state', Thread::STATE_PUBLISHED)
            ->whereIn('type', self::THREAD_TYPES);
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
            'customer_email' => $conversation->customer_email,
            'assignee_id' => $conversation->user_id,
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
