<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - report_jobs.period_from: first day (IST) of the prediction period, fixed when the customer submits the details,
 *   so the admin page no longer shows a start date that moves with every save.
 * - reviews.created_by: the staff member who typed in an offline review; they may not publish it themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_jobs', function (Blueprint $table) {
            $table->date('period_from')->nullable()->after('period_days');
        });
        Schema::table('reviews', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('report_jobs', fn (Blueprint $t) => $t->dropColumn('period_from'));
        Schema::table('reviews', fn (Blueprint $t) => $t->dropColumn('created_by'));
    }
};
