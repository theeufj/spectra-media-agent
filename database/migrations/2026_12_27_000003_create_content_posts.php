<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_posts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 32);
            $table->text('content');
            $table->timestamp('publish_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['customer_id', 'id']);
            $table->index(['customer_id', 'user_id', 'publish_at']);
        });
        Schema::table('marketing_executions', function (Blueprint $table) {
            $table->foreignId('content_post_id')->nullable()->unique();
            $table->foreign(['customer_id', 'content_post_id'], 'execution_post_fk')
                ->references(['customer_id', 'id'])->on('content_posts')->cascadeOnDelete();
            $table->timestamp('publish_at')->nullable();
            $table->index(['status', 'publish_at']);
        });
        Schema::table('studio_assets', function (Blueprint $table) {
            $table->unsignedInteger('approval_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('studio_assets', fn (Blueprint $table) => $table->dropColumn('approval_version'));
        Schema::table('marketing_executions', function (Blueprint $table) {
            $table->dropForeign('execution_post_fk');
            $table->dropIndex(['status', 'publish_at']);
            $table->dropUnique(['content_post_id']);
            $table->dropColumn(['content_post_id', 'publish_at']);
        });
        Schema::dropIfExists('content_posts');
    }
};
