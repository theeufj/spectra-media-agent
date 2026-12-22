<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_work_items', function (Blueprint $table) {
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('comparison_start')->nullable();
            $table->jsonb('source_versions')->nullable();
            $table->unsignedInteger('revision')->nullable();
            $table->boolean('is_current')->default(false);
            $table->boolean('needs_refresh')->default(false);
            $table->index(['agent_hire_id', 'period_end', 'period_start']);
        });
        DB::statement('CREATE UNIQUE INDEX agent_current_release ON agent_work_items (agent_hire_id, period_start, period_end) WHERE is_current');
        DB::statement('CREATE INDEX agent_refresh_queue ON agent_work_items (id) WHERE needs_refresh');
        $this->statuses(true);
    }

    public function down(): void
    {
        DB::table('agent_work_items')->where('status', 'waiting_for_data')->update(['status' => 'cancelled', 'finished_at' => now()]);
        $this->statuses(false);
        Schema::table('agent_work_items', function (Blueprint $table) {
            $table->dropColumn(['period_start', 'period_end', 'comparison_start', 'source_versions', 'revision', 'is_current', 'needs_refresh']);
        });
    }

    private function statuses(bool $waiting): void
    {
        DB::statement('ALTER TABLE agent_work_items DROP CONSTRAINT agent_work_items_status_check');
        $extra = $waiting ? ", 'waiting_for_data'" : '';
        DB::statement("ALTER TABLE agent_work_items ADD CONSTRAINT agent_work_items_status_check CHECK (status IN ('awaiting_approval', 'queued', 'running', 'completed', 'partial', 'failed', 'cancelled'{$extra}))");
    }
};
