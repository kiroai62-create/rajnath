<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-in now always collects a mobile number (and an email when codes go by email), plus the
 * customer's choice about WhatsApp updates. The second contact and the choice travel with the
 * OTP challenge, encrypted, until the code is verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_challenges', function (Blueprint $table) {
            $table->text('meta')->nullable()->after('destination');
        });
    }

    public function down(): void
    {
        Schema::table('otp_challenges', function (Blueprint $table) {
            $table->dropColumn('meta');
        });
    }
};
