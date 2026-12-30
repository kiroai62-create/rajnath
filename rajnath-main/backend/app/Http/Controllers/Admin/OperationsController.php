<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Assistant\AiProviders;
use App\Domain\Booking\Slots;
use App\Domain\Content\HoroscopeTypes;
use App\Domain\Meetings\Meetings;
use App\Domain\Notify\Notifier;
use App\Domain\Payments\PaymentPlan;
use App\Domain\Puja\PujaBookings;
use App\Domain\Reports\ReportDrafter;
use App\Domain\Reports\ReportJobs;
use App\Domain\Support\Tickets;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Admin: availability & bookings, suppliers & puja fulfilment, report writing, support, Rashifal. */
class OperationsController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    private function row(string $table, string $ref): object
    {
        $r = DB::table($table)->where('ref', $ref)->first();
        abort_unless($r, 404);

        return $r;
    }

    // ---------- Availability & bookings ----------
    public function bookings(Request $request): View
    {
        $this->authorize('bookings.view');

        // Hours and leave of Acharya Ji (resource 0); practitioners manage their own in Admin › Practice.
        return view('admin.ops.bookings', [
            'rules' => DB::table('availability_rules')->where('resource_key', 0)->orderBy('weekday')->orderBy('start_local')->get(),
            'leave' => DB::table('availability_exceptions')->where('resource_key', 0)->where('date', '>=', now('Asia/Kolkata')->toDateString())->orderBy('date')->get(),
            'upcoming' => DB::table('bookings as b')->join('users as u', 'u.id', '=', 'b.user_id')->join('offering_variants as v', 'v.id', '=', 'b.variant_id')
                ->whereIn('b.status', ['confirmed'])->orderBy('b.start_utc')->select('b.*', 'u.name as customer', 'v.name as variant')
                ->selectSub(DB::table('call_logs')->whereColumn('booking_id', 'b.id')->selectRaw('count(*)'), 'call_events')->limit(100)->get(),
            'recentCalls' => DB::table('call_logs as c')->join('bookings as b', 'b.id', '=', 'c.booking_id')->join('users as u', 'u.id', '=', 'b.user_id')
                ->where('c.created_at', '>=', now()->subDays(14))->groupBy('b.id', 'b.ref', 'b.start_utc', 'u.name')
                ->orderByDesc(DB::raw('max(c.id)'))->limit(20)
                ->get(['b.ref', 'b.start_utc', 'u.name as customer', DB::raw("sum(c.event = 'dropped') as drops"), DB::raw("sum(c.event in ('camera_error','mic_error','failed')) as problems"), DB::raw('count(*) as events')]),
        ]);
    }

    public function saveRule(Request $request): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $d = $request->validate(['weekday' => ['required', 'integer', 'between:0,6'], 'start_local' => ['required', 'date_format:H:i'], 'end_local' => ['required', 'date_format:H:i', 'after:start_local'], 'slot_minutes' => ['required', Rule::in([15, 30, 45, 60])]]);
        $overlap = DB::table('availability_rules')->where('resource_key', 0)->where('weekday', $d['weekday'])->where('active', true)
            ->where('start_local', '<', $d['end_local'])->where('end_local', '>', $d['start_local'])->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_local' => 'These hours overlap hours already set for that day. Remove those first or choose other times.']);
        }
        DB::table('availability_rules')->insert($d + ['resource_key' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('booking.rule_added', null, $d);

        return back()->with('status', 'Working hours added.');
    }

    public function deleteRule(int $id): RedirectResponse
    {
        $this->authorize('bookings.manage');
        abort_unless(DB::table('availability_rules')->where('id', $id)->where('resource_key', 0)->delete(), 404);
        $this->audit->record('booking.rule_deleted', null, ['id' => $id]);

        return back()->with('status', 'Removed. Existing bookings are not affected.');
    }

    public function addLeave(Request $request): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Kolkata')->toDateString(), Rule::unique('availability_exceptions')->where('resource_key', 0)],
            'reason' => ['nullable', 'string', 'max:120']], ['date.unique' => 'This day is already a leave day.']);
        DB::table('availability_exceptions')->insert($d + ['resource_key' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('booking.leave_added', null, $d);

        return back()->with('status', 'Leave day added. New bookings are blocked on that date; check existing bookings below.');
    }

    public function deleteLeave(int $id): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $l = DB::table('availability_exceptions')->where('id', $id)->where('resource_key', 0)->first();
        abort_unless($l, 404);
        DB::table('availability_exceptions')->where('id', $l->id)->delete();
        $this->audit->record('booking.leave_deleted', null, ['id' => $l->id, 'date' => substr((string) $l->date, 0, 10)]);

        return back()->with('status', 'Leave day removed. Customers can book that day again.');
    }

    public function updateBooking(Request $request, string $ref, Slots $slots): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $d = $request->validate(['status' => ['nullable', Rule::in(['completed', 'no_show'])], 'meeting_link' => ['nullable', 'url:https', 'max:255'], 'provider' => ['nullable', Rule::in(['livekit', 'zoom', 'google_meet'])]]);
        if (! empty($d['provider'])) {
            return $this->switchProvider($this->row('bookings', $ref), $d['provider'], $request->user());
        }
        $slots->setOutcome($this->row('bookings', $ref), $d['status'] ?? 'link', $d['meeting_link'] ?? null, $request->user());

        return back()->with('status', 'Booking updated.');
    }

    /** Moves a confirmed booking to another time, for example today or right now, and tells the customer. */
    public function moveBooking(Request $request, string $ref, Slots $slots): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $d = $request->validate([
            'when' => ['required', Rule::in(['now', 'time'])],
            'start_local' => ['required_if:when,time', 'nullable', 'date_format:Y-m-d\TH:i'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $start = $d['when'] === 'now' ? CarbonImmutable::now(Slots::TZ)->format('Y-m-d\TH:i') : $d['start_local'];
        $b = $slots->moveByStaff($this->row('bookings', $ref), $start, $d['note'] ?? null, $request->user());

        return back()->with('status', 'Booking moved to '.Slots::when($b).'. The customer has been told by notification and email.');
    }

    /** Everything the website and the app reported about the in-app call of one booking. */
    public function callLog(string $ref): View
    {
        $this->authorize('bookings.view');
        $b = $this->row('bookings', $ref);

        return view('admin.ops.call-log', [
            'b' => $b,
            'customer' => DB::table('users')->find($b->user_id),
            'rows' => DB::table('call_logs as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')->where('c.booking_id', $b->id)
                ->orderBy('c.id')->limit(500)->get(['c.*', 'u.name']),
        ]);
    }

    // ---------- Suppliers ----------
    public function suppliers(): View
    {
        $this->authorize('suppliers.manage');

        return view('admin.ops.suppliers', ['suppliers' => DB::table('suppliers')->orderBy('name')->get(),
            'offerings' => DB::table('offerings')->join('service_families as f', 'f.id', '=', 'offerings.family_id')->join('offering_translations as t', fn ($j) => $j->on('t.offering_id', '=', 'offerings.id')->where('t.locale', 'en'))
                ->whereIn('f.code', ['puja', 'chadhava'])->orderBy('t.title')->get(['offerings.id', 't.title']),
            'links' => DB::table('offering_supplier')->get()->groupBy('supplier_id')->map->pluck('offering_id')]);
    }

    public function saveSupplier(Request $request): RedirectResponse
    {
        $this->authorize('suppliers.manage');
        $d = $request->validate(['id' => ['nullable', 'integer', 'exists:suppliers,id'], 'kind' => ['required', Rule::in(['priest', 'temple', 'vendor'])], 'name' => ['required', 'string', 'max:160'],
            'contact_name' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:20'], 'city' => ['nullable', 'string', 'max:100'],
            'authorized_until' => ['nullable', 'date_format:Y-m-d'], 'active' => ['nullable', 'boolean'], 'authorization' => ['nullable', 'file', 'max:10240'],
            'offerings' => ['nullable', 'array'], 'offerings.*' => ['integer', 'exists:offerings,id']]);
        $row = ['kind' => $d['kind'], 'name' => $d['name'], 'contact_name' => $d['contact_name'] ?? null, 'phone' => $d['phone'] ?? null, 'city' => $d['city'] ?? null,
            'authorized_until' => $d['authorized_until'] ?? null, 'active' => (bool) ($d['active'] ?? false), 'updated_at' => now()];
        $oldDoc = ! empty($d['id']) && $request->hasFile('authorization') ? DB::table('suppliers')->where('id', $d['id'])->value('authorization_doc') : null;
        if ($request->hasFile('authorization')) {
            // Uploading the signed authorisation records who verified it and when.
            $row['authorization_doc'] = PujaBookings::storeAuthorization($request->file('authorization'));
            $row['verified_by'] = $request->user()->id;
            $row['verified_at'] = now();
        }
        $id = $d['id'] ?? null;
        DB::transaction(function () use (&$id, $row, $d) {
            if ($id) {
                DB::table('suppliers')->where('id', $id)->update($row);
            } else {
                $id = DB::table('suppliers')->insertGetId($row + ['ref' => (string) Str::ulid(), 'created_at' => now()]);
            }
            DB::table('offering_supplier')->where('supplier_id', $id)->delete();
            foreach ($d['offerings'] ?? [] as $oid) {
                DB::table('offering_supplier')->insert(['offering_id' => $oid, 'supplier_id' => $id]);
            }
        });
        if ($oldDoc && $oldDoc !== ($row['authorization_doc'] ?? null)) {
            Storage::disk(PujaBookings::DISK)->delete($oldDoc);
        }
        $this->audit->record('supplier.saved', null, ['supplier' => $id, 'offerings' => count($d['offerings'] ?? []), 'authorization_uploaded' => $request->hasFile('authorization')]);

        return back()->with('status', 'Priest / temple saved.');
    }

    /** The signed authorisation a priest or temple uploaded, shown inline from the private disk (audited, never cached). */
    public function supplierAuthorization(string $ref): StreamedResponse
    {
        $this->authorize('suppliers.manage');
        $s = $this->row('suppliers', $ref);
        abort_unless($s->authorization_doc && Storage::disk(PujaBookings::DISK)->exists($s->authorization_doc), 404);
        $this->audit->record('supplier.authorization_viewed', null, ['supplier' => $s->ref]);

        return Storage::disk(PujaBookings::DISK)->response($s->authorization_doc, 'authorisation-'.substr($s->ref, -8).'.'.pathinfo($s->authorization_doc, PATHINFO_EXTENSION),
            ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    // ---------- Puja fulfilment ----------
    public function pujas(Request $request): View
    {
        $this->authorize('puja.fulfil');
        $status = (string) $request->query('status', 'requested');

        return view('admin.ops.pujas', ['status' => $status, 'rows' => DB::table('puja_bookings as p')->join('users as u', 'u.id', '=', 'p.user_id')->join('offering_translations as t', fn ($j) => $j->on('t.offering_id', '=', 'p.offering_id')->where('t.locale', 'en'))
            ->when($status !== 'all', fn ($q) => $q->where('p.status', $status))->select('p.*', 'u.name as customer', 't.title')->orderBy('p.preferred_date')->paginate(30)->withQueryString()]);
    }

    public function puja(string $ref): View
    {
        $this->authorize('puja.fulfil');
        $b = $this->row('puja_bookings', $ref);
        $this->audit->record('puja.viewed', null, ['booking' => $ref]);

        return view('admin.ops.puja', ['b' => $b, 'sankalp' => PujaBookings::sankalp($b), 'evidence' => $b->evidence ? json_decode($b->evidence, true) : null,
            'order' => $b->order_id ? DB::table('orders')->where('id', $b->order_id)->first(['ref', 'status']) : null,
            'title' => DB::table('offering_translations')->where('offering_id', $b->offering_id)->where('locale', 'en')->value('title'), 'customer' => DB::table('users')->find($b->user_id),
            'suppliers' => DB::table('suppliers')->join('offering_supplier', 'offering_supplier.supplier_id', '=', 'suppliers.id')->where('offering_supplier.offering_id', $b->offering_id)->get(['suppliers.*'])->filter(fn ($s) => PujaBookings::supplierOk($s))]);
    }

    public function pujaAction(Request $request, string $ref, PujaBookings $puja): RedirectResponse
    {
        $this->authorize('puja.fulfil');
        $b = $this->row('puja_bookings', $ref);
        $a = $request->validate(['action' => ['required', Rule::in(['schedule', 'performed', 'complete', 'cancel'])]])['action'];
        match ($a) {
            'schedule' => (function () use ($request, $b, $puja) {
                $d = $request->validate(['supplier' => ['required', 'integer'], 'scheduled_at' => ['required', 'date_format:Y-m-d\TH:i'], 'live_link' => ['nullable', 'url:https', 'max:255'], 'note' => ['nullable', 'string', 'max:500']]);
                $puja->schedule($b, (int) $d['supplier'], $d['scheduled_at'], $d['live_link'] ?? null, $d['note'] ?? null, $request->user());
            })(),
            'performed' => (function () use ($request, $b, $puja) {
                $d = $request->validate(['photos' => ['required', 'array', 'min:1', 'max:10'], 'photos.*' => ['file', 'max:8192'], 'video_url' => ['nullable', 'url:https', 'max:255'], 'note' => ['nullable', 'string', 'max:500']]);
                $puja->markPerformed($b, $request->file('photos'), $d['video_url'] ?? null, $d['note'] ?? null, $request->user());
            })(),
            'complete' => $puja->complete($b, $request->user()),
            'cancel' => $puja->cancel($b, $request->validate(['reason' => ['required', 'string', 'max:300']])['reason'], $request->user()),
        };

        return back()->with('status', 'Puja updated.'.($a === 'cancel' ? ' Issue the refund from Finance › order.' : ''));
    }

    // ---------- Reports ----------
    public function reports(Request $request): View
    {
        $this->authorize('reports.fulfil');
        $status = (string) $request->query('status', 'in_preparation');

        return view('admin.ops.reports', ['status' => $status, 'rows' => DB::table('report_jobs as j')->join('users as u', 'u.id', '=', 'j.user_id')
            ->when($status !== 'all', fn ($q) => $q->where('j.status', $status))->select('j.*', 'u.name as customer')->orderBy('j.updated_at')->paginate(30)->withQueryString()]);
    }

    public function report(string $ref): View
    {
        $this->authorize('reports.fulfil');
        $j = $this->row('report_jobs', $ref);
        // The page reloads itself while the AI writes: one audit entry per person and report every 10 minutes.
        if (Cache::add('report.viewed.'.auth()->id().'.'.$j->id, 1, 600)) {
            $this->audit->record('report.viewed', null, ['job' => $j->ref]);
        }

        $order = DB::table('orders')->find($j->order_id);
        $reportAi = app(AiProviders::class)->withPurpose('report');
        $default = $reportAi->preferred();

        return view('admin.ops.report', ['j' => $j, 'defs' => ReportJobs::sections($j->offering_slug), 'sections' => $j->sections ? json_decode($j->sections, true) : [],
            'chart' => $j->chart ? json_decode($j->chart, true) : null, 'subjects' => $j->subjects ? json_decode($j->subjects, true) : [],
            'order' => $order, 'due' => $order ? PaymentPlan::balanceDue($order) : 0, 'aiReady' => app(ReportDrafter::class)->available(),
            'aiChoices' => $reportAi->choices(), 'aiDefault' => $default ? $reportAi->label($default).' · '.$reportAi->model($default) : null,
            'aiPick' => session('ai_pick.report', ['provider' => '', 'model' => '']), 'aiBusy' => Cache::get(ReportDrafter::busyKey((int) $j->id))]);
    }

    /**
     * The AI and model staff chose on the report page (validated); remembered for the next press in this session.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function aiPick(Request $request, AiProviders $ai): array
    {
        $d = $request->validate(['provider' => ['nullable', 'string', Rule::in(array_keys($ai->providers()))], 'model' => ['nullable', 'string', 'max:100', 'regex:'.AiProviders::MODEL_PATTERN]],
            ['model.regex' => 'The model name may contain letters, digits and @ / . _ : - only.']);
        $provider = ($d['provider'] ?? '') ?: null;
        $model = $provider ? (trim((string) ($d['model'] ?? '')) ?: null) : null;
        session(['ai_pick.report' => ['provider' => (string) $provider, 'model' => (string) $model]]);

        return [$provider, $model];
    }

    /** Rewrites one section with AI; Acharya Ji's edits in the other sections stay. */
    public function redraftReportSection(Request $request, string $ref, ReportDrafter $drafter, AiProviders $ai): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $j = $this->row('report_jobs', $ref);
        $key = (string) $request->validate(['section' => ['required', 'string', 'max:40']])['section'];
        [$provider, $model] = $this->aiPick($request, $ai);
        if (! $drafter->available()) {
            return back()->withErrors(['sections' => 'AI is not switched on (Admin › AI).']);
        }
        try {
            $drafter->redraftSection($j, $key, $provider, $model);
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['sections' => 'AI could not rewrite this section: '.mb_substr($e->getMessage(), 0, 300)]);
        }

        return back()->with('status', '“'.(ReportJobs::sections($j->offering_slug)[$key] ?? $key).'” rewritten with AI. '.$drafter->lastAttempts().' Please read it before approving.');
    }

    /**
     * Writes (or rewrites) the whole AI draft in the background with the AI staff chose (a full report takes a few
     * minutes; the page refreshes by itself). The chosen AI is tried first, the others take over if it fails.
     */
    public function redraftReport(Request $request, string $ref, ReportDrafter $drafter, AiProviders $ai): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $j = $this->row('report_jobs', $ref);
        [$provider, $model] = $this->aiPick($request, $ai);
        if ($j->status !== 'in_preparation') {
            return back()->withErrors(['sections' => 'Only reports in preparation can be drafted.']);
        }
        if (! $drafter->available()) {
            return back()->withErrors(['sections' => 'AI is not switched on (Admin › AI).']);
        }
        $label = $provider ? $ai->label($provider).($model ? ' ('.$model.')' : '') : 'the default AI for reports';
        if (! ReportDrafter::queue((int) $j->id, $provider, $model, $label)) {
            return back()->withErrors(['sections' => 'The AI is already writing this report. Wait for it to finish (this page refreshes by itself).']);
        }
        if (Cache::has(ReportDrafter::busyKey((int) $j->id))) {
            return back()->with('status', "The AI is writing the report with $label. This page refreshes by itself; if that AI fails or reaches a limit, the next one takes over.");
        }
        $fresh = DB::table('report_jobs')->find($j->id);
        $written = $fresh->ai_drafted_at && $fresh->ai_drafted_at !== $j->ai_drafted_at;
        if ($fresh->ai_error && ! $written) {
            return back()->withErrors(['sections' => 'AI draft failed: '.mb_substr($fresh->ai_error, 0, 250)]);
        }

        return back()->with('status', 'AI draft written ('.$fresh->ai_provider.'). '.($fresh->ai_error ? $fresh->ai_error.' ' : '').'Please read every section, correct anything needed, then approve.');
    }

    public function saveReport(Request $request, string $ref, ReportJobs $jobs): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $d = $request->validate(['sections' => ['array'], 'sections.*' => ['nullable', 'string', 'max:30000'], 'action' => ['required', 'in:draft,complete'], 'allow_empty' => ['nullable', 'boolean']]);
        $jobs->save($this->row('report_jobs', $ref), $d['sections'] ?? [], $d['action'] === 'complete', $request->user(), (bool) ($d['allow_empty'] ?? false));

        return back()->with('status', $d['action'] === 'complete' ? 'Report approved and sent to the customer (email, app and WhatsApp).' : 'Draft saved.');
    }

    /** Cancels a report that will not be prepared (any state except completed); the reason is shown to the customer. */
    public function cancelReport(Request $request, string $ref, ReportJobs $jobs): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $reason = $request->validate(['reason' => ['required', 'string', 'max:300']])['reason'];
        $jobs->cancel($this->row('report_jobs', $ref), $reason, $request->user());

        return back()->with('status', 'Report cancelled and the customer told. Issue any refund from Finance › order.');
    }

    // ---------- Support ----------
    public function tickets(Request $request): View
    {
        $this->authorize('support.view');
        $status = (string) $request->query('status', 'open');

        return view('admin.ops.tickets', ['status' => $status, 'rows' => DB::table('tickets as t')->join('users as u', 'u.id', '=', 't.user_id')
            ->when($status !== 'all', fn ($q) => $q->where('t.status', $status))->select('t.*', 'u.name as customer')->orderByRaw("priority = 'high' desc")->orderBy('t.updated_at')->paginate(30)->withQueryString()]);
    }

    public function ticket(string $ref): View
    {
        $this->authorize('support.view');
        $t = $this->row('tickets', $ref);
        $this->audit->record('ticket.viewed', null, ['ticket' => $t->ref]);

        return view('admin.ops.ticket', ['t' => $t, 'customer' => DB::table('users')->find($t->user_id), 'order' => $t->order_id ? DB::table('orders')->find($t->order_id) : null,
            'messages' => DB::table('ticket_messages as m')->join('users as u', 'u.id', '=', 'm.author_id')->where('m.ticket_id', $t->id)->orderBy('m.id')->get(['m.*', 'u.name', 'u.kind'])]);
    }

    public function ticketReply(Request $request, string $ref, Tickets $tickets): RedirectResponse
    {
        $this->authorize('support.handle');
        $d = $request->validate(['body' => ['required', 'string', 'max:5000'], 'internal' => ['nullable', 'boolean'], 'status' => ['nullable', Rule::in(array_keys(Tickets::STATUSES))]]);
        $tickets->reply($this->row('tickets', $ref), $request->user(), $d['body'], (bool) ($d['internal'] ?? false), $d['status'] ?? null);

        return back()->with('status', 'Saved.');
    }

    // ---------- Rashifal (author → reviewer/publisher, different people) ----------
    public function horoscopes(Request $request): View
    {
        $this->authorize('content.author');

        return view('admin.ops.horoscopes', ['rows' => DB::table('horoscopes')->orderByDesc('starts_on')->orderBy('sign')->paginate(50)]);
    }

    public function saveHoroscope(Request $request): RedirectResponse
    {
        $this->authorize('content.author');
        if (is_string($request->input('subject')) && str_contains($request->input('subject'), ':')) {
            [$kind, $sign] = explode(':', $request->input('subject'), 2);       // "nakshatra:4" from the admin form
            $request->merge(['kind' => $kind, 'sign' => $sign]);
        }
        $kind = in_array($request->input('kind'), array_keys(HoroscopeTypes::KINDS), true) ? $request->input('kind') : 'rashi';
        if (! in_array($kind, ['rashi', 'gochar'], true)) {
            $request->merge(['topic' => 'general']);                            // topics are for Rashifal and gochar only
        }
        $d = $request->validate(['kind' => ['nullable', Rule::in(array_keys(HoroscopeTypes::KINDS))],
            'topic' => [$kind === 'gochar' ? 'required' : 'nullable', Rule::in(HoroscopeTypes::topics($kind))],
            'period' => ['required', Rule::in(array_keys(HoroscopeTypes::PERIODS))], 'sign' => ['required', 'integer', 'between:0,'.(count(HoroscopeTypes::subjects($kind)) - 1)],
            'starts_on' => ['required', 'date_format:Y-m-d'], 'locale' => ['required', Rule::in(['hi', 'en'])], 'body' => ['required', 'string', 'min:40', 'max:5000']]);
        $d['kind'] = $kind;
        $d['topic'] = $d['topic'] ?? 'general';
        $d['sign'] = (int) $d['sign'];
        $start = CarbonImmutable::parse($d['starts_on']);
        $end = HoroscopeTypes::endOf($d['period'], $start);
        $key = ['kind' => $d['kind'], 'topic' => $d['topic'], 'period' => $d['period'], 'sign' => $d['sign'], 'starts_on' => $d['starts_on'], 'locale' => $d['locale']];
        $existing = DB::table('horoscopes')->where($key)->first();
        if ($existing && $existing->status === 'published' && ! $request->user()->can('content.publish')) {
            throw ValidationException::withMessages(['body' => 'This entry is published; ask a publisher to change it.']);
        }
        $row = ['ends_on' => $end->toDateString(), 'body' => $d['body'], 'status' => 'draft', 'source' => 'staff', 'author_id' => $request->user()->id, 'reviewer_id' => null, 'published_at' => null, 'updated_at' => now()];
        if ($existing) {
            DB::table('horoscopes')->where('id', $existing->id)->update($row + ['version' => $existing->version + 1]);
        } else {
            DB::table('horoscopes')->insert($row + $key + ['created_at' => now()]);
        }
        $this->audit->record('content.horoscope_saved', null, ['kind' => $d['kind'], 'topic' => $d['topic'], 'period' => $d['period'], 'sign' => $d['sign'], 'starts_on' => $d['starts_on']]);

        return back()->with('status', 'Saved as draft. A reviewer must approve it before it is published.');
    }

    public function decideHoroscope(Request $request, int $id): RedirectResponse
    {
        $this->authorize('content.publish');
        $h = DB::table('horoscopes')->find($id);
        abort_unless($h, 404);
        $d = $request->validate(['decision' => ['required', Rule::in(['publish', 'reject'])], 'version' => ['required', 'integer']]);
        $a = $d['decision'];
        if ($h->author_id === $request->user()->id) {
            throw ValidationException::withMessages(['decision' => 'A different person must review and publish what you wrote.']);
        }
        // Only the draft version the reviewer read can be decided; a newer save or an earlier decision wins.
        $n = $h->status !== 'draft' ? 0 : DB::table('horoscopes')->where('id', $id)->where('status', 'draft')->where('version', (int) $d['version'])
            ->update(['status' => $a === 'publish' ? 'published' : 'rejected', 'reviewer_id' => $request->user()->id, 'published_at' => $a === 'publish' ? now() : null, 'updated_at' => now()]);
        if (! $n) {
            throw ValidationException::withMessages(['decision' => 'This entry was changed or decided meanwhile. Reload the page and read it again.']);
        }
        $this->audit->record('content.horoscope_'.$a, null, ['id' => $id]);

        return back()->with('status', $a === 'publish' ? 'Published.' : 'Rejected.');
    }

    /** Creates the call with a chosen provider (in-app, Zoom, Google Meet) and tells the customer. */
    public static function switchProvider(object $b, string $provider, User $by): RedirectResponse
    {
        $m = app(Meetings::class);
        if ($b->status !== 'confirmed') {
            return back()->withErrors(['provider' => 'Only confirmed bookings can get a call link.']);
        }
        if (! $m->configured($provider)) {
            return back()->withErrors(['provider' => Meetings::PROVIDERS[$provider].' is not set up yet (Admin › Calling).']);
        }
        if (! $m->create($b, $provider)) {
            return back()->withErrors(['provider' => DB::table('bookings')->where('id', $b->id)->value('meeting_error') ?: 'Could not create the meeting.']);
        }
        $b = DB::table('bookings')->find($b->id);
        app(AuditLogger::class)->record('booking.meeting_created', null, ['booking' => $b->ref, 'provider' => $provider], $by);
        app(Notifier::class)->send((int) $b->user_id, 'booking', 'Your consultation link', 'Join your consultation on '.Slots::when($b).' here: '.$b->meeting_link, $b->ref, route('account.bookings'));

        return back()->with('status', Meetings::PROVIDERS[$provider].' link created and sent to the customer.');
    }
}
