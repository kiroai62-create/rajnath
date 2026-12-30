<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead pipeline for Justdial and other leads: automatic WhatsApp follow-ups (step, next time, replied), who handles
 * the lead, whether the team should call, and the order it turned into. Chats that sent STOP are remembered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->unsignedTinyInteger('follow_up_step')->default(0)->after('handled_by');
            $table->dateTime('next_follow_up_at')->nullable()->after('follow_up_step');
            $table->dateTime('last_contacted_at')->nullable()->after('next_follow_up_at');
            $table->dateTime('replied_at')->nullable()->after('last_contacted_at');
            $table->boolean('automation_paused')->default(false)->after('replied_at');
            $table->boolean('needs_call')->default(false)->after('automation_paused');
            $table->foreignId('assigned_to')->nullable()->after('needs_call');
            $table->foreignId('order_id')->nullable()->after('assigned_to');
            $table->index(['next_follow_up_at', 'status'], 'enquiries_follow_up_due_idx');
            $table->index(['needs_call', 'status'], 'enquiries_needs_call_idx');
        });
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->dateTime('opted_out_at')->nullable()->after('last_outbound_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contacts', fn (Blueprint $t) => $t->dropColumn('opted_out_at'));
        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropIndex('enquiries_follow_up_due_idx');
            $table->dropIndex('enquiries_needs_call_idx');
            $table->dropColumn(['follow_up_step', 'next_follow_up_at', 'last_contacted_at', 'replied_at', 'automation_paused', 'needs_call', 'assigned_to', 'order_id']);
        });
    }
};
