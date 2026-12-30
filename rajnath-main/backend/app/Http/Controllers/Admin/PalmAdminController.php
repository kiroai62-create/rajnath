<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Assistant\AiProviders;
use App\Domain\Palmistry\PalmDrafter;
use App\Domain\Palmistry\PalmReadings;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PalmAdminController extends Controller
{
    public function __construct(private PalmReadings $palm, private AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->authorize('reports.fulfil');
        $status = (string) $request->query('status', 'open');

        return view('admin.palm.index', ['status' => $status, 'rows' => DB::table('palm_readings as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->when($status === 'open', fn ($q) => $q->whereIn('p.status', ['submitted', 'in_review']))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('p.status', $status))
            ->select('p.*', 'u.name as customer')->orderBy('p.submitted_at')->paginate(30)->withQueryString()]);
    }

    public function show(string $ref): View
    {
        $this->authorize('reports.fulfil');
        $r = DB::table('palm_readings')->where('ref', $ref)->first();
        abort_unless($r, 404);
        if (Cache::add('palm.viewed.'.auth()->id().'.'.$r->id, 1, 600)) {
            $this->audit->record('palm.viewed', null, ['reading' => $r->ref]);
        }

        $palmAi = app(AiProviders::class)->withPurpose('palm');
        $default = $palmAi->preferred();

        return view('admin.palm.show', ['r' => $r, 'report' => $r->report ? json_decode($r->report, true) : [], 'customer' => DB::table('users')->find($r->user_id),
            'orderRefunded' => $r->order_id && DB::table('orders')->where('id', $r->order_id)->value('status') === 'refunded',
            'aiReady' => app(PalmDrafter::class)->available(), 'aiChoices' => $palmAi->choices(images: true),
            'aiDefault' => $default ? $palmAi->label($default).' · '.$palmAi->visionModel($default) : null,
            'aiPick' => session('ai_pick.palm', ['provider' => '', 'model' => '']), 'aiBusy' => Cache::get(PalmDrafter::busyKey((int) $r->id))]);
    }

    /**
     * Writes (or rewrites) the reading with the chosen AI and model, in the background (photos take a while to read).
     * The chosen AI is tried first; if it fails, the next AI that reads photos writes it. Staff review before publishing.
     */
    public function aiDraft(Request $request, string $ref, PalmDrafter $drafter, AiProviders $ai): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $d = $request->validate(['provider' => ['nullable', 'string', Rule::in(array_keys($ai->providers()))], 'model' => ['nullable', 'string', 'max:100', 'regex:'.AiProviders::MODEL_PATTERN]],
            ['model.regex' => 'The model name may contain letters, digits and @ / . _ : - only.']);
        if (! $drafter->available()) {
            return back()->withErrors(['overview' => 'AI is not switched on (Admin › AI).']);
        }
        $r = $this->find($ref);
        if (! in_array($r->status, ['submitted', 'in_review'], true) || ! $r->left_photo) {
            return back()->withErrors(['overview' => 'This reading cannot be drafted now.']);
        }
        $provider = ($d['provider'] ?? '') ?: null;
        $model = $provider ? (trim((string) ($d['model'] ?? '')) ?: null) : null;
        session(['ai_pick.palm' => ['provider' => (string) $provider, 'model' => (string) $model]]);
        $label = $provider ? $ai->label($provider).($model ? ' ('.$model.')' : '') : 'the default AI for palmistry';
        if (! PalmDrafter::queue((int) $r->id, $provider, $model, true, $label)) {
            return back()->withErrors(['overview' => 'The AI is already writing this reading. Wait for it to finish (this page refreshes by itself).']);
        }
        $fresh = DB::table('palm_readings')->find($r->id);
        $written = $fresh->ai_drafted_at && $fresh->ai_drafted_at !== $r->ai_drafted_at;
        if (! Cache::has(PalmDrafter::busyKey((int) $r->id)) && $fresh->ai_error && ! $written) {
            return back()->withErrors(['overview' => 'AI draft failed: '.mb_substr($fresh->ai_error, 0, 240)]);
        }

        return back()->with('status', Cache::has(PalmDrafter::busyKey((int) $r->id))
            ? "The AI is reading the photos with $label. This page refreshes by itself; if that AI fails, the next one that reads photos takes over."
            : 'AI draft written ('.$fresh->ai_provider.'). '.($fresh->ai_error ? $fresh->ai_error.' ' : '').'Please read it, correct anything, then publish.');
    }

    public function claim(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $this->palm->claim($this->find($ref), $request->user());

        return back()->with('status', 'Assigned to you.');
    }

    public function report(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $rules = [];
        foreach (PalmReadings::SECTIONS as $k => $_) {
            $rules["sections.$k"] = ['nullable', 'string', 'max:20000'];
        }
        $d = $request->validate($rules + ['action' => ['required', 'in:draft,complete']]);
        $this->palm->saveReport($this->find($ref), $d['sections'] ?? [], $d['action'] === 'complete', $request->user());

        return back()->with('status', $d['action'] === 'complete' ? 'Approved and sent to the customer (app, email and WhatsApp).' : 'Draft saved.');
    }

    public function needPhotos(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $note = $request->validate(['note' => ['required', 'string', 'max:500']])['note'];
        $this->palm->requestNewPhotos($this->find($ref), $note, $request->user());

        return back()->with('status', 'Customer asked for new photos.');
    }

    /** Cancels a reading that will not be prepared (any state except completed); the photos are deleted and the customer is told. */
    public function cancel(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('reports.fulfil');
        $reason = $request->validate(['reason' => ['required', 'string', 'max:300']])['reason'];
        $this->palm->cancel($this->find($ref), $reason, $request->user());

        return back()->with('status', 'Reading cancelled and the customer told. Issue any refund from Finance › order.');
    }

    private function find(string $ref): object
    {
        $r = DB::table('palm_readings')->where('ref', $ref)->first();
        abort_unless($r, 404);

        return $r;
    }
}
