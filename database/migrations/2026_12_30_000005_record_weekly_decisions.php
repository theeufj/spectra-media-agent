<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->text('weekly_decisions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->dropColumn('weekly_decisions');
        });
    }
};
