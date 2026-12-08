<?php

namespace Modules\Mcp;

use App\User;
use Illuminate\Support\Facades\DB;

class OAuth
{
    const SCOPE = 'freescout:read';
    const WRITE_SCOPE = 'freescout:write';
    const SCOPES = [self::SCOPE, self::WRITE_SCOPE];

    public function normalizeScope($scope)
    {
        if (!is_string($scope)) {
            return null;
        }
        $parts = explode(' ', $scope);
        sort($parts);
        if ($parts === [self::SCOPE]) {
            return self::SCOPE;
        }
        if ($parts === self::SCOPES) {
            return implode(' ', self::SCOPES);
        }

        return null;
    }

    const ACCESS_LIFETIME = 3600;
    const GRANT_LIFETIME = 2592000;

    public function issuer()
    {
        return rtrim(config('app.url'), '/').'/mcp';
    }

    public function resourceMetadataUrl()
    {
        return $this->wellKnownUrl('oauth-protected-resource');
    }

    public function origin()
    {
        $url = parse_url($this->issuer());

        return $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }

    private function wellKnownUrl($name)
    {
        return $this->origin().'/.well-known/'.$name.parse_url($this->issuer(), PHP_URL_PATH);
    }

    public function configured()
    {
        $issuer = parse_url($this->issuer());

        return ($issuer['scheme'] ?? '') === 'https'
            && !empty($issuer['host'])
            && !isset($issuer['user']) && !isset($issuer['pass'])
            && !isset($issuer['query']) && !isset($issuer['fragment']);
    }

    public function binding(array $client)
    {
        return hash('sha256', json_encode([$this->issuer(), $client['id'], $client['redirect_uris'][0]]));
    }

    public function validResource($resource)
    {
        return $resource === null || $resource === $this->issuer();
    }

    public function randomCredential()
    {
        return bin2hex(random_bytes(32));
    }

    public function issueCode(User $user, array $client, $redirectUri, $challenge, $scope)
    {
        $code = $this->randomCredential();
        DB::table('mcp_grants')->where('expires_at', '<=', time())->delete();
        DB::table('mcp_grants')->insert([
            'user_id' => $user->id,
            'password_binding' => self::passwordBinding($user->getAuthPassword()),
            'binding' => $this->binding($client),
            'client_id' => $client['automatic'] ? $client['id'] : null,
            'redirect_hash' => hash('sha256', $redirectUri),
            'challenge' => $challenge,
            'scope' => $scope,
            'code_hash' => hash('sha256', $code),
            'expires_at' => time() + 300,
        ]);

        return $code;
    }

    public function exchange(array $client, $credential, $verifier, $refresh, $redirectUri = null, $scope = null)
    {
        if (!is_string($credential) || !preg_match('/^[a-f0-9]{64}$/D', $credential)) {
            return null;
        }

        return DB::transaction(function () use ($client, $credential, $verifier, $refresh, $redirectUri, $scope) {
            return $this->rotate($client, $credential, $verifier, $refresh, $redirectUri, $scope);
        }, 3);
    }

    private function rotate(array $client, $credential, $verifier, $refresh, $redirectUri, $scope)
    {
        $now = time();
        $grants = DB::table('mcp_grants')
            ->where($refresh ? 'refresh_hash' : 'code_hash', hash('sha256', $credential))
            ->where('binding', $this->binding($client))
            ->where('expires_at', '>', $now);
        $grant = (clone $grants)->lockForUpdate()->first();
        if (!$grant && $refresh) {
            $spent = DB::table('mcp_spent_tokens')->where('token_hash', hash('sha256', $credential))->first();
            if ($spent) {
                DB::table('mcp_grants')->where('id', $spent->grant_id)
                    ->where('binding', $this->binding($client))->delete();
            }
        }
        if (!$grant || !$this->activeUser($grant)) {
            return null;
        }

        if (!$refresh) {
            if ($grant->redirect_hash !== null && !hash_equals($grant->redirect_hash, hash('sha256', $redirectUri))) {
                return null;
            }
            if (!is_string($verifier) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
                return null;
            }

            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!hash_equals($grant->challenge, $challenge)) {
                return null;
            }
        }

        $scope = $scope ?? $grant->scope;
        if ($scope !== self::SCOPE && $scope !== $grant->scope) {
            return null;
        }

        $accessToken = $this->randomCredential();
        $refreshToken = $this->randomCredential();
        $expiresAt = $refresh ? $grant->expires_at : $now + self::GRANT_LIFETIME;
        $lifetime = min(self::ACCESS_LIFETIME, $expiresAt - $now);

        // Update only while this exact code or refresh token is still current.
        if (!$grants->where('id', $grant->id)->update([
            'code_hash' => null,
            'scope' => $scope,
            'access_hash' => hash('sha256', $accessToken),
            'refresh_hash' => hash('sha256', $refreshToken),
            'access_expires_at' => $now + $lifetime,
            'expires_at' => $expiresAt,
        ])) {
            return null;
        }

        if ($refresh) {
            DB::table('mcp_spent_tokens')->insert([
                'token_hash' => $grant->refresh_hash,
                'grant_id' => $grant->id,
                'expires_at' => $expiresAt,
            ]);
        }

        return [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $lifetime,
            'refresh_token' => $refreshToken,
            'scope' => $scope,
        ];
    }

    public function authenticate($token)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }

        $grant = DB::table('mcp_grants')
            ->where('access_hash', hash('sha256', $token))
            ->where('access_expires_at', '>', time())
            ->first();

        $client = $grant ? app(OAuthClients::class)->find($grant->client_id ?? config('mcp.client_id')) : null;
        $user = $client && hash_equals($grant->binding, $this->binding($client))
            ? $this->activeUser($grant)
            : null;

        return $user ? ['user' => $user, 'can_write' => $grant->scope === implode(' ', self::SCOPES)] : null;
    }

    public static function passwordBinding($passwordHash)
    {
        return hash_hmac('sha256', (string) $passwordHash, config('app.key'));
    }

    private function activeUser($grant)
    {
        $user = User::where('id', $grant->user_id)->where('status', User::STATUS_ACTIVE)->first();

        return $user && hash_equals((string) $grant->password_binding, self::passwordBinding($user->getAuthPassword())) ? $user : null;
    }
}
