<?php

namespace Modules\Mcp\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Modules\Mcp\OAuth;

class EndpointThrottle extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        if ($request->route()->getActionMethod() === 'handle') {
            $authorization = app(OAuth::class)->authenticate($request->bearerToken());
            $request->attributes->set('mcp.authorization', $authorization);
            if ($authorization) {
                return sha1('mcp|rpc|user|'.$authorization['user']->id);
            }
        }

        return sha1('mcp|'.$request->route()->uri().'|'.parent::resolveRequestSignature($request));
    }
}
