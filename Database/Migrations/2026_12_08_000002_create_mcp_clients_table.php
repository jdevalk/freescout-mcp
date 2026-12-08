<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMcpClientsTable extends Migration
{
    public function up()
    {
        Schema::create('mcp_clients', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->text('redirect_uris');
            $table->unsignedInteger('created_at');
        });

        Schema::table('mcp_grants', function (Blueprint $table) {
            $table->char('client_id', 36)->nullable();
            $table->char('redirect_hash', 64)->nullable();
        });
    }

    public function down()
    {
        Schema::table('mcp_grants', function (Blueprint $table) {
            $table->dropColumn(['client_id', 'redirect_hash']);
        });
        Schema::dropIfExists('mcp_clients');
    }
}
