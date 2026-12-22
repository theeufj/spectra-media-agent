<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_knowledge_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 100);
            $table->string('category', 30);
            $table->string('kind', 16);
            $table->jsonb('roles');
            $table->jsonb('hire_ids');
            $table->boolean('enabled')->default(false);
            $table->boolean('semantic')->default(false);
            $table->string('status', 16);
            $table->unsignedInteger('version')->default(1);
            $table->string('filename')->nullable();
            $table->uuid('file_ref')->nullable();
            $table->string('error')->nullable();
            $table->text('details');
            $table->timestamps();
            $table->index(['customer_id', 'enabled', 'status']);
        });

        Schema::create('agent_knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_knowledge_source_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('position');
            $table->text('content');
            $table->string('embedding_model')->nullable();
            $table->timestamps();
            $table->unique(['agent_knowledge_source_id', 'version', 'position'], 'agent_passage_version');
            $table->index(['customer_id', 'embedding_model']);
        });
        DB::statement('ALTER TABLE agent_knowledge_chunks ADD COLUMN embedding vector');
        DB::statement("CREATE INDEX agent_knowledge_text ON agent_knowledge_chunks USING gin (to_tsvector('simple', content))");
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_knowledge_chunks');
        Schema::dropIfExists('agent_knowledge_sources');
    }
};
