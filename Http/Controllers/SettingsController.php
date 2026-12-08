<?php

namespace Modules\Mcp\Http\Controllers;

use App\User;
use Illuminate\Support\Facades\DB;
use Modules\Mcp\OAuth;

class SettingsController
{
    public function index(OAuth $oauth)
    {
        $connections = $this->issuedGrants()
            ->select(['client_id', 'user_id', 'binding'])
            ->selectRaw('MIN(id) AS id, MAX(expires_at) AS expires_at')
            ->selectRaw('MAX(CASE WHEN scope = ? THEN 1 ELSE 0 END) AS can_write', [implode(' ', OAuth::SCOPES)])
            ->groupBy('client_id', 'user_id', 'binding')
            ->orderBy('id', 'desc')
            ->simplePaginate(25);

        $rows = $connections->getCollection();
        $users = User::whereIn('id', $rows->pluck('user_id')->unique()->all())->get()->keyBy('id');
        $clients = DB::table('mcp_clients')
            ->whereIn('id', $rows->pluck('client_id')->filter()->unique()->all())
            ->get()->keyBy('id');

        foreach ($rows as $connection) {
            $client = $clients->get($connection->client_id);
            $user = $users->get($connection->user_id);
            $redirects = $client ? json_decode($client->redirect_uris, true) : [];
            if ($connection->client_id === null && config('mcp.redirect_uri')) {
                $redirects = [config('mcp.redirect_uri')];
            }
            $host = $redirects ? parse_url($redirects[0], PHP_URL_HOST) : null;

            // Show the callback host separately from the client-supplied label.
            $connection->name = $client->name ?? $host ?? __('MCP client');
            $connection->identifier = $connection->client_id ?? __('Manual registration');
            $connection->hosts = array_unique(array_map(function ($uri) {
                return parse_url($uri, PHP_URL_HOST);
            }, $redirects));
            $connection->authorized_by = $user ? $user->getFullName() : __('User #:id', ['id' => $connection->user_id]);
            $connection->email = $user->email ?? null;
        }

        return response()->view('mcp::settings', [
            'endpoint' => $oauth->issuer(),
            'connections' => $connections,
            'timezone' => auth()->user()->timezone ?: 'UTC',
        ])->header('Cache-Control', 'no-store');
    }

    public function revoke($id)
    {
        $grant = $this->issuedGrants()->find($id);
        if ($grant) {
            DB::table('mcp_grants')->where('user_id', $grant->user_id)
                ->where('client_id', $grant->client_id)
                ->where('binding', $grant->binding)
                ->delete();

            return redirect()->route('mcp.settings')->with('flash_success', __('MCP access revoked.'));
        }

        return redirect()->route('mcp.settings')->with('flash_warning', __('This authorization has already ended.'));
    }

    private function issuedGrants()
    {
        return DB::table('mcp_grants')
            ->whereNotNull('refresh_hash')
            ->where('expires_at', '>', time());
    }
}
