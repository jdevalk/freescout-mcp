<?php

namespace Modules\Mcp\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RevokeCommand extends Command
{
    protected $signature = 'mcp:revoke {user_id? : Revoke grants for this FreeScout user ID} {--all : Revoke every grant}';
    protected $description = 'Revoke FreeScout MCP authorization codes and tokens';

    public function handle()
    {
        $userId = $this->argument('user_id');
        $all = $this->option('all');
        if (($all && $userId !== null) || (!$all && !preg_match('/^[1-9][0-9]*$/D', $userId ?? ''))) {
            $this->error('Specify a user ID or --all.');
            return 1;
        }

        $grants = DB::table('mcp_grants');
        if (!$all) {
            $grants->where('user_id', $userId);
        }

        $this->info('Grants revoked: '.$grants->delete());
        return 0;
    }
}
