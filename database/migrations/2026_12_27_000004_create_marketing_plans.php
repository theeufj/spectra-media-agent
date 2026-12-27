<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->string('status', 16);
            $table->string('timezone', 64);
            $table->text('settings');
            $table->text('team');
            $table->string('reason')->nullable();
            $table->timestamp('next_at')->nullable();
            $table->date('first_slot')->nullable();
            $table->date('last_slot')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_at']);
        });
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->foreignId('marketing_plan_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('plan_revision')->nullable();
            $table->date('planned_for')->nullable();
            $table->text('plan_reason')->nullable();
            $table->text('content_results')->nullable();
            $table->unique(['marketing_plan_id', 'planned_for'], 'plan_week_once');
        });
    }

    public function down(): void
    {
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->dropUnique('plan_week_once');
            $table->dropConstrainedForeignId('marketing_plan_id');
            $table->dropColumn(['plan_revision', 'planned_for', 'plan_reason', 'content_results']);
        });
        Schema::dropIfExists('marketing_plans');
    }
};
