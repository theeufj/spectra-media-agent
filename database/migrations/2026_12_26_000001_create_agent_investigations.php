<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_investigations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('request_id');
            $table->string('goal', 32);
            $table->text('objective')->nullable();
            // Pin assignments and work references, never copy source data or report bodies.
            $table->jsonb('delegations');
            $table->boolean('share_with_ai')->default(false);
            $table->timestamps();
            $table->unique(['customer_id', 'request_id']);
            $table->index(['customer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_investigations');
    }
};
