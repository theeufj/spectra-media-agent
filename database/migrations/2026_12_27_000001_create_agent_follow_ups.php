<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_investigation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_work_item_id');
            $table->foreign(['customer_id', 'agent_work_item_id'], 'follow_up_source_fk')
                ->references(['customer_id', 'id'])->on('agent_work_items')->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('step', 100);
            $table->text('description');
            $table->string('selection', 64)->unique();
            $table->unsignedInteger('plan_revision');
            $table->string('status', 20);
            $table->text('result')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            // Two questions may reuse a report. Approve each piece of work only once.
            $table->unique(['agent_work_item_id', 'step']);
            $table->index(['agent_investigation_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_follow_ups');
    }
};
