<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signup_funnel_journeys', function (Blueprint $table) {
            $table->enum('entry_device', ['phone', 'desktop', 'tablet', 'unknown'])->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('signup_funnel_journeys', function (Blueprint $table) {
            $table->dropColumn('entry_device');
        });
    }
};
