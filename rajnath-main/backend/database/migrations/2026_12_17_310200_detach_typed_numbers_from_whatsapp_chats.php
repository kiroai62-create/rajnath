<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hidden-number WhatsApp chats used to take a mobile number the customer only typed (and the account with it). Such
 * rows (a hidden-number chat id, a number, never verified by WhatsApp) keep the typed number in their collected
 * answers only; the number and the account link are removed. When WhatsApp itself later gives the chat's number,
 * the chat gets it back (WhatsAppInbox::contactByJid).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('whatsapp_contacts')->whereNotNull('phone_e164')->where('phone_verified', false)->where('wa_jid', 'like', '%@lid')->orderBy('id')
            ->each(function ($c) {
                $collected = json_decode((string) $c->collected, true) ?: [];
                $collected['phone'] ??= $c->phone_e164;
                DB::table('whatsapp_contacts')->where('id', $c->id)->update(['phone_e164' => null, 'user_id' => null,
                    'collected' => json_encode($collected, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            });
    }

    public function down(): void
    {
        // The detached numbers were never proven; they are not put back.
    }
};
