<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_tool_grants', function (Blueprint $table) {
            $table->timestampTz('checked_at', 6)->nullable();
            $table->timestampTz('last_read_at', 6)->nullable();
            $table->string('read_issue', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_tool_grants', fn (Blueprint $table) => $table->dropColumn(['checked_at', 'last_read_at', 'read_issue']));
    }
};
