<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One operator-selected SEO Auditor for SiteToSpend's own publications.
        Schema::create('learn_search_bindings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('singleton')->default(true)->unique();
            $table->foreignId('agent_hire_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('search_grant_id')->constrained('agent_tool_grants')->cascadeOnDelete();
            $table->foreignId('analytics_grant_id')->constrained('agent_tool_grants')->cascadeOnDelete();
            $table->string('property');
            $table->timestamp('created_at');
        });
        Schema::create('learn_search_snapshots', function (Blueprint $table) {
            $table->foreignUuid('binding_id')->constrained('learn_search_bindings')->cascadeOnDelete();
            $table->date('day');
            $table->primary(['binding_id', 'day']);
            $table->string('status', 16);
            $table->text('payload');
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learn_search_snapshots');
        Schema::dropIfExists('learn_search_bindings');
    }
};
