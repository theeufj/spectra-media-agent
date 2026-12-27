<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_assets', function (Blueprint $table) {
            // Variations share one key. StudioWorkspace reserves the entire batch under the business lock.
            $table->string('mcp_request_key', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('studio_assets', function (Blueprint $table) {
            $table->dropColumn('mcp_request_key');
        });
    }
};
