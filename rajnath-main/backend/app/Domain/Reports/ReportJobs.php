<?php

namespace App\Domain\Reports;

use App\Domain\Astro\KundliService;
use App\Domain\Astro\Matching;
use App\Domain\Notify\Notifier;
use App\Domain\Notify\StaffAlerts;
use App\Domain\Payments\PaymentPlan;
use App\Domain\Reviews\Reviews;
use App\Models\BirthProfile;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Personalised reports. After the booking the customer chooses birth profile(s) and, for timed
 * reports such as Varshphal, how many days ahead to cover; the system calculates the chart(s)
 * (Swiss Ephemeris) and the AI writes a first draft of every section at once (ReportDrafter).
 * Acharya Ji's team reviews, edits and approves the draft; only then does the customer see it.
 * Reports booked with an advance show a preview until the balance is paid, then the full PDF.
 *
 * States: awaiting_details → in_preparation → completed; any state except completed → cancelled
 * (staff, or when the order is fully refunded). Approval is a conditional UPDATE on in_preparation,
 * so the customer is notified once even after a double click or two staff approving together.
 */
class ReportJobs
{
    /** Report-specific sections. Unlisted reports use DEFAULT. */
    public const SECTIONS = [
        'premium-personalized-kundli' => ['personality' => 'Personality and nature', 'career' => 'Career and work', 'finance' => 'Money and wealth', 'marriage' => 'Marriage and relationships', 'health' => 'Health tendencies', 'dasha' => 'Your current and coming dashas', 'doshas' => 'Doshas and yogas', 'remedies' => 'Remedies'],
        'couple-kundli-compatibility-report' => ['guna' => 'Guna milan explained', 'manglik' => 'Manglik assessment for both', 'seventh' => '7th house and Venus', 'navamsa' => 'Navamsa comparison', 'timing' => 'Favourable timing', 'remedies' => 'Remedies and advice'],
        'career-report' => ['tenth' => '10th house and its lord', 'strengths' => 'Strengths for work', 'fields' => 'Suitable fields', 'periods' => 'Strong and weak periods', 'remedies' => 'Remedies'],
        'dhanyog-finance-report' => ['dhana' => 'Dhana yogas in your chart', 'second_eleventh' => '2nd and 11th houses', 'periods' => 'Financial periods ahead', 'cautions' => 'Cautions', 'remedies' => 'Remedies'],
        'love-report' => ['nature' => 'How you love', 'fifth_seventh' => '5th and 7th houses', 'venus' => 'Venus and the Moon', 'timing' => 'Relationship timing', 'advice' => 'Advice'],
        'sade-sati-report' => ['status' => 'Your Sade Sati status', 'phases' => 'Phase-by-phase effects', 'saturn' => 'Saturn in your chart', 'remedies' => 'Remedies'],
        'kaal-sarp-and-manglik-dosh-report' => ['kaal_sarp' => 'Kaal Sarp assessment', 'manglik' => 'Manglik assessment', 'cancellations' => 'Cancellations and severity', 'remedies' => 'Remedies'],
        'varshphal-yearly-report' => ['overview' => 'The year ahead', 'months' => 'Month by month', 'career' => 'Career and money', 'family' => 'Family and health', 'remedies' => 'Remedies'],
        'printed-lifetime-kundli' => ['personality' => 'Personality and nature', 'career' => 'Education and career', 'wealth' => 'Wealth and property', 'marriage' => 'Marriage and family', 'health' => 'Health tendencies', 'dasha' => 'Life periods (dasha) and timing', 'doshas' => 'Yogas and doshas', 'remedies' => 'Remedies'],
        'ask-one-question' => ['answer' => 'Answer to your question', 'reasoning' => 'What the chart shows', 'advice' => 'Advice'],
    ];

    public const DEFAULT = ['overview' => 'Overview', 'analysis' => 'Detailed analysis', 'timing' => 'Timing', 'remedies' => 'Remedies and guidance'];

    /** Longest prediction period a customer may ask for (5 years). */
    public const MAX_PERIOD_DAYS = 1825;

    /** Reports whose predictions cover a period chosen by the customer, with the default length in days. */
    public const PERIOD_DEFAULTS = ['varshphal-yearly-report' => 365, 'sade-sati-report' => 1095, 'career-report' => 365, 'dhanyog-finance-report' => 365, 'love-report' => 365];

    public static function defaultPeriod(string $slug): ?int
    {
        return self::PERIOD_DEFAULTS[$slug] ?? null;
    }

    /** Whether the customer is asked how many days ahead the report should cover. */
    public static function hasPeriod(string $slug): bool
    {
        return isset(self::PERIOD_DEFAULTS[$slug]) || ! str_starts_with($slug, 'ask-');
    }

    /** "Next 90 days", "Next 2 years"… */
    public static function periodLabel(?int $days): ?string
    {
        if (! $days) {
            return null;
        }
        if ($days % 365 === 0) {
            return 'Next '.($days / 365).' '.($days === 365 ? 'year' : 'years');
        }
        if ($days % 30 === 0 && $days >= 60) {
            return 'Next '.($days / 30).' months';
        }

        return 'Next '.$days.' '.($days === 1 ? 'day' : 'days');
    }

    public function __construct(private KundliService $kundli, private AuditLogger $audit) {}

    /** Optional section only Acharya Ji writes (never the AI): shown first in the report and the PDF. */
    public const NOTE = 'acharya_note';

    public const NOTE_TITLE = "Acharya Ji's personal guidance";

    /**
     * Sections of a report, in order. With $withNote the personal note of Acharya Ji comes first.
     *
     * @return array<string, string>
     */
    public static function sections(string $slug, bool $withNote = true): array
    {
        $defs = self::SECTIONS[$slug] ?? self::DEFAULT;

        return $withNote ? [self::NOTE => self::NOTE_TITLE] + $defs : $defs;
    }

    /** Reports that are printed and posted to the customer (they also need a delivery address). */
    public const PRINTED = ['printed-lifetime-kundli'];

    /** Postage for a printed report (Admin › Payments setup), ₹100 until changed. */
    public static function deliveryFee(): int
    {
        return max(0, (int) app(SettingsRepository::class)->get('reports.printed_delivery_minor', 10000));
    }

    public static function printed(string $slug): bool
    {
        return in_array($slug, self::PRINTED, true);
    }

    /** @return array<string, list<mixed>> delivery address rules for printed reports */
    public static function deliveryRules(): array
    {
        return [
            'delivery_name' => ['required', 'string', 'max:120'],
            'delivery_phone' => ['required', 'regex:/^(?:\+?91)?[6-9]\d{9}$/'],
            'delivery_address' => ['required', 'string', 'max:400'],
            'delivery_city' => ['required', 'string', 'max:100'],
            'delivery_pincode' => ['required', 'regex:/^[1-9]\d{5}$/'],
        ];
    }

    /** @param array<string, mixed> $d validated input @return array<string, string>|null */
    public static function delivery(array $d): ?array
    {
        return isset($d['delivery_address']) ? ['name' => $d['delivery_name'], 'phone' => $d['delivery_phone'], 'address' => $d['delivery_address'],
            'city' => $d['delivery_city'], 'pincode' => $d['delivery_pincode']] : null;
    }

    public static function needsTwo(string $slug): bool
    {
        return (bool) preg_match('/couple|compatib|love-compatibility/', $slug);
    }

    public function onOrderPaid(object $order, array $snap): void
    {
        DB::table('report_jobs')->insertOrIgnore([
            'ref' => (string) Str::ulid(), 'user_id' => $order->user_id, 'order_id' => $order->id, 'offering_slug' => $snap['offering']['slug'],
            'status' => 'awaiting_details', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $d = $snap['details']['report'] ?? null;
        $u = $d ? User::find($order->user_id) : null;
        if ($u) {
            try {
                $this->submitDetails(DB::table('report_jobs')->where('order_id', $order->id)->first(), $u, $d['profiles'], $d['language'], $d['question'], $d['delivery'] ?? null, $d['period_days'] ?? null);
            } catch (\Throwable $e) {
                report($e); // the customer is asked for the details again from the report page
            }
        }
    }

    public function submitDetails(object $job, User $u, array $profileRefs, string $language, ?string $question, ?array $delivery = null, ?int $periodDays = null): void
    {
        $periodDays = $periodDays ? max(1, min(self::MAX_PERIOD_DAYS, $periodDays)) : self::defaultPeriod($job->offering_slug);
        abort_unless($job->user_id === $u->id, 404);
        if ($job->status !== 'awaiting_details') {
            throw ValidationException::withMessages(['profile_a' => 'Details were already submitted.']);
        }
        if (self::printed($job->offering_slug) && ! $delivery) {
            throw ValidationException::withMessages(['delivery_address' => 'Add the address where we should post your printed Kundli.']);
        }
        $profiles = [];
        foreach ($profileRefs as $ref) {
            $p = BirthProfile::where('user_id', $u->id)->where('ref', $ref)->first();
            if (! $p) {
                throw ValidationException::withMessages(['profile_a' => 'Choose your saved birth profile.']);
            }
            if (! $p->birth_utc) {
                throw ValidationException::withMessages(['profile_a' => $p->name.': a birth time is needed for this report. Edit the profile and add the time.']);
            }
            $profiles[] = $p;
        }
        $charts = [];
        foreach ($profiles as $p) {
            $charts[] = $this->kundli->chart(\DateTimeImmutable::createFromMutable($p->birth_utc->toDateTime()), $p->lat, $p->lng, $p->tz_name);
        }
        $extra = [];
        if (count($charts) === 2) {
            $pick = fn ($c) => ['nak' => $c['nakshatra']['index'], 'sign' => $c['moon_sign']['sign'], 'moon_lon' => $c['planets']['moon']['lon']];
            $extra['matching'] = Matching::ashtakoota($pick($charts[0]), $pick($charts[1]));
        }
        DB::table('report_jobs')->where('id', $job->id)->update([
            'subjects' => json_encode(array_map(fn ($p) => $p->toApi(), $profiles), JSON_UNESCAPED_UNICODE),
            'chart' => json_encode(['charts' => $charts] + $extra, JSON_UNESCAPED_UNICODE),
            'language' => $language, 'question' => $question, 'status' => 'in_preparation', 'period_days' => $periodDays,
            'period_from' => now('Asia/Kolkata')->toDateString(), 'updated_at' => now(),
            'delivery' => $delivery ? Crypt::encryptString(json_encode($delivery, JSON_UNESCAPED_UNICODE)) : null,
        ]);
        $this->audit->record('report.details_submitted', null, ['job' => $job->ref], $u);
        app(Notifier::class)->send($u, 'report', 'Report details received', 'Thank you. Your report is being prepared and we will notify you when it is ready.', $job->ref, route('account.reports.show', $job->ref));
        if (app(ReportDrafter::class)->available()) {
            // The AI writes the first draft right away; the team is alerted when it is ready to review.
            ReportDrafter::queue((int) $job->id);
        } else {
            app(StaffAlerts::class)->send('reports.fulfil', 'Report to prepare', $u->name.' submitted details for report '.$job->ref.' ('.$job->offering_slug.'). AI is off, so please write it by hand.', route('admin.ops.report', $job->ref));
        }
    }

    /**
     * Saves the staff text (and with $complete approves it). An AI-drafted report is not approved while a section is
     * empty unless $allowEmpty (staff ticked "send with empty sections").
     */
    public function save(object $job, array $sections, bool $complete, User $staff, bool $allowEmpty = false): void
    {
        if ($job->status !== 'in_preparation') {
            throw ValidationException::withMessages(['sections' => 'This report is not open for writing.']);
        }
        $defs = self::sections($job->offering_slug);
        $clean = [];
        foreach ($defs as $k => $_) {
            $clean[$k] = trim((string) ($sections[$k] ?? ''));
        }
        if ($complete && count(array_filter(array_diff_key($clean, [self::NOTE => 1]), fn ($t) => mb_strlen($t) >= 40)) < min(2, count($defs) - 1)) {
            throw ValidationException::withMessages(['sections' => 'Write at least two sections (40+ characters each) before publishing.']);
        }
        $empty = array_keys(array_filter(array_diff_key($clean, [self::NOTE => 1]), fn ($t) => $t === ''));
        if ($complete && ! $allowEmpty && $empty && ! empty($job->ai_drafted_at)) {
            throw ValidationException::withMessages(['sections' => 'These sections are still empty: '.implode(', ', array_map(fn ($k) => $defs[$k], $empty))
                .'. Write them (or rewrite them with AI), or tick “Send with empty sections”.']);
        }
        $order = DB::table('orders')->find($job->order_id);
        if ($complete && $order && $order->status === 'refunded') {
            throw ValidationException::withMessages(['sections' => 'This order was refunded; cancel the report instead.']);
        }
        $n = DB::table('report_jobs')->where('id', $job->id)->where('status', 'in_preparation')->update(['sections' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'assigned_to' => $job->assigned_to ?? $staff->id,
            'status' => $complete ? 'completed' : 'in_preparation', 'completed_at' => $complete ? now() : null, 'updated_at' => now(),
            'content_version' => DB::raw('content_version + 1'), 'ai_suggestion' => null]
            + ($complete ? ['approved_by' => $staff->id, 'approved_at' => now()] : []));
        // MySQL counts only changed rows: an identical draft saved twice in one second is not a conflict.
        if (! $n && ($complete || DB::table('report_jobs')->where('id', $job->id)->value('status') !== 'in_preparation')) {
            throw ValidationException::withMessages(['sections' => 'This report was already approved or changed meanwhile. Reload the page.']);
        }
        $this->audit->record($complete ? 'report.completed' : 'report.draft_saved', null, ['job' => $job->ref], $staff);
        if ($complete) {
            app(Reviews::class)->invite((int) $job->order_id);
            $due = $order ? PaymentPlan::balanceDue($order) : 0;
            $title = (string) (DB::table('offerings as o')->join('offering_translations as t', 't.offering_id', '=', 'o.id')->where('o.slug', $job->offering_slug)->where('t.locale', 'en')->value('t.title') ?: 'Your report');
            $for = collect(json_decode((string) $job->subjects, true) ?: [])->pluck('name')->filter()->implode(' & ');
            app(Notifier::class)->send($job->user_id, 'report', 'Your report is ready',
                $title.($for ? ' for '.$for : '').' has been checked and approved by Acharya Ji.'
                .($job->period_days ? ' Period: '.self::periodLabel((int) $job->period_days).'.' : '')
                .($due > 0
                    ? ' See the preview now, and pay the balance of ₹'.number_format($due / 100, 2).' to read the complete report and download the PDF.'
                    : ' Read it now and download the PDF from your account.'),
                $job->ref, route('account.reports.show', $job->ref));
        }
    }

    /** Staff cancel a report that will not be prepared (details never sent, order refunded…). Allowed in every state except completed. */
    public function cancel(object $job, string $reason, User $staff): void
    {
        if (! DB::table('report_jobs')->where('id', $job->id)->whereNotIn('status', ['completed', 'cancelled'])->update(['status' => 'cancelled', 'updated_at' => now()])) {
            throw ValidationException::withMessages(['reason' => 'This report is already completed or cancelled.']);
        }
        $this->audit->record('report.cancelled', null, ['job' => $job->ref, 'reason' => $reason], $staff);
        app(Notifier::class)->send($job->user_id, 'report', 'Report cancelled', 'Your report request was cancelled: '.$reason.' Any refund due is processed to your original payment method or wallet.',
            $job->ref, route('account.reports.show', $job->ref));
    }

    /** Called when an order is fully refunded: an open report for it is cancelled (no customer message; the refund notice covers it). */
    public function cancelForOrder(int $orderId, ?User $by = null): bool
    {
        $job = DB::table('report_jobs')->where('order_id', $orderId)->first();
        if (! $job || ! DB::table('report_jobs')->where('id', $job->id)->whereNotIn('status', ['completed', 'cancelled'])->update(['status' => 'cancelled', 'updated_at' => now()])) {
            return false;
        }
        $this->audit->record('report.cancelled', null, ['job' => $job->ref, 'reason' => 'order refunded'], $by, $by ? null : 'system');

        return true;
    }
}
