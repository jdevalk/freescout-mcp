@extends('layouts.app')

@section('title', __('MCP settings'))

@section('content')
    <div class="section-heading">{{ __('MCP settings') }}</div>

    <div class="container" v-pre>
        <h2>{{ __('Connect an agent') }}</h2>
        <ol>
            <li>{{ __('Add a remote MCP server in your client and paste this URL:') }} <code>{{ $endpoint }}</code></li>
            <li>{{ __('Use Streamable HTTP and automatic OAuth registration if your client asks.') }}</li>
            <li>{{ __('Sign in to FreeScout and approve the requested access.') }}</li>
        </ol>
        <p class="text-help">{{ __('Read access is the default. To enable writes, have your client request both scopes:') }}
            <code>freescout:read freescout:write</code>.
        </p>

        <h2>{{ __('Connected clients') }}</h2>
        <p class="text-help">{{ __('Each row shows a current authorization. Revoking it signs that client out for the listed user.') }}</p>

        @if ($connections->count())
            <div class="table-responsive">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Client') }}</th>
                            <th scope="col">{{ __('Authorized by') }}</th>
                            <th scope="col">{{ __('Access') }}</th>
                            <th scope="col">{{ __('Expires') }}</th>
                            <th scope="col">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($connections as $connection)
                            <tr>
                                <th scope="row">
                                    {{ $connection->name }}
                                    @if ($connection->hosts)
                                        <br><small class="text-muted">{{ implode(', ', $connection->hosts) }}</small>
                                    @endif
                                    <br><small class="text-muted">{{ $connection->identifier }}</small>
                                </th>
                                <td>
                                    {{ $connection->authorized_by }}
                                    @if ($connection->email)
                                        <br><small class="text-muted">{{ $connection->email }}</small>
                                    @endif
                                </td>
                                <td>{{ $connection->can_write ? __('Read and write') : __('Read only') }}</td>
                                <td>{{ \Carbon\Carbon::createFromTimestamp($connection->expires_at, $timezone)->format('Y-m-d H:i T') }}</td>
                                <td>
                                    <form method="post" action="{{ route('mcp.settings.revoke', ['id' => $connection->id]) }}">
                                        {{ csrf_field() }}
                                        <button class="btn btn-danger btn-xs" type="submit"
                                            aria-label="{{ __('Revoke MCP access for :user', ['user' => $connection->authorized_by]) }}">{{ __('Revoke') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $connections->links() }}
        @else
            <p>{{ __('No clients have current authorization.') }}</p>
        @endif
    </div>
@endsection
