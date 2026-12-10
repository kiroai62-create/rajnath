<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Free-tool analytics count only people: a website calculation is "verified" when the same browser
 * showed a real page view (confirmed by the page's script). Runs by crawlers and scripts never get
 * verified and are left out of every number. Existing runs are verified when their visitor has a
 * confirmed page view; app runs always are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tool_runs', function (Blueprint $table) {
            $table->dateTime('verified_at')->nullable()->after('locale');
            $table->index(['verified_at', 'created_at']);
        });
        DB::table('tool_runs')->where('channel', 'app')->update(['verified_at' => DB::raw('created_at')]);
        DB::table('tool_runs')->where('channel', 'web')->whereNotNull('user_id')->update(['verified_at' => DB::raw('created_at')]);
        DB::table('tool_runs')->where('channel', 'web')->whereNull('verified_at')->whereNotNull('visitor')
            ->whereIn('visitor', DB::table('analytics_events')->where('type', 'pageview')->whereNotNull('visitor')->select('visitor'))
            ->update(['verified_at' => DB::raw('created_at')]);
        // Old "tool used" events from browsers that never showed a page (crawlers, scripts).
        DB::table('analytics_events')->where('type', 'tool_run')->where('channel', 'web')->whereNull('user_id')
            ->where(fn ($w) => $w->whereNull('visitor')->orWhereNotIn('visitor', DB::table('analytics_events')->where('type', 'pageview')->whereNotNull('visitor')->select('visitor')))
            ->delete();
    }

    public function down(): void
    {
        Schema::table('tool_runs', function (Blueprint $table) {
            $table->dropIndex(['verified_at', 'created_at']);
            $table->dropColumn('verified_at');
        });
    }
};
