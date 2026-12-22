<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->enum('kind', ['provider', 'website', 'performance']);
            $table->char('currency', 3);
            $table->string('token_hash', 64)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'id']);
        });

        DB::statement('CREATE UNIQUE INDEX agent_sources_active_name ON agent_sources (customer_id, name) WHERE revoked_at IS NULL');

        Schema::create('agent_source_days', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id');
            $table->foreignId('agent_source_id');
            $table->foreign(['customer_id', 'agent_source_id'], 'agent_days_business_source_fk')
                ->references(['customer_id', 'id'])->on('agent_sources')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('revision');
            $table->jsonb('rows');
            $table->timestamps();
            $table->unique(['agent_source_id', 'day', 'revision']);
        });

        // A correction belongs to the original business day, even after a
        // cancellation. Index the stable identifier once across all revisions.
        Schema::create('agent_source_references', function (Blueprint $table) {
            $table->foreignId('agent_source_id')->constrained()->cascadeOnDelete();
            $table->string('identifier', 64);
            $table->date('day');
            $table->primary(['agent_source_id', 'identifier']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_source_references');
        Schema::dropIfExists('agent_source_days');
        Schema::dropIfExists('agent_sources');
    }
};
