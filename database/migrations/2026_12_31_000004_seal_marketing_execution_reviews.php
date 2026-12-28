<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_executions', function (Blueprint $table) {
            // Old receipts remain readable. Unsealed work must be reviewed again before any provider write.
            $table->text('approval_digest')->nullable();
            $table->text('recovery')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_executions', function (Blueprint $table) {
            $table->dropColumn(['approval_digest', 'recovery']);
        });
    }
};
