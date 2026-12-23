<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_connections', function (Blueprint $table) {
            // A personal connection has no OAuth client. Both kinds use the
            // same owner, selected hire UUIDs, expiry and revocation checks.
            $table->uuid('client_id')->nullable()->change();
            $table->string('token_name', 80)->nullable();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->bigInteger('list_revision')->default(0);
        });
    }

    public function down(): void
    {
        DB::table('agent_connections')->whereNull('client_id')->delete();
        Schema::table('agent_connections', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropColumn(['token_name', 'token_hash', 'list_revision']);
            $table->uuid('client_id')->nullable(false)->change();
        });
    }
};
