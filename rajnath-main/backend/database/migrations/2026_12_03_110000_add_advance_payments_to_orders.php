<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advance payments: services (other than consultations with Acharya Ji) are booked with a 5 %
 * advance. The advance order remembers the balance still due; the balance is paid through a
 * second order linked by parent_order_id. Reports unlock their full PDF once nothing is due.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('balance_due_minor')->default(0)->after('payable_minor');
            $table->dateTime('balance_paid_at')->nullable()->after('balance_due_minor');
            $table->foreignId('parent_order_id')->nullable()->after('balance_paid_at')->constrained('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_order_id');
            $table->dropColumn(['balance_due_minor', 'balance_paid_at']);
        });
    }
};
