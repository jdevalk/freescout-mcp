<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddWriteScopeAndRequests extends Migration
{
    public function up()
    {
        Schema::table('mcp_grants', function (Blueprint $table) {
            $table->string('scope', 40)->default('freescout:read');
        });

        Schema::create('mcp_write_requests', function (Blueprint $table) {
            $table->unsignedInteger('user_id');
            $table->char('request_key', 64);
            $table->char('payload_hash', 64);
            $table->text('result');
            $table->unsignedInteger('created_at')->index();
            $table->primary(['user_id', 'request_key']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('mcp_write_requests');
        Schema::table('mcp_grants', function (Blueprint $table) {
            $table->dropColumn('scope');
        });
    }
}
