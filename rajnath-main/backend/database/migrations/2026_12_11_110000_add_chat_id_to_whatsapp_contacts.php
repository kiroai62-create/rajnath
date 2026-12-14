<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp now often hides a sender's number behind a "LID" chat id. Such chats are stored by that id
 * (wa_jid) until the customer's number is known, so every message still gets an answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->string('wa_jid', 60)->nullable()->unique()->after('phone_e164');
            $table->string('phone_e164', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->dropUnique(['wa_jid']);
            $table->dropColumn('wa_jid');
        });
    }
};
