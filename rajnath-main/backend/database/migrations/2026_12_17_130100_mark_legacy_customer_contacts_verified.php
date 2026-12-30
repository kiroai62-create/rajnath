<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Customer accounts are now found only by a verified email or mobile number. Every account made by the OTP sign-in,
 * the WhatsApp bot or the Play reviewer set-up already has its sign-in contact verified. Accounts from before that
 * (none expected) would have no verified contact at all and could no longer sign in, so their email (or, without
 * an email, their mobile number) is marked verified once. An account that already has one verified contact is left
 * alone: its other, unverified contact was only typed on the form and must not find the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        $legacy = fn () => DB::table('users')->where('kind', 'customer')->whereNull('email_verified_at')->whereNull('phone_verified_at');
        $legacy()->whereNotNull('email')->update(['email_verified_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
        $legacy()->whereNull('email')->whereNotNull('phone_e164')->update(['phone_verified_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        // Nothing to undo: the marks only restore sign-in for accounts that had it before.
    }
};
