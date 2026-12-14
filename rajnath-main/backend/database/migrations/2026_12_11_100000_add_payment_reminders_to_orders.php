<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-ups for bookings left before paying: up to two reminders (after 2 and 5 hours). cancel_reason tells a
 * time slot released automatically ("expired") from an order the customer cancelled themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('payment_reminders')->default(0)->after('paid_at');
            $table->string('cancel_reason', 12)->nullable()->after('payment_reminders');
            // Date and time fixed by the team for services booked without a calendar slot (site visit, home puja…).
            $table->dateTime('appointment_at')->nullable()->after('cancel_reason');
            $table->string('appointment_note', 500)->nullable()->after('appointment_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_reminders', 'cancel_reason', 'appointment_at', 'appointment_note']);
        });
    }
};
