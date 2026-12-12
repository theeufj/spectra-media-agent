<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signup_funnel_journeys', function (Blueprint $table) {
            // Only the published slug on first entry. Older journeys cannot be backfilled.
            $table->string('entry_guide', 128)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('signup_funnel_journeys', function (Blueprint $table) {
            $table->dropColumn('entry_guide');
        });
    }
};
