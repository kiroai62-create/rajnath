<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * phone_verified: the number came from WhatsApp itself (the customer wrote from it), so it can be trusted like an
 * OTP for booking on WhatsApp. A number the customer only typed in a hidden-number chat is not verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->boolean('phone_verified')->default(false)->after('phone_e164');
        });
        DB::table('whatsapp_contacts')->whereNotNull('phone_e164')->whereNotNull('last_inbound_at')->whereNull('wa_jid')->update(['phone_verified' => true]);
    }

    public function down(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->dropColumn('phone_verified');
        });
    }
};
