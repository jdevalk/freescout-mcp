<?php

namespace Modules\Mcp\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Mcp\OAuth;
use Modules\Mcp\OAuthClients;
use stdClass;

class OAuthController
{
    private $oauth;
    private $clients;

    public function __construct(OAuth $oauth, OAuthClients $clients)
    {
        $this->oauth = $oauth;
        $this->clients = $clients;
    }

    public function resourceMetadata(Request $request)
    {
        $this->ensureAvailable($request);

        return response()->json([
            'resource' => $this->oauth->issuer(),
            'authorization_servers' => [$this->oauth->issuer()],
            'scopes_supported' => OAuth::SCOPES,
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function serverMetadata(Request $request)
    {
        $this->ensureAvailable($request);
        $issuer = $this->oauth->issuer();

        return response()->json([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/oauth/authorize',
            'token_endpoint' => $issuer.'/oauth/token',
            'registration_endpoint' => $issuer.'/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => OAuth::SCOPES,
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    public function register(Request $request)
    {
        $this->ensureAvailable($request);
        $body = $request->getContent();
        if ($request->getContentType() !== 'json' || strlen($body) > 16384) {
            return $this->tokenResponse(['error' => 'invalid_client_metadata'], 400);
        }

        $metadata = json_decode($body, false, 16);
        if (!$metadata instanceof stdClass
            || ($metadata->token_endpoint_auth_method ?? 'none') !== 'none'
            || ($metadata->response_types ?? ['code']) !== ['code']) {
            return $this->tokenResponse(['error' => 'invalid_client_metadata'], 400);
        }
        $grants = $metadata->grant_types ?? ['authorization_code'];
        if (!is_array($grants) || !in_array('authorization_code', $grants, true)
            || array_filter($grants, function ($grant) {
                return !in_array($grant, ['authorization_code', 'refresh_token'], true);
            })) {
            return $this->tokenResponse(['error' => 'invalid_client_metadata'], 400);
        }

        $uris = $metadata->redirect_uris ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 8) {
            return $this->tokenResponse(['error' => 'invalid_redirect_uri'], 400);
        }
        foreach ($uris as $uri) {
            if (!$this->clients->validRedirect($uri)) {
                return $this->tokenResponse(['error' => 'invalid_redirect_uri'], 400);
            }
        }
        $uris = array_values(array_unique($uris));
        $scope = $this->oauth->normalizeScope($metadata->scope ?? OAuth::SCOPE);
        if ($scope === null) {
            return $this->tokenResponse(['error' => 'invalid_client_metadata'], 400);
        }

        $name = $metadata->client_name ?? null;
        if ($name !== null && (!is_string($name) || mb_strlen($name) > 100 || preg_match('/[\p{Cc}\p{Cf}]/u', $name))) {
            return $this->tokenResponse(['error' => 'invalid_client_metadata'], 400);
        }
        $name = $name ? trim($name) : null;
        $registration = $this->clients->register($uris, $name ?: null);
        if ($name) {
            $registration['client_name'] = $name;
        }

        return $this->tokenResponse($registration + [
            'redirect_uris' => $uris,
            'token_endpoint_auth_method' => 'none',
            'response_types' => ['code'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scope' => $scope,
        ], 201);
    }

    public function authorizeClient(Request $request)
    {
        $this->ensureAvailable($request);
        $user = $request->user();
        abort_unless($user->isActive(), 403);

        $clientId = $request->query('client_id');
        $redirectUri = $request->query('redirect_uri');
        $client = $this->clients->find($clientId);
        abort_unless($client && in_array($redirectUri, $client['redirect_uris'], true), 400);

        $state = $request->query('state');
        abort_unless($state === null || (is_string($state) && strlen($state) <= 1024), 400);
        if ($request->query('response_type') !== 'code') {
            return $this->callback($redirectUri, ['error' => 'unsupported_response_type'], $state);
        }
        $scope = $this->oauth->normalizeScope($request->query('scope', OAuth::SCOPE));
        if ($scope === null) {
            return $this->callback($redirectUri, ['error' => 'invalid_scope'], $state);
        }
        if (!$this->oauth->validResource($request->query('resource'))) {
            return $this->callback($redirectUri, ['error' => 'invalid_target'], $state);
        }

        $challenge = $request->query('code_challenge');
        if ($request->query('code_challenge_method') !== 'S256'
            || !is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge)) {
            return $this->callback($redirectUri, ['error' => 'invalid_request'], $state);
        }

        $nonce = $this->oauth->randomCredential();
        $request->session()->put('mcp_consent', [
            'nonce' => $nonce,
            'state' => $state,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'binding' => $this->oauth->binding($client),
            'challenge' => $challenge,
            'scope' => $scope,
            'expires_at' => time() + 600,
        ]);

        return response()->view('mcp::consent', [
            'nonce' => $nonce,
            'clientId' => $clientId,
            'canWrite' => $scope !== OAuth::SCOPE,
            'redirectUri' => $redirectUri,
            'authorizeUrl' => $this->oauth->issuer().'/oauth/authorize',
        ])->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "frame-ancestors 'none'");
    }

    public function consent(Request $request)
    {
        $this->ensureAvailable($request);
        $user = $request->user();
        abort_unless($user->isActive(), 403);

        $pending = $request->session()->get('mcp_consent');
        $client = $this->clients->find($pending['client_id'] ?? null);
        $nonce = $request->request->get('nonce');
        $decision = $request->request->get('decision');
        abort_unless($pending && $client && is_string($nonce) && hash_equals($pending['nonce'], $nonce)
            && $pending['expires_at'] > time() && $pending['user_id'] === $user->id
            && $pending['binding'] === $this->oauth->binding($client)
            && in_array($decision, ['allow', 'deny'], true), 400);
        $request->session()->forget('mcp_consent');

        $result = $decision === 'allow'
            ? ['code' => $this->oauth->issueCode($user, $client, $pending['redirect_uri'], $pending['challenge'], $pending['scope'])]
            : ['error' => 'access_denied'];

        return $this->callback($pending['redirect_uri'], $result, $pending['state']);
    }

    public function token(Request $request)
    {
        $this->ensureAvailable($request);
        if ($request->getContentType() !== 'form') {
            return $this->tokenResponse(['error' => 'invalid_request'], 400);
        }

        $form = $request->request;
        $client = $this->clients->find($form->get('client_id'));
        if (!$client) {
            return $this->tokenResponse(['error' => 'invalid_client'], 400);
        }
        if (!$this->oauth->validResource($form->get('resource'))) {
            return $this->tokenResponse(['error' => 'invalid_target'], 400);
        }

        switch ($form->get('grant_type')) {
            case 'authorization_code':
                $redirectUri = $form->get('redirect_uri');
                if (!in_array($redirectUri, $client['redirect_uris'], true)) {
                    return $this->tokenResponse(['error' => 'invalid_grant'], 400);
                }
                $tokens = $this->oauth->exchange($client, $form->get('code'), $form->get('code_verifier'), false, $redirectUri);
                break;
            case 'refresh_token':
                $requestedScope = $form->get('scope');
                $scope = $requestedScope === null ? null : $this->oauth->normalizeScope($requestedScope);
                if ($requestedScope !== null && $scope === null) {
                    return $this->tokenResponse(['error' => 'invalid_scope'], 400);
                }
                $tokens = $this->oauth->exchange($client, $form->get('refresh_token'), null, true, null, $scope);
                break;
            default:
                return $this->tokenResponse(['error' => 'unsupported_grant_type'], 400);
        }

        return $tokens
            ? $this->tokenResponse($tokens, 200)
            : $this->tokenResponse(['error' => 'invalid_grant'], 400);
    }

    private function ensureAvailable(Request $request)
    {
        abort_unless($request->isSecure() && $this->oauth->configured(), 404);
    }

    private function tokenResponse(array $body, $status)
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function callback($uri, array $parameters, $state)
    {
        if ($state !== null) {
            $parameters['state'] = $state;
        }
        $parameters['iss'] = $this->oauth->issuer();

        $separator = strpos($uri, '?') === false ? '?' : '&';

        return redirect()->away($uri.$separator.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), 303, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
