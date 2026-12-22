<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_work_items', function (Blueprint $table) {
            $table->jsonb('scan_state')->nullable();
            $table->jsonb('change_plan')->nullable();
        });

        Schema::create('agent_site_issues', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id');
            $table->foreignId('agent_hire_id');
            $table->foreign(['customer_id', 'agent_hire_id'], 'site_issue_business_hire_fk')
                ->references(['customer_id', 'id'])->on('agent_hires')->cascadeOnDelete();
            $table->char('scope_key', 64);
            $table->char('issue_key', 64);
            $table->string('code', 80);
            $table->text('template');
            $table->string('severity', 12);
            $table->text('title');
            $table->text('recommendation');
            $table->jsonb('affected');
            $table->unsignedInteger('reopened')->default(0);
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['agent_hire_id', 'scope_key', 'issue_key'], 'agent_issue_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_site_issues');
        Schema::table('agent_work_items', function (Blueprint $table) {
            $table->dropColumn(['scan_state', 'change_plan']);
        });
    }
};
