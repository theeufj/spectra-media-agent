<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_hires', function (Blueprint $table) {
            // Access is independent of payment. Never manufacture a paid period.
            $table->boolean('operator_managed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('agent_hires', fn (Blueprint $table) => $table->dropColumn('operator_managed'));
    }
};
