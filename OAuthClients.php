<?php

namespace Modules\Mcp;

use Illuminate\Support\Facades\DB;

class OAuthClients
{
    public function register(array $redirectUris, $name)
    {
        $id = 'mcp_'.bin2hex(random_bytes(16));
        $now = time();
        DB::table('mcp_clients')->insert([
            'id' => $id,
            'redirect_uris' => json_encode($redirectUris),
            'name' => $name,
            'created_at' => $now,
        ]);

        return ['client_id' => $id, 'client_id_issued_at' => $now];
    }

    public function find($id)
    {
        if (!is_string($id) || $id === '') {
            return null;
        }

        $manualId = config('mcp.client_id');
        $manualUri = config('mcp.redirect_uri');
        if ($id === $manualId && $this->validRedirect($manualUri)) {
            return ['id' => $id, 'redirect_uris' => [$manualUri], 'automatic' => false];
        }

        if (!preg_match('/^mcp_[a-f0-9]{32}$/D', $id)) {
            return null;
        }

        $client = DB::table('mcp_clients')->where('id', $id)->first();

        return $client ? ['id' => $id, 'redirect_uris' => json_decode($client->redirect_uris, true), 'automatic' => true] : null;
    }

    public function validRedirect($uri)
    {
        if (!is_string($uri) || strlen($uri) > 1024 || !filter_var($uri, FILTER_VALIDATE_URL)
            || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)) {
            return false;
        }

        $url = parse_url($uri);
        if (empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
            return false;
        }

        // Do not register callbacks that prepopulate OAuth response parameters.
        parse_str($url['query'] ?? '', $query);
        if (array_intersect(['code', 'state', 'error', 'error_description', 'error_uri', 'iss'], array_keys($query))) {
            return false;
        }

        return $url['scheme'] === 'https' || ($url['scheme'] === 'http' && !empty($url['port'])
            && in_array(strtolower($url['host']), ['localhost', '127.0.0.1', '[::1]'], true));
    }
}
