<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creative_reviews', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('studio_assets')->cascadeOnDelete();
            $table->foreignId('revision_asset_id')->nullable()->constrained('studio_assets')->nullOnDelete();
            $table->unsignedInteger('version');
            $table->text('caption')->nullable();
            $table->string('status', 24)->default('pending');
            $table->text('comment')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'reviewer_id', 'revoked_at']);
            $table->index(['customer_id', 'owner_id', 'asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_reviews');
    }
};
