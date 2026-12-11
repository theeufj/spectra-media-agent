<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The per-resource unique constraint from 2026_11_21 remains in place.
        DB::statement('ALTER TABLE google_ads_performance_data DROP CONSTRAINT IF EXISTS google_perf_campaign_date_unique');
    }

    public function down(): void
    {
        if (DB::table('google_ads_performance_data')->select('campaign_id')->groupBy('campaign_id', 'date')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Cannot restore the campaign-only daily key while multiple Google placements have data for the same day.');
        }

        Schema::table('google_ads_performance_data', function (Blueprint $table) {
            $table->unique(['campaign_id', 'date'], 'google_perf_campaign_date_unique');
        });
    }
};
