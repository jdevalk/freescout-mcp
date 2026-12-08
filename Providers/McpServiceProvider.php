<?php

namespace Modules\Mcp\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Mcp\Console\PruneCommand;
use Modules\Mcp\Console\RevokeCommand;
use Modules\Mcp\Console\UpdateCommand;

class McpServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'mcp');
    }

    public function boot()
    {
        config(['auth.guards.mcp-write' => ['driver' => 'mcp-write']]);
        auth()->viaRequest('mcp-write', function () {
            return null;
        });

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'mcp');
        $this->loadRoutesFrom(__DIR__.'/../Http/routes.php');

        \Eventy::addAction('menu.manage.append', function () {
            if (auth()->check() && auth()->user()->isAdmin()) {
                echo view('mcp::menu')->render();
            }
        });

        if ($this->app->runningInConsole()) {
            \Eventy::addFilter('schedule', function ($schedule) {
                $schedule->command('mcp:prune')->daily();
                return $schedule;
            });
            $this->commands([PruneCommand::class, RevokeCommand::class, UpdateCommand::class]);
        }
    }
}
