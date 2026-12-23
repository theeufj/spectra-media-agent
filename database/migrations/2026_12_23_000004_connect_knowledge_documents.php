<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_knowledge_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 12);
            $table->text('credentials');
            $table->timestamps();
            $table->unique(['customer_id', 'provider']);
            $table->unique(['customer_id', 'id']);
        });
        Schema::table('agent_knowledge_sources', function (Blueprint $table) {
            $table->unsignedBigInteger('cloud_connection_id')->nullable();
            $table->foreign(['customer_id', 'cloud_connection_id'], 'knowledge_cloud_owner')
                ->references(['customer_id', 'id'])->on('agent_knowledge_connections')->cascadeOnDelete();
            $table->string('cloud_item_hash', 64)->nullable();
            $table->unique(['cloud_connection_id', 'cloud_item_hash'], 'knowledge_cloud_item');
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('sync_after')->nullable()->index();
            $table->string('sync_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_knowledge_sources', function (Blueprint $table) {
            $table->dropForeign('knowledge_cloud_owner');
            $table->dropUnique('knowledge_cloud_item');
            $table->dropColumn(['cloud_connection_id', 'cloud_item_hash', 'synced_at', 'sync_after', 'sync_error']);
        });
        Schema::dropIfExists('agent_knowledge_connections');
    }
};
