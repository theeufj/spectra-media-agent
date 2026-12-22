<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Eloquent writes UTC without an offset. Keep the instant independent of
        // the PostgreSQL session timezone; the local schedule uses hire.timezone.
        Schema::create('agent_hires', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('role', 60);
            $table->enum('status', ['pending', 'active', 'paused', 'cancelled'])->default('pending');
            $table->enum('billing_status', ['pending', 'paid', 'suspended'])->default('pending');
            $table->string('billing_subscription_id')->nullable()->unique();
            $table->string('billing_item_id')->nullable()->unique();
            $table->timestamp('paid_through')->nullable();
            $table->jsonb('settings');
            $table->unsignedInteger('scope_version')->default(1);
            $table->string('timezone', 64);
            $table->string('recurrence', 32)->default('weekly');
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'id']);
            $table->index(['status', 'next_run_at']);
        });

        // A cancelled hire is history. Never reuse its payment or approval references.
        DB::statement("CREATE UNIQUE INDEX agent_hires_one_open ON agent_hires (customer_id, role) WHERE status <> 'cancelled'");

        Schema::create('agent_action_rules', function (Blueprint $table) {
            $table->id();
            $this->belongsToHire($table);
            $table->string('action', 60);
            $table->text('target');
            $table->enum('mode', ['blocked', 'approval', 'automatic'])->default('blocked');
            $table->timestamps();
            // The pilot has exactly one approved target per hire.
            $table->unique(['agent_hire_id', 'action']);
        });

        Schema::create('agent_work_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $this->belongsToHire($table);
            $table->enum('trigger', ['manual', 'scheduled']);
            $table->string('request_key', 120);
            $table->string('action', 60);
            $table->text('target');
            $table->unsignedInteger('scope_version');
            $table->enum('status', ['awaiting_approval', 'queued', 'running', 'completed', 'partial', 'failed', 'cancelled']);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('deadline_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->jsonb('failure')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'id']);
            $table->unique(['agent_hire_id', 'trigger', 'request_key']);
            $table->index(['agent_hire_id', 'status']);
        });

        Schema::create('agent_work_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id');
            $table->foreignId('agent_work_item_id');
            $table->foreign(['customer_id', 'agent_work_item_id'], 'agent_events_business_item_fk')
                ->references(['customer_id', 'id'])->on('agent_work_items')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 60);
            $table->jsonb('evidence')->nullable();
            $table->unsignedInteger('staff_minutes')->nullable();
            $table->timestamp('created_at');
            $table->index(['agent_work_item_id', 'id']);
        });
    }

    private function belongsToHire(Blueprint $table): void
    {
        // Enforce the tenant match even in queue jobs without an authenticated user.
        $table->foreignId('customer_id');
        $table->foreignId('agent_hire_id');
        $table->foreign(['customer_id', 'agent_hire_id'], $table->getTable().'_business_hire_fk')
            ->references(['customer_id', 'id'])->on('agent_hires')->cascadeOnDelete();
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_work_events');
        Schema::dropIfExists('agent_work_items');
        Schema::dropIfExists('agent_action_rules');
        Schema::dropIfExists('agent_hires');
    }
};
