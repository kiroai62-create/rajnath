<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Background AI drafts never overwrite what staff saved meanwhile:
 * - content_version: raised on every save of the text (staff or AI). A draft job remembers the version it started
 *   from; when it changed, the AI text only fills empty sections and the full AI draft is kept in ai_suggestion.
 * - ai_suggestion: that AI draft (JSON, section => text), shown next to each section in the editor.
 * Reports already in preparation get the period start the admin page showed (the day the details came, IST), so the
 * AI writes for the same dates staff see.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_jobs', function (Blueprint $table) {
            $table->unsignedInteger('content_version')->default(0)->after('sections');
            $table->longText('ai_suggestion')->nullable()->after('content_version');
        });
        Schema::table('palm_readings', function (Blueprint $table) {
            $table->unsignedInteger('content_version')->default(0)->after('report');
            $table->longText('ai_suggestion')->nullable()->after('content_version');
        });
        DB::table('report_jobs')->whereNull('period_from')->where('status', 'in_preparation')->orderBy('id')->each(function ($j) {
            DB::table('report_jobs')->where('id', $j->id)->update(['period_from' => Carbon::parse($j->updated_at ?? $j->created_at, 'UTC')->tz('Asia/Kolkata')->toDateString()]);
        });
    }

    public function down(): void
    {
        Schema::table('report_jobs', fn (Blueprint $t) => $t->dropColumn(['content_version', 'ai_suggestion']));
        Schema::table('palm_readings', fn (Blueprint $t) => $t->dropColumn(['content_version', 'ai_suggestion']));
    }
};
