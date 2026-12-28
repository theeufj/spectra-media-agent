<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_delivery_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('delivery', 64);
            $table->unique(['customer_id', 'delivery']);
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('due_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->jsonb('retries')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedSmallInteger('agent_weekly_deadline')->nullable();
        });
        Schema::table('agent_sources', function (Blueprint $table) {
            $table->timestampTz('import_failed_since')->nullable();
        });
        DB::table('agent_sources')->whereNotNull('import_issue')
            ->update(['import_failed_since' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_delivery_issues');
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('agent_weekly_deadline'));
        Schema::table('agent_sources', fn (Blueprint $table) => $table->dropColumn('import_failed_since'));
    }
};
