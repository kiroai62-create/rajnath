<?php

namespace App\Domain\Reports;

use App\Domain\Assistant\AiProviders;
use App\Domain\Astro\Vedic;
use App\Domain\Content\RashifalWriter;
use App\Domain\Notify\StaffAlerts;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Writes the first draft of a personalised report with AI from the calculated chart(s), the
 * customer's question and the period they asked for. The draft goes to Admin › Reports, where
 * Acharya Ji's team checks, edits and approves it before the customer sees anything.
 */
class ReportDrafter
{
    public function __construct(private AiProviders $ai, private SettingsRepository $settings, private AuditLogger $audit) {}

    /** Words per section the AI aims for (Admin › AI assistant › report length), 300–1500, default 700. */
    public function words(): int
    {
        return max(300, min(1500, (int) $this->settings->get('ai.reports.words', 700)));
    }

    /** Rewrites one section with AI (from the report editor); the rest of the report is kept. */
    public function redraftSection(object $job, string $key, ?string $provider = null, ?string $model = null): string
    {
        $this->choose($provider, $model);
        $defs = ReportJobs::sections($job->offering_slug, false);
        if ($job->status !== 'in_preparation' || ! isset($defs[$key]) || ! $job->chart) {
            throw new RuntimeException('This section cannot be rewritten.');
        }
        $title = (string) (DB::table('offerings as o')->join('offering_translations as t', 't.offering_id', '=', 'o.id')
            ->where('o.slug', $job->offering_slug)->where('t.locale', 'en')->value('t.title') ?: str_replace('-', ' ', $job->offering_slug));
        $start = self::periodStart($job);
        $days = (int) ($job->period_days ?: 0);
        $period = $days > 0 ? 'The predictions must cover exactly '.$start->format('d M Y').' to '.$start->addDays($days)->format('d M Y')." ($days days)." : 'Give timing for the next 12 months where needed.';
        $sky = $days > 0 ? rescue(fn () => app(RashifalWriter::class)->sky($start, $start->addDays(min($days, 730))), '', false) : '';
        [$provider, $model, $got] = $this->draftPart($title, [$key => $defs[$key]], json_decode($job->chart, true) ?: [], json_decode((string) $job->subjects, true) ?: [],
            $job->language === 'hi' ? 'Hindi (Devanagari script, simple everyday words)' : 'English (simple, warm, Indian English)', $period, $sky, $job);
        if (mb_strlen($got[$key] ?? '') < 60) {
            throw new RuntimeException($this->ai->label($provider).' returned an unusable section.');
        }
        $all = json_decode((string) $job->sections, true) ?: [];
        $all[$key] = $got[$key];
        DB::table('report_jobs')->where('id', $job->id)->update(['sections' => json_encode($all, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        $this->audit->record('report.ai_section_rewritten', null, ['job' => $job->ref, 'section' => $key, 'written_by' => $this->writtenBy()], null, 'system');

        return $got[$key];
    }

    /** First day of the period the report covers: the day the details were submitted (stored), else today (India time). */
    private static function periodStart(object $job): CarbonImmutable
    {
        return ! empty($job->period_from) ? CarbonImmutable::parse($job->period_from, 'Asia/Kolkata')->startOfDay() : CarbonImmutable::now('Asia/Kolkata')->startOfDay();
    }

    /** AI is on and drafting is not switched off (Admin › AI assistant). */
    public function available(): bool
    {
        return (bool) $this->settings->get('ai.reports.enabled', true) && $this->ai->withPurpose('report')->available();
    }

    /** AI chosen by staff for this draft (null = the "Reports" choice in Admin › AI, then the order). */
    private ?string $provider = null;

    /** Model chosen by staff for that AI (null = its normal model). */
    private ?string $model = null;

    /** @var list<array{provider: string, model: string, ok: bool, error: ?string}> every provider tried for this draft */
    private array $attempts = [];

    private function choose(?string $provider, ?string $model): void
    {
        $this->provider = $provider ?: null;
        $this->model = $model ?: null;
        $this->attempts = [];
    }

    /** The providers this draft uses, with the staff choice first. */
    private function ai(): AiProviders
    {
        return $this->ai->withPurpose('report')->prefer($this->provider, $this->model);
    }

    /** "Gemini · gemini-x" (or "Gemini · … + Mistral · …" when parts came from different AIs), max 60 characters. */
    private function writtenBy(): string
    {
        return mb_substr(collect($this->attempts)->where('ok', true)->map(fn ($a) => $this->ai->label($a['provider']).' · '.$a['model'])->unique()->implode(' + '), 0, 60);
    }

    /** Who wrote the last draft and which providers failed before it (shown to staff). */
    public function lastAttempts(): string
    {
        return $this->ai->describeAttempts($this->attempts);
    }

    /**
     * Drafts every section of the report job and saves it (status stays "in_preparation" for review).
     *
     * @throws RuntimeException when no AI provider answered or the reply was unusable
     */
    public function draft(object $job, ?string $provider = null, ?string $model = null): array
    {
        $this->choose($provider, $model);
        if ($job->status !== 'in_preparation' || ! $job->chart) {
            throw new RuntimeException('Report is not ready for drafting.');
        }
        $defs = ReportJobs::sections($job->offering_slug, false);
        $title = (string) (DB::table('offerings as o')->join('offering_translations as t', 't.offering_id', '=', 'o.id')
            ->where('o.slug', $job->offering_slug)->where('t.locale', 'en')->value('t.title') ?: str_replace('-', ' ', $job->offering_slug));
        $chart = json_decode($job->chart, true) ?: [];
        $subjects = json_decode((string) $job->subjects, true) ?: [];
        $lang = $job->language === 'hi' ? 'Hindi (Devanagari script, simple everyday words)' : 'English (simple, warm, Indian English)';
        $start = self::periodStart($job);
        $days = (int) ($job->period_days ?: 0);
        $period = $days > 0 ? 'The predictions must cover exactly the period '.$start->format('d M Y').' to '.$start->addDays($days)->format('d M Y')." ($days days). Divide timed sections by month (or by quarter for periods longer than 18 months) inside that period only." : 'Give timing for the next 12 months where a section needs timing.';
        $sky = $days > 0 ? rescue(fn () => app(RashifalWriter::class)->sky($start, $start->addDays(min($days, 730))), '', false) : '';

        // Written two sections at a time: free models limit how long one answer may be, and a cut-off answer
        // would lose every section. Each part sees the same chart, period and question.
        // A part no AI could write is left empty (staff can rewrite it alone); the draft fails only when too little came back.
        $sections = [];
        $lastError = null;
        foreach (array_chunk($defs, 2, true) as $part) {
            try {
                [, , $got] = $this->draftPart($title, $part, $chart, $subjects, $lang, $period, $sky, $job);
                $sections += $got;
            } catch (RuntimeException $e) {
                report($e);
                $lastError = $e;
            }
        }
        $sections = array_replace(array_fill_keys(array_keys($defs), ''), $sections);
        // A section that came back much shorter than asked (or not at all) is written again on its own, once.
        foreach ($sections as $k => $text) {
            if (mb_strlen($text) < $this->words() * 3) {
                try {
                    [, , $again] = $this->draftPart($title, [$k => $defs[$k]], $chart, $subjects, $lang, $period, $sky, $job);
                } catch (RuntimeException $e) {
                    report($e);
                    $lastError = $e;

                    continue;
                }
                if (mb_strlen($again[$k] ?? '') > mb_strlen($text)) {
                    $sections[$k] = $again[$k];
                }
            }
        }
        // Acharya Ji's own note is never written by the AI and never overwritten.
        $old = json_decode((string) $job->sections, true) ?: [];
        if (! empty($old[ReportJobs::NOTE])) {
            $sections = [ReportJobs::NOTE => $old[ReportJobs::NOTE]] + $sections;
        }
        if (count(array_filter($sections, fn ($t) => mb_strlen($t) >= 60)) < min(2, count($defs))) {
            throw $lastError ?? new RuntimeException('The AI returned an unusable draft. '.$this->lastAttempts());
        }
        DB::table('report_jobs')->where('id', $job->id)->where('status', 'in_preparation')->update([
            'sections' => json_encode($sections, JSON_UNESCAPED_UNICODE), 'ai_drafted_at' => now(), 'ai_provider' => $this->writtenBy(), 'ai_error' => null, 'updated_at' => now(),
        ]);
        $this->audit->record('report.ai_drafted', null, ['job' => $job->ref, 'written_by' => $this->writtenBy(), 'chosen' => $this->provider, 'chosen_model' => $this->model,
            'tried' => collect($this->attempts)->pluck('provider')->unique()->values()->all()], null, 'system');

        return $sections;
    }

    /**
     * @param  array<string, string>  $defs  the sections of this part
     * @return array{0: string, 1: string, 2: array<string, string>}
     */
    private function draftPart(string $title, array $defs, array $chart, array $subjects, string $lang, string $period, string $sky, object $job): array
    {
        $system = 'You are the senior writer for Acharya Dr. Rajnath Jha, a Vedic astrologer in Patna. Write a personalised '.$title.' report from the exact chart data given. '
            .'Use classical Parashari Jyotish (sidereal, Lahiri ayanamsha, whole-sign houses, Vimshottari dasha). Refer to real placements from the data (houses, signs, nakshatras, dasha dates); never invent positions. '
            .'Be specific, balanced and kind: no fear, no guarantees, no medical, legal or financial instructions; remedies are traditional (mantra, daan, puja, fasting, gemstone only as "consult before wearing"). '
            .'This is a paid, detailed report: go deep. In every section explain which placements, house lords, yogas, nakshatras, dasha and antardasha periods and transits lead to each point, give concrete periods with month and year, '
            .'practical advice for each period, and end with clear guidance. Do not repeat the same idea in different words. '
            ."Write in $lang. Each section: at least {$this->words()} words (more where the chart has more to say), 6–12 paragraphs separated by a blank line, no markdown headings, no bullet symbols. "
            .'Reply with ONLY a JSON object whose keys are exactly: '.implode(', ', array_keys($defs)).'.';
        $user = "Report: $title\nSections to write (key: title):\n".collect($defs)->map(fn ($t, $k) => "- $k: $t")->implode("\n")
            ."\n\n".$period
            .($job->question ? "\n\nThe customer asked: ".mb_substr($job->question, 0, 1500) : '')
            ."\n\n".$this->chartText($chart, $subjects)
            .($sky ? "\n\nPlanetary transits during the period (Lahiri, IST):\n".mb_substr($sky, 0, 3500) : '');

        $tokens = min(16000, (int) ($this->words() * count($defs) * 3.2) + 1500);   // Hindi needs about 3 tokens a word
        // An answer that is not the JSON asked for (or has no usable section) counts as a failure: the next AI writes it.
        $usable = function (string $text) use ($defs): bool {
            $j = RashifalWriter::extractJson($text);

            return collect(array_keys($defs))->contains(fn ($k) => is_string($j[$k] ?? null) && mb_strlen(trim($j[$k])) >= 60);
        };
        [$provider, $model, $text, , , , $attempts] = $this->ai()->complete([['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]], $tokens, $usable);
        array_push($this->attempts, ...$attempts);
        $json = RashifalWriter::extractJson($text);
        $out = [];
        foreach ($defs as $k => $_) {
            $v = $json[$k] ?? null;
            $out[$k] = is_string($v) ? trim(preg_replace('/^#+\s*/m', '', $v)) : '';
        }

        return [$provider, $model, $out];
    }

    /** Cache key that marks a draft being written in the background (the editor shows "AI is writing…"). */
    public static function busyKey(int $jobId): string
    {
        return 'ai.drafting.report.'.$jobId;
    }

    /**
     * Drafts and alerts the team; failures are recorded on the job so staff can retry or write by hand.
     * $provider/$model: the AI staff chose on the report page (null = the "Reports" choice, then the order).
     */
    public function draftAndNotify(int $jobId, ?string $provider = null, ?string $model = null): bool
    {
        $job = DB::table('report_jobs')->find($jobId);
        if (! $job || $job->status !== 'in_preparation') {
            Cache::forget(self::busyKey($jobId));

            return false;
        }
        $name = DB::table('users')->where('id', $job->user_id)->value('name') ?: 'A customer';
        try {
            $this->draft($job, $provider, $model);
            app(StaffAlerts::class)->send('reports.fulfil', 'AI draft ready to review', "The AI has written the draft of report {$job->ref} ({$job->offering_slug}) for $name. ".$this->lastAttempts().' Please check, edit and approve it.', route('admin.ops.report', $job->ref));

            return true;
        } catch (Throwable $e) {
            report($e);
            DB::table('report_jobs')->where('id', $job->id)->update(['ai_error' => mb_substr($e->getMessage(), 0, 250), 'updated_at' => now()]);
            app(StaffAlerts::class)->send('reports.fulfil', 'Report to prepare', "$name submitted details for report {$job->ref} ({$job->offering_slug}). The AI draft failed (".mb_substr($e->getMessage(), 0, 160).'); retry it from the report page with another AI or write it by hand.', route('admin.ops.report', $job->ref));

            return false;
        } finally {
            Cache::forget(self::busyKey($jobId));
        }
    }

    /** Compact text of the chart(s) for the prompt. */
    private function chartText(array $chart, array $subjects): string
    {
        $out = [];
        foreach ($chart['charts'] ?? [] as $i => $c) {
            $s = $subjects[$i] ?? [];
            $lines = ['Person '.($i + 1).': '.($s['name'] ?? 'Native').(isset($s['gender']) ? ' ('.$s['gender'].')' : '').', born '.($c['input']['local'] ?? '').' '.($c['input']['tz'] ?? '').(! empty($s['place']['label']) ? ' at '.$s['place']['label'] : '')];
            $lines[] = 'Lagna: '.($c['lagna']['sign_name'] ?? '?').' '.($c['lagna']['degree'] ?? '').', nakshatra '.($c['lagna']['nakshatra'] ?? '');
            $lines[] = 'Moon sign: '.($c['moon_sign']['name'] ?? '?').'; birth nakshatra '.($c['nakshatra']['name'] ?? '?').' pada '.($c['nakshatra']['pada'] ?? '?');
            foreach ($c['planets'] ?? [] as $p) {
                if (! ($p['classical'] ?? false)) {
                    continue;
                }
                $lines[] = $p['name'].': '.$p['sign_name'].' '.$p['degree'].', house '.$p['house'].', '.$p['nakshatra'].' pada '.$p['pada'].(($p['retro'] ?? false) && ! in_array($p['name'], ['Rahu', 'Ketu'], true) ? ', retrograde' : '').', navamsa '.(Vedic::SIGNS[$p['navamsa_sign']] ?? '');
            }
            foreach ($c['houses'] ?? [] as $h => $house) {
                $lines[] = "House $h: ".$house['sign_name'].' (lord '.ucfirst((string) $house['lord']).')'.($house['planets'] ? ' with '.implode(', ', array_map('ucfirst', $house['planets'])) : '');
            }
            $now = now()->format('Y-m-d');
            foreach ($c['dasha']['periods'] ?? [] as $d) {
                if ($d['end'] < $now) {
                    continue;
                }
                $antar = collect($d['antardasha'])->filter(fn ($a) => $a['end'] >= $now)->take(6)->map(fn ($a) => ucfirst($a['lord']).' '.$a['start'].'→'.$a['end'])->implode('; ');
                $lines[] = 'Mahadasha '.ucfirst($d['lord']).' '.$d['start'].'→'.$d['end'].($antar ? ' (antardashas: '.$antar.')' : '');
                if (count(array_filter($lines, fn ($l) => str_starts_with($l, 'Mahadasha'))) >= 2) {
                    break;
                }
            }
            if (isset($c['manglik'])) {
                $lines[] = 'Manglik check: '.mb_substr(json_encode($c['manglik'], JSON_UNESCAPED_UNICODE), 0, 300);
            }
            $out[] = implode("\n", $lines);
        }
        if (isset($chart['matching'])) {
            $out[] = 'Ashtakoota guna milan: '.mb_substr(json_encode($chart['matching'], JSON_UNESCAPED_UNICODE), 0, 1200);
        }

        return "Chart data:\n".implode("\n\n", $out);
    }
}
