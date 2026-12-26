<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_google_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('credentials');
            $table->timestamps();
            $table->unique(['customer_id', 'user_id', 'id'], 'google_authorization_owner');
        });

        Schema::table('agent_tool_grants', function (Blueprint $table) {
            $table->unsignedBigInteger('google_authorization_id')->nullable()->index();
            $table->foreign(['customer_id', 'user_id', 'google_authorization_id'], 'tool_google_owner')
                ->references(['customer_id', 'user_id', 'id'])->on('agent_google_authorizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('agent_google_authorizations')->exists()) {
            throw new RuntimeException('Disconnect grouped Google sources before rolling back their credential storage.');
        }

        Schema::table('agent_tool_grants', function (Blueprint $table) {
            $table->dropForeign('tool_google_owner');
            $table->dropColumn('google_authorization_id');
        });
        Schema::dropIfExists('agent_google_authorizations');
    }
};
