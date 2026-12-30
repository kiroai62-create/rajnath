<?php

namespace App\Domain\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Numbers for Admin › Analytics. Dates are chosen and shown in India time; events are stored
 * in UTC. Every list is a small grouped query over analytics_events or tool_runs.
 */
class Reports
{
    /** India time offset used to group rows by Indian calendar day. */
    private const IST = 'INTERVAL 330 MINUTE';

    public CarbonImmutable $from;

    public CarbonImmutable $to;

    public function __construct(?string $from = null, ?string $to = null, int $days = 30)
    {
        $tz = 'Asia/Kolkata';
        $this->to = $to ? CarbonImmutable::parse($to, $tz)->endOfDay() : CarbonImmutable::now($tz)->endOfDay();
        $this->from = $from ? CarbonImmutable::parse($from, $tz)->startOfDay() : $this->to->subDays(max(1, $days) - 1)->startOfDay();
        if ($this->from->greaterThan($this->to)) {
            [$this->from, $this->to] = [$this->to->startOfDay(), $this->from->endOfDay()];
        }
    }

    public function events(string|array $type, string $channel = 'web'): Builder
    {
        return DB::table('analytics_events')->whereIn('type', (array) $type)->where('channel', $channel)
            ->whereBetween('occurred_at', [$this->from->utc(), $this->to->utc()]);
    }

    /** @return array<string, int|float> */
    public function websiteTotals(): array
    {
        $pv = $this->events('pageview');
        $sessions = (int) (clone $pv)->distinct()->count('session');
        // Google Analytics 4 definitions: an engaged session lasted 10 seconds or more on screen, or had two or more
        // page views; bounce rate is the share of sessions that were not engaged.
        $perSession = $this->events(['pageview', 'engage'])->select('session')
            ->selectRaw("sum(type = 'pageview') as views, sum(case when type = 'engage' then value else 0 end) as secs")->groupBy('session')->havingRaw('views > 0');
        $engagedSessions = (int) DB::query()->fromSub($perSession, 's')->where(fn ($w) => $w->where('views', '>=', 2)->orWhere('secs', '>=', 10))->count();
        $engaged = (int) $this->events('engage')->sum('value');
        $depth = $this->events('engage')->whereNotNull('depth')->avg('depth');

        return [
            'visitors' => (int) (clone $pv)->distinct()->count('visitor'),
            'new_visitors' => (int) (clone $pv)->where('is_new', true)->count(),
            'sessions' => $sessions,
            'pageviews' => (int) (clone $pv)->count(),
            'signed_in' => (int) (clone $pv)->whereNotNull('user_id')->distinct()->count('user_id'),
            'pages_per_session' => $sessions ? round((clone $pv)->count() / $sessions, 1) : 0,
            'engaged_sessions' => $engagedSessions,
            'engagement_rate' => $sessions ? (int) round($engagedSessions * 100 / $sessions) : 0,
            'bounce_rate' => $sessions ? (int) round(($sessions - $engagedSessions) * 100 / $sessions) : 0,
            'avg_depth' => $depth !== null ? (int) round((float) $depth) : null,
            'avg_seconds' => $sessions ? (int) round($engaged / $sessions) : 0,
            'clicks' => (int) $this->events('click')->count(),
            'live' => (int) DB::table('analytics_events')->where('channel', 'web')->whereIn('type', ['pageview', 'click', 'engage'])
                ->where('occurred_at', '>=', now()->subMinutes(5))->distinct()->count('visitor'),
        ];
    }

    /**
     * Per-day counts for a chart: [[Y-m-d, value, value2], …] over the whole range.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    public function daily(Builder $q, string $countA = 'count(*)', string $countB = 'count(distinct visitor)', string $col = 'occurred_at'): array
    {
        $rows = $q->selectRaw("DATE(DATE_ADD($col, ".self::IST.")) as d, $countA as a, $countB as b")->groupBy('d')->get()->keyBy('d');
        $out = [];
        for ($d = $this->from; $d->lessThanOrEqualTo($this->to); $d = $d->addDay()) {
            $k = $d->toDateString();
            $out[] = [$k, (int) ($rows[$k]->a ?? 0), (int) ($rows[$k]->b ?? 0)];
        }

        return $out;
    }

    /**
     * Top values of a column with their count and unique visitors.
     *
     * @return list<object{key: ?string, n: int, v: int}>
     */
    public function top(Builder $q, string $column, int $limit = 10): array
    {
        return $q->selectRaw("$column as k, count(*) as n, count(distinct visitor) as v")->groupBy('k')->orderByDesc('n')->limit($limit)->get()->all();
    }

    /** @return list<object> Pages where visits start. */
    public function entryPages(int $limit = 10): array
    {
        $first = $this->events('pageview')->selectRaw('min(id) as id')->groupBy('session');

        return DB::table('analytics_events')->whereIn('id', $first)->selectRaw('path as k, count(*) as n, count(distinct visitor) as v')
            ->groupBy('k')->orderByDesc('n')->limit($limit)->get()->all();
    }

    /**
     * Recent visits for the visitor explorer, newest first: who (signed-in name), where from, device, entry page,
     * pages, time on screen. Names are only looked up with $withNames (callers pass customers.view).
     */
    public function sessions(array $filters = [], int $perPage = 40, string $pageName = 'page', bool $withNames = false): LengthAwarePaginator
    {
        $q = $this->events(['pageview', 'engage', 'click'])
            ->when($filters['sessions'] ?? null, fn ($w, $sub) => $w->whereIn('session', $sub))
            ->when($filters['signed_in'] ?? false, fn ($w) => $w->whereNotNull('user_id'))
            ->when($filters['country'] ?? null, fn ($w, $c) => $w->where('country', $c))
            ->when($filters['device'] ?? null, fn ($w, $d) => $w->where('device', $d))
            ->when($filters['source'] ?? null, fn ($w, $s) => $s === 'direct' ? $w->whereNull('referrer') : $w->where('referrer', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->when($filters['visitor'] ?? null, fn ($w, $v) => $w->where('visitor', $v))
            ->select('session')
            ->selectRaw("min(occurred_at) as started, max(occurred_at) as ended, max(visitor) as visitor, max(user_id) as user_id, max(country) as country,
                max(device) as device, max(os) as os, max(browser) as browser, max(referrer) as referrer, max(utm_campaign) as campaign,
                sum(type = 'pageview') as views, sum(type = 'click') as clicks, sum(case when type = 'engage' then value else 0 end) as secs,
                max(case when type = 'engage' then depth end) as depth, max(is_new) as is_new, min(case when type = 'pageview' then id end) as first_id")
            ->groupBy('session')->havingRaw('views > 0')->orderByDesc('started');

        $page = $q->paginate($perPage, ['*'], $pageName)->withQueryString();
        $entry = DB::table('analytics_events')->whereIn('id', collect($page->items())->pluck('first_id')->filter())->pluck('path', 'id');
        $names = $withNames ? DB::table('users')->whereIn('id', collect($page->items())->pluck('user_id')->filter())->pluck('name', 'id') : collect();
        foreach ($page->items() as $row) {
            $row->entry = $entry[$row->first_id] ?? null;
            $row->name = $row->user_id ? ($names[$row->user_id] ?? null) : null;
        }

        return $page;
    }

    /** SQL: which free tool or free page a path belongs to (null for other pages). */
    public const FREE_KEY = "CASE WHEN path LIKE '/tools/%' THEN SUBSTRING_INDEX(SUBSTRING(path, 8), '/', 1) WHEN path = '/tools' THEN 'tools'
        WHEN path LIKE '/panchang%' THEN 'panchang' WHEN path LIKE '/muhurat%' THEN 'muhurat' WHEN path LIKE '/festivals%' THEN 'festivals'
        WHEN path LIKE '/calendar%' THEN 'calendar' WHEN path LIKE '/gochar%' THEN 'gochar' WHEN path LIKE '/navagraha%' THEN 'navagraha'
        WHEN path LIKE '/rashifal%' OR path LIKE '/rashi/%' THEN 'rashifal' WHEN path LIKE '/learn%' THEN 'learn' END";

    private function freeEvents(string|array $type): Builder
    {
        return $this->events($type)->where(fn ($w) => $w->where('path', 'like', '/tools%')->orWhere('path', 'like', '/panchang%')->orWhere('path', 'like', '/muhurat%')
            ->orWhere('path', 'like', '/festivals%')->orWhere('path', 'like', '/calendar%')->orWhere('path', 'like', '/gochar%')->orWhere('path', 'like', '/navagraha%')
            ->orWhere('path', 'like', '/rashi%')->orWhere('path', 'like', '/learn%'));
    }

    /**
     * Each free tool and free page: views, people, total and average time on screen, scroll, calculations made,
     * PDFs, and the share of people who made a calculation. Only real browsers (confirmed page views) are counted.
     *
     * @return list<object{k: string, views: int, people: int, secs: int, avg_secs: int, depth: ?int, runs: int, pdfs: int, conversion: ?int}>
     */
    public function freeToolEngagement(): array
    {
        $views = $this->freeEvents('pageview')->selectRaw(self::FREE_KEY.' as k, count(*) as views, count(distinct visitor) as people')->groupBy('k')->get()->keyBy('k');
        $time = $this->freeEvents('engage')->selectRaw(self::FREE_KEY.' as k, sum(value) as secs, avg(depth) as depth, count(*) as n')->groupBy('k')->get()->keyBy('k');
        $runs = $this->toolRuns()->where('channel', 'web')->selectRaw('tool as k, count(*) as runs, sum(pdf_downloads) as pdfs, count(distinct visitor) as people')->groupBy('k')->get()->keyBy('k');
        $out = [];
        foreach ($views as $k => $v) {
            $t = $time[$k] ?? null;
            $r = $runs[$k] ?? null;
            $out[] = (object) ['k' => (string) $k, 'views' => (int) $v->views, 'people' => (int) $v->people, 'secs' => (int) ($t->secs ?? 0),
                'avg_secs' => $t && $t->n ? (int) round($t->secs / max(1, (int) $v->views)) : 0, 'depth' => $t && $t->depth !== null ? (int) round((float) $t->depth) : null,
                'runs' => (int) ($r->runs ?? 0), 'pdfs' => (int) ($r->pdfs ?? 0),
                'conversion' => $r && $v->people ? (int) min(100, round($r->people * 100 / $v->people)) : null];
        }
        usort($out, fn ($a, $b) => $b->views <=> $a->views);

        return $out;
    }

    /** @return array{people: int, views: int, secs: int, avg_visit_secs: int} totals of the free pages */
    public function freeToolTotals(): array
    {
        $people = (int) $this->freeEvents('pageview')->distinct()->count('visitor');
        $secs = (int) $this->freeEvents('engage')->sum('value');
        $sessions = (int) $this->freeEvents('pageview')->distinct()->count('session');

        return ['people' => $people, 'views' => (int) $this->freeEvents('pageview')->count(), 'secs' => $secs, 'avg_visit_secs' => $sessions ? (int) round($secs / $sessions) : 0];
    }

    /**
     * Visits that opened a free tool or free page, newest first, with the time spent on free pages, the tools used
     * and the whole visit (pages, clicks, time) like the visitor explorer. Names only with $withNames.
     */
    public function freeToolSessions(int $perPage = 25, bool $withNames = false): LengthAwarePaginator
    {
        $page = $this->sessions(['sessions' => $this->freeEvents('pageview')->select('session')->distinct()], $perPage, 'vpage', $withNames);
        $ids = collect($page->items())->pluck('session');
        $free = $this->freeEvents('engage')->whereIn('session', $ids)->selectRaw('session, sum(value) as secs')->groupBy('session')->pluck('secs', 'session');
        $pages = $this->freeEvents('pageview')->whereIn('session', $ids)->selectRaw('session, group_concat(distinct '.self::FREE_KEY.' separator ",") as tools')->groupBy('session')->pluck('tools', 'session');
        foreach ($page->items() as $row) {
            $row->free_secs = (int) ($free[$row->session] ?? 0);
            $row->free_pages = array_values(array_filter(explode(',', (string) ($pages[$row->session] ?? ''))));
            $row->runs = (int) DB::table('tool_runs')->whereNotNull('verified_at')->where('visitor', $row->visitor)
                ->whereBetween('created_at', [CarbonImmutable::parse($row->started, 'UTC')->subMinute(), CarbonImmutable::parse($row->ended, 'UTC')->addMinutes(5)])->count();
        }

        return $page;
    }

    /** Seconds the same browser spent on a calculator's page around one run (the run's "time on page"). */
    public static function timeOnToolPage(?string $visitor, string $tool, CarbonImmutable $at): int
    {
        if (! $visitor) {
            return 0;
        }
        $path = ToolHistory::isCalculator($tool) ? '/tools/'.$tool : '/'.$tool;

        return (int) DB::table('analytics_events')->where('type', 'engage')->where('visitor', $visitor)->where('path', 'like', $path.'%')
            ->whereBetween('occurred_at', [$at->subMinutes(30), $at->addMinutes(60)])->sum('value');
    }

    /** @return list<object> Clicked links and buttons. */
    public function topClicks(int $limit = 15): array
    {
        return $this->events('click')->selectRaw('label, target, count(*) as n, count(distinct visitor) as v')
            ->groupBy('label', 'target')->orderByDesc('n')->limit($limit)->get()->all();
    }

    /** @return list<object{tool: string, runs: int, people: int, pdfs: int, web: int, app: int, signed_in: int}> */
    public function toolTotals(): array
    {
        return DB::table('tool_runs')->whereBetween('created_at', [$this->from->utc(), $this->to->utc()])->whereNotNull('verified_at')
            ->selectRaw("tool, count(*) as runs, count(distinct coalesce(visitor, concat('u', user_id), id)) as people, sum(pdf_downloads) as pdfs,
                sum(channel = 'web') as web, sum(channel = 'app') as app, sum(user_id is not null) as signed_in")
            ->groupBy('tool')->orderByDesc('runs')->get()->all();
    }

    /** People's calculator and lookup runs (crawlers and scripts are never verified). */
    public function toolRuns(): Builder
    {
        return DB::table('tool_runs')->whereBetween('created_at', [$this->from->utc(), $this->to->utc()])->whereNotNull('verified_at');
    }

    /** @return array<string, int> */
    public function appTotals(): array
    {
        return [
            'opens' => (int) $this->events('app_open', 'app')->count(),
            'devices' => (int) $this->events(['app_open', 'app_call', 'app_screen'], 'app')->distinct()->count('visitor'),
            'signed_in' => (int) $this->events(['app_open', 'app_call', 'app_screen'], 'app')->whereNotNull('user_id')->distinct()->count('user_id'),
            'calls' => (int) $this->events('app_call', 'app')->count(),
            'tool_runs' => (int) $this->toolRuns()->where('channel', 'app')->count(),
            'today' => (int) DB::table('analytics_events')->where('channel', 'app')->where('type', 'app_open')
                ->where('occurred_at', '>=', CarbonImmutable::now('Asia/Kolkata')->startOfDay()->utc())->distinct()->count('visitor'),
        ];
    }

    /** Readable name for an API route used by the app. */
    public static function feature(?string $route): string
    {
        $r = (string) $route;
        $map = [
            'api/v1/tools' => 'Calculators', 'api/v1/panchang' => 'Panchang', 'api/v1/horoscopes' => 'Rashifal', 'api/v1/rashi' => 'Rashifal (sign page)',
            'api/v1/gochar' => 'Grah gochar', 'api/v1/muhurat' => 'Shubh muhurat', 'api/v1/festivals' => 'Festivals', 'api/v1/calendar' => 'Vrat calendar',
            'api/v1/catalogue' => 'Services', 'api/v1/store' => 'Gem store', 'api/v1/blog' => 'Articles', 'api/v1/gallery' => 'Gallery', 'api/v1/reviews' => 'Reviews',
            'api/v1/assistant' => 'AI assistant', 'api/v1/checkout' => 'Checkout', 'api/v1/bookings' => 'Bookings', 'api/v1/orders' => 'Orders',
            'api/v1/reports' => 'Reports', 'api/v1/palmistry' => 'Palmistry', 'api/v1/puja' => 'Puja', 'api/v1/enquiries' => 'Enquiries',
            'api/v1/birth-profiles' => 'Birth profiles', 'api/v1/wallet' => 'Wallet', 'api/v1/site' => 'About & contact', 'api/v1/faq' => 'FAQ',
            'api/v1/navagraha' => 'Nine planets', 'api/v1/practitioners' => 'Astrologers', 'api/v1/profile' => 'About Acharya Ji', 'api/v1/places' => 'Place search',
        ];
        foreach ($map as $prefix => $name) {
            if (str_starts_with($r, $prefix)) {
                return $name;
            }
        }

        return $r !== '' ? $r : 'Other';
    }
}
