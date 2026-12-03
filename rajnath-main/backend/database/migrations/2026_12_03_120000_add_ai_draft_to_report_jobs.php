<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI-drafted reports: the AI writes the first draft as soon as the details arrive; staff review
 * and approve it. period_days is how far ahead the customer wants the predictions (Varshphal for
 * 90 days, 1 year, 2 years…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_jobs', function (Blueprint $table) {
            $table->unsignedSmallInteger('period_days')->nullable()->after('question');
            $table->dateTime('ai_drafted_at')->nullable()->after('period_days');
            $table->string('ai_provider', 60)->nullable()->after('ai_drafted_at');
            $table->string('ai_error', 255)->nullable()->after('ai_provider');
            $table->foreignId('approved_by')->nullable()->after('assigned_to')->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable()->after('approved_by');
        });
    }

    public function down(): void
    {
        Schema::table('report_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['period_days', 'ai_drafted_at', 'ai_provider', 'ai_error', 'approved_at']);
        });
    }
};
