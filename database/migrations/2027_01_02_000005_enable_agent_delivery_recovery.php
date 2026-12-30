<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('agent_recovery_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('agent_recovery_enabled_at')->nullable();
        });
        Schema::table('agent_delivery_issues', function (Blueprint $table) {
            $table->string('recovery_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_delivery_issues', fn (Blueprint $table) => $table->dropColumn('recovery_reason'));
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_recovery_admin_id');
            $table->dropColumn('agent_recovery_enabled_at');
        });
    }
};
