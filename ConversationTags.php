<?php

namespace Modules\Mcp;

use App\Conversation;
use App\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;

class ConversationTags
{
    private $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    public function replace(User $user, Conversation $conversation, array $tags)
    {
        if (!$user->isAdmin() && !$user->hasPermission(User::PERM_EDIT_TAGS)) {
            throw new InvalidArgumentException('Tag management permission is required.');
        }

        $key = config('mcp.tags_api_key');
        if (!$key) {
            throw new InvalidArgumentException('Tag updates require the FreeScout Tags and API & Webhooks modules and an API key.');
        }

        $url = rtrim(config('app.url'), '/').'/api/conversations/'.$conversation->id.'/tags';
        try {
            $response = $this->client->request('PUT', $url, [
                'headers' => ['X-FreeScout-API-Key' => $key],
                'json' => ['tags' => $tags],
                'connect_timeout' => 3,
                'timeout' => 10,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $exception) {
            throw new InvalidArgumentException('The FreeScout Tags API could not be reached.');
        }
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new InvalidArgumentException('The FreeScout Tags API rejected the update (HTTP '.$response->getStatusCode().').');
        }

        return ['conversation_id' => $conversation->id, 'tags' => $tags];
    }
}
