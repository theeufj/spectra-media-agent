<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_connections', function (Blueprint $table) {
            $table->boolean('can_investigate')->default(false);
        });

        Schema::table('agent_investigations', function (Blueprint $table) {
            // A null origin always means the owner started the investigation in the portal.
            $table->foreignId('agent_connection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->index(['agent_connection_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('agent_investigations', function (Blueprint $table) {
            $table->dropIndex(['agent_connection_id', 'created_at']);
            $table->dropConstrainedForeignId('agent_connection_id');
        });

        Schema::table('agent_connections', function (Blueprint $table) {
            $table->dropColumn('can_investigate');
        });
    }
};
