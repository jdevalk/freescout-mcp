<?php

namespace Modules\Mcp\Http\Controllers;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Mcp\ConversationTools;
use Modules\Mcp\OAuth;
use stdClass;

class McpController
{
    const VERSIONS = ['2025-11-25', '2025-06-18'];

    public function handle(Request $request, OAuth $oauth, ConversationTools $tools)
    {
        abort_unless($request->isSecure() && $oauth->configured(), 404);

        $origin = $request->headers->get('Origin');
        if ($origin !== null && $origin !== $oauth->origin()) {
            return response()->json(['error' => 'Invalid origin.'], 403);
        }

        $authorization = $request->attributes->get('mcp.authorization');
        if (!$authorization) {
            $challenge = 'Bearer resource_metadata="'.$oauth->resourceMetadataUrl().'", scope="'.OAuth::SCOPE.'"';
            if ($request->headers->has('Authorization')) {
                $challenge .= ', error="invalid_token"';
            }
            return response()->json(['error' => 'Unauthorized'], 401, [
                'WWW-Authenticate' => $challenge,
                'Cache-Control' => 'no-store',
            ]);
        }

        $version = $request->headers->get('MCP-Protocol-Version');
        if ($version !== null && !in_array($version, self::VERSIONS, true)) {
            return response()->json(['error' => 'Unsupported MCP protocol version.'], 400);
        }
        if (!$request->isMethod('POST')) {
            return response('', 405, ['Allow' => 'POST']);
        }
        if ($request->getContentType() !== 'json') {
            return response('', 415);
        }

        $content = $request->getContent();
        if (strlen($content) > 65536) {
            return response('', 413);
        }
        $message = json_decode($content, false, 64);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->error(null, -32700, 'Parse error', 400);
        }
        if (!$message instanceof stdClass || ($message->jsonrpc ?? null) !== '2.0') {
            return $this->error(null, -32600, 'Invalid request', 400);
        }
        if (!property_exists($message, 'method') && property_exists($message, 'id')
            && (property_exists($message, 'result') xor property_exists($message, 'error'))) {
            return response('', 202);
        }
        if (!is_string($message->method ?? null)) {
            return $this->error(null, -32600, 'Invalid request', 400);
        }
        if (!property_exists($message, 'id')) {
            return response('', 202);
        }

        $id = $message->id;
        if (!is_int($id) && !is_string($id)) {
            return $this->error(null, -32600, 'Invalid request', 400);
        }
        $params = $message->params ?? new stdClass();
        if (!$params instanceof stdClass) {
            return $this->error($id, -32602, 'Invalid params');
        }

        switch ($message->method) {
            case 'initialize':
                if (!is_string($params->protocolVersion ?? null)) {
                    return $this->error($id, -32602, 'A protocolVersion is required');
                }
                $version = in_array($params->protocolVersion, self::VERSIONS, true)
                    ? $params->protocolVersion
                    : self::VERSIONS[0];
                $result = [
                    'protocolVersion' => $version,
                    'capabilities' => ['tools' => new stdClass()],
                    'serverInfo' => ['name' => 'freescout', 'version' => '1.3.1'],
                ];
                break;
            case 'ping':
                $result = new stdClass();
                break;
            case 'tools/list':
                $result = ['tools' => $tools->definitions($authorization['can_write'])];
                break;
            case 'tools/call':
                $arguments = $params->arguments ?? new stdClass();
                if (!is_string($params->name ?? null) || !$arguments instanceof stdClass) {
                    return $this->error($id, -32602, 'Expected a tool name and an arguments object');
                }

                try {
                    $data = $tools->call($authorization['user'], $params->name, $arguments, $authorization['can_write']);
                    $result = [
                        'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE)]],
                        'structuredContent' => $data,
                    ];
                } catch (InvalidArgumentException $exception) {
                    $result = [
                        'content' => [['type' => 'text', 'text' => $exception->getMessage()]],
                        'isError' => true,
                    ];
                }
                break;
            default:
                return $this->error($id, -32601, 'Method not found');
        }

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, [
            'Cache-Control' => 'no-store',
        ]);
    }

    private function error($id, $code, $message, $status = 200)
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], $status, ['Cache-Control' => 'no-store']);
    }
}
