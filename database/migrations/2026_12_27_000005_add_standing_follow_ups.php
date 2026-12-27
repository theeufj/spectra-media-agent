<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_investigations', function (Blueprint $table) {
            // NULL on existing, manual and MCP investigations. Only new opted-in plan runs are eligible.
            $table->string('automation_status', 16)->nullable();
            $table->text('automation_results')->nullable();
        });
        Schema::table('agent_follow_ups', function (Blueprint $table) {
            $table->boolean('automatic')->default(false);
        });
    }

    public function down(): void
    {
        DB::table('agent_follow_ups')->where('automatic', true)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'cancelled', 'finished_at' => now()]);
        Schema::table('agent_follow_ups', fn (Blueprint $table) => $table->dropColumn('automatic'));
        Schema::table('agent_investigations', fn (Blueprint $table) => $table->dropColumn(['automation_status', 'automation_results']));
    }
};
