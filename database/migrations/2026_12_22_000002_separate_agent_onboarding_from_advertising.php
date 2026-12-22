<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // Preserve all existing Quick Start, managed and one-time setup behaviour.
            $table->boolean('advertising_enabled')->default(true);
        });
        Schema::table('users', function (Blueprint $table) {
            // The verification link may be opened in another browser, before a
            // business exists. This describes signup intent and grants no access.
            $table->string('signup_agent_role', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('signup_agent_role'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('advertising_enabled'));
    }
};
