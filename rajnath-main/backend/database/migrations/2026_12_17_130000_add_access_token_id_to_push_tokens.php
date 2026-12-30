<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * push_tokens.access_token_id: the app sign-in (Sanctum token) that registered the device for push. Deleting the
 * sign-in (logout, device revoke, sign out others, suspension, expiry pruning) deletes its push tokens too, so a
 * signed-out phone stops receiving notices. Older rows stay null until the app registers again on its next start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_tokens', function (Blueprint $table) {
            $table->foreignId('access_token_id')->nullable()->after('user_id')->constrained('personal_access_tokens')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('push_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('access_token_id');
        });
    }
};
