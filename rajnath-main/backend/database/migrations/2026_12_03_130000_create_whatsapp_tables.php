<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp automation (Admin › WhatsApp): one row per WhatsApp number that wrote to us or that we
 * wrote to, and every message in and out (Meta Cloud API or the QR-linked WhatsApp Web session).
 * "collected" holds what the bot gathered for an enquiry or booking (birth details, date…),
 * shown to the team on the conversation page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone_e164', 20)->unique();
            $table->string('name', 120)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('bot_paused')->default(false);
            $table->boolean('needs_person')->default(false);
            $table->string('status', 10)->default('open');   // open | resolved
            $table->text('notes')->nullable();                 // staff notes; the bot reads them too
            $table->unsignedInteger('unread')->default(0);
            $table->json('pending')->nullable();     // what the bot still has to ask: {type, ref, fields[]}
            $table->json('collected')->nullable();   // answers gathered by the bot
            $table->dateTime('last_inbound_at')->nullable();
            $table->dateTime('last_outbound_at')->nullable();
            $table->timestamps();
            $table->index('last_inbound_at');
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('whatsapp_contacts')->cascadeOnDelete();
            $table->string('direction', 3);            // in | out
            $table->string('provider', 8);             // cloud | web
            $table->string('provider_message_id', 128)->nullable()->unique();
            $table->text('body');
            $table->string('author', 40)->nullable();  // bot | staff:<id> | system | customer
            $table->string('status', 20)->default('sent');
            $table->string('error', 255)->nullable();
            $table->dateTime('created_at');
            $table->index(['contact_id', 'id']);
        });

        Schema::table('enquiries', function (Blueprint $table) {
            $table->json('whatsapp_answers')->nullable()->after('message');
        });
    }

    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropColumn('whatsapp_answers');
        });
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_contacts');
    }
};
