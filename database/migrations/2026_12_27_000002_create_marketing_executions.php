<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_hire_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 32);
            $table->string('target', 64)->nullable()->unique();
            $table->text('binding')->nullable();
            $table->unsignedInteger('revision');
            $table->timestamps();
            $table->unique(['customer_id', 'channel']);
            $table->unique(['customer_id', 'id']);
        });
        Schema::create('marketing_executions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marketing_destination_id');
            $table->foreign(['customer_id', 'marketing_destination_id'], 'execution_destination_fk')->references(['customer_id', 'id'])->on('marketing_destinations')->cascadeOnDelete();
            $table->foreignId('agent_hire_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('scope_version');
            $table->unsignedInteger('revision');
            $table->string('channel', 32);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('follow_up_uuid')->nullable()->index();
            $table->string('status', 24);
            $table->text('preview');
            $table->text('payload')->nullable();
            $table->text('receipt')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['marketing_destination_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_executions');
        Schema::dropIfExists('marketing_destinations');
    }
};
