<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Mcp\OAuth;

class BindMcpTokens extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('mcp_spent_tokens')) {
            Schema::create('mcp_spent_tokens', function (Blueprint $table) {
                $table->char('token_hash', 64)->primary();
                $table->unsignedInteger('grant_id');
                $table->unsignedInteger('expires_at')->index();
            });
        }
        if (!Schema::hasColumn('mcp_grants', 'password_binding')) {
            Schema::table('mcp_grants', function (Blueprint $table) {
                $table->char('password_binding', 64)->nullable();
            });
        }

        DB::table('users')->whereIn('id', function ($query) {
            $query->select('user_id')->from('mcp_grants');
        })
            ->select('id', 'password')->chunkById(200, function ($users) {
                foreach ($users as $user) {
                    DB::table('mcp_grants')->where('user_id', $user->id)->whereNull('password_binding')
                        ->update(['password_binding' => OAuth::passwordBinding($user->password)]);
                }
            });
    }

    public function down()
    {
        Schema::table('mcp_grants', function (Blueprint $table) {
            $table->dropColumn('password_binding');
        });
        Schema::dropIfExists('mcp_spent_tokens');
    }
}
