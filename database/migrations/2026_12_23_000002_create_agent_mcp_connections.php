<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only Passport's authorization-code and refresh flows are installed.
        // Each consent is a distinct OAuth subject, even for the same owner
        // and client. A token can never inherit another workspace's grant.
        Schema::create('oauth_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            $table->timestamps();
        });

        Schema::create('agent_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $table->json('assignments');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['customer_id', 'revoked_at']);
        });

        foreach (['oauth_auth_codes', 'oauth_access_tokens'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->char('id', 80)->primary();
                $table->foreignUuid('user_id')->references('uuid')->on('agent_connections')->cascadeOnDelete();
                $table->index('user_id');
                $table->foreignUuid('client_id')->constrained('oauth_clients')->cascadeOnDelete();
                if ($name === 'oauth_access_tokens') {
                    $table->string('name')->nullable();
                    $table->timestamps();
                }
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->nullable();
            });
        }

        Schema::create('oauth_refresh_tokens', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->foreign('access_token_id')->references('id')->on('oauth_access_tokens')->cascadeOnDelete();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_refresh_tokens');
        Schema::dropIfExists('oauth_access_tokens');
        Schema::dropIfExists('oauth_auth_codes');
        Schema::dropIfExists('agent_connections');
        Schema::dropIfExists('oauth_clients');
    }
};
