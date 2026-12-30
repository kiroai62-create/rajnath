<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for hot look-ups: the guest daily limit of the assistant (by ip_hash) and the user messages counted per
 * conversation, and WhatsApp / admin / privacy look-ups of enquiries by mobile number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_conversations', fn (Blueprint $t) => $t->index(['ip_hash', 'user_id'], 'assistant_conversations_ip_user_idx'));
        Schema::table('assistant_messages', fn (Blueprint $t) => $t->index(['conversation_id', 'role', 'created_at'], 'assistant_messages_conv_role_created_idx'));
        Schema::table('enquiries', fn (Blueprint $t) => $t->index(['phone_e164', 'created_at'], 'enquiries_phone_created_idx'));
    }

    public function down(): void
    {
        Schema::table('assistant_conversations', fn (Blueprint $t) => $t->dropIndex('assistant_conversations_ip_user_idx'));
        // The new index also serves the conversation_id foreign key, so give the key its own index before dropping it.
        Schema::table('assistant_messages', function (Blueprint $t) {
            $t->index('conversation_id', 'assistant_messages_conversation_id_index');
            $t->dropIndex('assistant_messages_conv_role_created_idx');
        });
        Schema::table('enquiries', fn (Blueprint $t) => $t->dropIndex('enquiries_phone_created_idx'));
    }
};
