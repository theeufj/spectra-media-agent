<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sources', function (Blueprint $table) {
            $table->string('native_binding')->nullable();
        });

        DB::statement('CREATE UNIQUE INDEX agent_sources_active_reader ON agent_sources (customer_id, native_binding) WHERE revoked_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX agent_sources_active_reader');
        Schema::table('agent_sources', function (Blueprint $table) {
            $table->dropColumn('native_binding');
        });
    }
};
