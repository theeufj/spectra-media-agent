<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_tool_grants', function (Blueprint $table) {
            $table->jsonb('read_coverage')->nullable();
        });
        Schema::table('agent_work_items', function (Blueprint $table) {
            $table->jsonb('input_coverage')->nullable();
        });
        Schema::create('agent_pilot_briefs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('agent_hire_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('scope_version');
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('details');
            $table->foreignId('agent_work_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('accepted_at')->nullable();
            $table->text('decision')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_pilot_briefs');
        Schema::table('agent_work_items', fn (Blueprint $table) => $table->dropColumn('input_coverage'));
        Schema::table('agent_tool_grants', fn (Blueprint $table) => $table->dropColumn('read_coverage'));
    }
};
