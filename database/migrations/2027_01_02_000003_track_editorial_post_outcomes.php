<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            // Keep the original report and channel together, even after the draft is edited.
            $table->string('editorial_slot', 64)->nullable();
            $table->unique(['customer_id', 'user_id', 'editorial_slot'], 'content_posts_editorial_slot');
            $table->text('engagement')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            $table->dropUnique('content_posts_editorial_slot');
            $table->dropColumn(['editorial_slot', 'engagement']);
        });
    }
};
