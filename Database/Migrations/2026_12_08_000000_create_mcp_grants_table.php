<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMcpGrantsTable extends Migration
{
    public function up()
    {
        Schema::create('mcp_grants', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->index();
            $table->char('binding', 64);
            $table->char('challenge', 43);
            $table->char('code_hash', 64)->nullable()->unique();
            $table->char('access_hash', 64)->nullable()->unique();
            $table->char('refresh_hash', 64)->nullable()->unique();
            $table->unsignedInteger('access_expires_at')->nullable();
            $table->unsignedInteger('expires_at')->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('mcp_grants');
    }
}
