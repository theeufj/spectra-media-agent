<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RECEIPTS = ['agent_runs', 'agent_activities', 'runtime_exceptions', 'ai_costs'];

    public function up(): void
    {
        Schema::create('agent_executions', function (Blueprint $t) {
            $t->uuid('run_id')->primary();
            $t->uuid('trace_id')->index();
            $t->uuid('parent_run_id')->nullable()->index();
            $t->uuid('queue_id')->nullable()->index();
            $t->unsignedInteger('attempt')->default(1);
            $t->string('job')->index();
            $t->string('origin', 32);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('campaign_id')->nullable()->index();
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->string('status', 32)->index();
            $t->timestamp('started_at', 6)->index();
            $t->timestamp('finished_at', 6)->nullable();
        });
        Schema::create('agent_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('run_id')->constrained('agent_executions', 'run_id')->cascadeOnDelete();
            $t->index('run_id');
            $t->unsignedBigInteger('campaign_id')->nullable()->index();
            $t->string('event', 100);
            $t->string('status', 64);
            $t->jsonb('evidence');
            $t->timestamp('created_at', 6)->index();
            $t->index(['event', 'status']);
        });
        foreach (self::RECEIPTS as $name) {
            Schema::table($name, function (Blueprint $t) use ($name) {
                $t->uuid('run_id')->nullable()->index();
                $t->uuid('trace_id')->nullable()->index();
                if ($name === 'agent_runs') {
                    $t->unsignedBigInteger('campaign_id')->nullable()->index();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::RECEIPTS as $name) {
            Schema::table($name, function (Blueprint $t) use ($name) {
                $t->dropColumn($name === 'agent_runs' ? ['run_id', 'trace_id', 'campaign_id'] : ['run_id', 'trace_id']);
            });
        }
        Schema::dropIfExists('agent_steps');
        Schema::dropIfExists('agent_executions');
    }
};
