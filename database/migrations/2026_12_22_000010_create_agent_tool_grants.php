<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_tool_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool', 32);
            $table->text('resource_id');
            $table->text('resource_name');
            $table->jsonb('hire_ids');
            $table->text('credentials');
            $table->timestamps();
            $table->unique(['customer_id', 'tool']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_tool_grants');
    }
};
