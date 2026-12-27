<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->string('budget_result', 24)->nullable();
        });
        Schema::table('marketing_executions', function (Blueprint $table) {
            // Never null this reference on delete. A standing instruction must
            // never become indistinguishable from an owner-confirmed action.
            $table->foreignId('budget_investigation_id')->nullable()->unique()->constrained('agent_investigations');
        });
    }

    public function down(): void
    {
        // Older workers cannot distinguish these tasks from one-off approvals
        // once the reference is gone. Revoke all unclaimed pauses first.
        DB::table('marketing_executions')->whereNotNull('budget_investigation_id')
            ->whereIn('status', ['review', 'queued', 'scheduled'])
            ->update(['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now(), 'payload' => null]);
        Schema::table('marketing_executions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_investigation_id');
        });
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->dropColumn('budget_result');
        });
    }
};
