<?php

namespace Modules\Mcp\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Mcp\OAuth;

class PruneCommand extends Command
{
    protected $signature = 'mcp:prune';
    protected $description = 'Expire MCP registrations, grants, write receipts and old update backups';

    public function handle()
    {
        $now = time();
        $cutoff = $now - OAuth::GRANT_LIFETIME;
        DB::table('mcp_spent_tokens')->where('expires_at', '<=', $now)->delete();
        DB::table('mcp_grants')->where('expires_at', '<=', $now)->delete();
        DB::table('mcp_write_requests')->where('created_at', '<', $cutoff)->delete();
        DB::table('mcp_clients')->where('created_at', '<', $cutoff)
            ->whereNotIn('id', function ($query) {
                $query->select('client_id')->from('mcp_grants')->whereNotNull('client_id');
            })->delete();

        $root = storage_path('app/mcp-updates');
        if (!is_dir($root)) {
            return 0;
        }
        $lock = fopen($root.'/update.lock', 'c');
        if (!$lock) {
            return 1;
        }
        try {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                foreach (File::directories($root) as $directory) {
                    if (!is_link($directory) && preg_match('/^backup-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}$/D', basename($directory))
                        && filemtime($directory) < $cutoff && !File::deleteDirectory($directory)) {
                        $this->error('Could not remove expired backup '.$directory);
                        return 1;
                    }
                }
            }
        } finally {
            fclose($lock);
        }
        return 0;
    }
}
