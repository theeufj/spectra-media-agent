<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_weekly_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('week_start');
            $table->string('timezone', 80);
            $table->unsignedInteger('revision');
            $table->text('assessment');
            $table->timestamps();
            $table->unique(['customer_id', 'week_start', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_weekly_reviews');
    }
};
