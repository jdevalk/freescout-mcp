<?php

use Modules\Mcp\Http\Middleware\EndpointThrottle;
use Illuminate\Support\Facades\Route;

$endpoint = trim(Helper::getSubdirectory().'/mcp', '/');

Route::namespace('Modules\Mcp\Http\Controllers')->group(function () use ($endpoint) {
    Route::get('/.well-known/oauth-protected-resource/'.$endpoint, 'OAuthController@resourceMetadata');
    Route::get('/.well-known/oauth-protected-resource', 'OAuthController@resourceMetadata');
    Route::get('/.well-known/oauth-authorization-server/'.$endpoint, 'OAuthController@serverMetadata');

    Route::middleware(['web', 'auth', EndpointThrottle::class.':60,1'])->group(function () use ($endpoint) {
        Route::get($endpoint.'/oauth/authorize', 'OAuthController@authorizeClient');
        Route::post($endpoint.'/oauth/authorize', 'OAuthController@consent');
    });

    Route::get($endpoint.'/settings', [
        'uses' => 'SettingsController@index',
        'middleware' => ['web', 'auth', 'roles'],
        'roles' => ['admin'],
    ])->name('mcp.settings');
    Route::post($endpoint.'/settings/revoke/{id}', [
        'uses' => 'SettingsController@revoke',
        'middleware' => ['web', 'auth', 'roles'],
        'roles' => ['admin'],
    ])->where('id', '[0-9]+')->name('mcp.settings.revoke');

    Route::post($endpoint.'/oauth/register', 'OAuthController@register')->middleware(EndpointThrottle::class.':20,1');
    Route::post($endpoint.'/oauth/token', 'OAuthController@token')->middleware(EndpointThrottle::class.':60,1');
    Route::match(['POST', 'GET', 'DELETE'], $endpoint, 'McpController@handle')->middleware(EndpointThrottle::class.':120,1');
});
