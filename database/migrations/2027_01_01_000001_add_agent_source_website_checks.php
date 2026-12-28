<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_tool_grants', function (Blueprint $table) {
            $table->text('website_check')->nullable();
            $table->timestampTz('website_checked_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_tool_grants', fn (Blueprint $table) => $table->dropColumn(['website_check', 'website_checked_at']));
    }
};
