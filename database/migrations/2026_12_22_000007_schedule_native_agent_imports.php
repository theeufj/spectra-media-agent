<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sources', function (Blueprint $table) {
            $table->jsonb('import_settings')->nullable();
            $table->timestamp('next_import_at')->nullable()->index();
            $table->text('import_issue')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_sources', function (Blueprint $table) {
            $table->dropColumn(['import_settings', 'next_import_at', 'import_issue']);
        });
    }
};
