<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_health_incidents', function (Blueprint $table) {
            $table->id();
            // Only open incidents have a key. Recurrences get their own history
            // and notification identity even if the original happened today.
            $table->string('open_key')->nullable()->unique();
            $table->string('job');
            $table->unsignedBigInteger('campaign_id')->nullable()->index();
            $table->string('reason');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('escalated_at')->nullable();
            $table->timestamp('closed_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_health_incidents');
    }
};
