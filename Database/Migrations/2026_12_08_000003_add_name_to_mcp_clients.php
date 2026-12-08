<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddNameToMcpClients extends Migration
{
    public function up()
    {
        Schema::table('mcp_clients', function (Blueprint $table) {
            $table->string('name', 100)->nullable();
        });
    }

    public function down()
    {
        Schema::table('mcp_clients', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }
}
