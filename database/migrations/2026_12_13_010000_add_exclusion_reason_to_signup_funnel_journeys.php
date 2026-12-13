<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signup_funnel_journeys', function (Blueprint $table) {
            // NULL keeps existing traffic in scope unless there is specific evidence to exclude it.
            $table->string('exclusion_reason', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('signup_funnel_journeys', function (Blueprint $table) {
            $table->dropColumn('exclusion_reason');
        });
    }
};
