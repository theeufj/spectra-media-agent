<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_campaign_spend_reports', function (Blueprint $table) {
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->date('spend_date');
            $table->string('resource_name', 128);
            $table->bigInteger('cost_micros');
            $table->bigInteger('impressions');
            $table->timestampTz('reported_at');
            $table->primary(['campaign_id', 'spend_date', 'resource_name'], 'google_spend_report_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_campaign_spend_reports');
    }
};
