<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Connect an MCP client') }}</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; color: #24292f; margin: 0; }
        main { max-width: 38rem; margin: 4rem auto; padding: 0 1.25rem; overflow-wrap: anywhere; }
        button { font: inherit; padding: 0.4rem 0.8rem; cursor: pointer; }
    </style>
</head>
<body>
    <main>
        <h1>{{ __('Connect an MCP client') }}</h1>
        <p>{{ __('Allow this client to read mailboxes, conversations, and published internal notes that you can access in FreeScout?') }}</p>
        @if ($canWrite)
            <p>{{ __('This client also requests permission to create conversations, add notes, send customer emails, and change, move, merge, or delete conversations you can update.') }}</p>
            <p>{{ __('Use a client that asks you before sending email, merging, or deleting conversations. FreeScout accepts approved tool calls from this client without a second prompt.') }}</p>
        @endif
        <p><strong>{{ __('Client ID') }}</strong> {{ $clientId }}</p>
        <p><strong>{{ __('Callback') }}</strong> {{ $redirectUri }}</p>
        <form method="post" action="{{ $authorizeUrl }}">
            {{ csrf_field() }}
            <input type="hidden" name="nonce" value="{{ $nonce }}">
            <button type="submit" name="decision" value="allow">{{ __('Allow access') }}</button>
            <button type="submit" name="decision" value="deny">{{ __('Deny') }}</button>
        </form>
    </main>
</body>
</html>
