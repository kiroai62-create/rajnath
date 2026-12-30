<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Assistant\AiProviders;
use App\Domain\WhatsApp\LeadFollowUps;
use App\Domain\WhatsApp\LeadIntake;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Http\Controllers\Controller;
use App\Models\Enquiry;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EnquiryController extends Controller
{
    /** Filters above the list besides the stages: leads to call and leads with a reminder planned. */
    public const VIEWS = ['to_call' => 'Call these leads', 'due' => 'Reminder planned'];

    public function index(Request $request): View
    {
        $this->authorize('bookings.view');
        $status = (string) $request->query('status', 'new');
        $source = (string) $request->query('source', '');
        $q = trim((string) $request->query('q', ''));
        $list = Enquiry::with('offering.translations')
            ->when($status === 'to_call', fn ($w) => $w->where('needs_call', true)->whereIn('status', Enquiry::OPEN))
            ->when($status === 'due', fn ($w) => $w->whereNotNull('next_follow_up_at')->whereIn('status', Enquiry::OPEN)->where('automation_paused', false))
            ->when(isset(Enquiry::STATUSES[$status]), fn ($w) => $w->where('status', $status))
            ->when(isset(LeadIntake::SOURCES[$source]), fn ($w) => $w->where('source', $source))
            ->when($q !== '', function ($w) use ($q) {
                $digits = preg_replace('/\D/', '', $q);
                $w->where(fn ($x) => $x->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')->when(strlen($digits) >= 5, fn ($y) => $y->orWhere('phone_e164', 'like', '%'.$digits.'%'))
                    ->orWhere('source_ref', $q)->orWhere('ref', $q));
            })
            ->when($status === 'due', fn ($w) => $w->orderBy('next_follow_up_at'), fn ($w) => $w->latest())
            ->paginate(30)->withQueryString();

        return view('admin.enquiries.index', ['list' => $list, 'status' => $status, 'source' => $source, 'q' => $q, 'sources' => LeadIntake::SOURCES,
            'bySource' => Enquiry::where('created_at', '>=', now()->subDays(30))->selectRaw('source, count(*) c')->groupBy('source')->pluck('c', 'source'),
            'counts' => Enquiry::selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'stats' => LeadFollowUps::stats(30), 'justdial' => LeadFollowUps::stats(30, 'justdial')]);
    }

    /** A lead from Justdial, a phone call or a walk-in, typed in by the team; the AI greets them on WhatsApp. */
    public function addLead(Request $request, LeadIntake $leads): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $d = $request->validate(['source' => ['required', Rule::in(['justdial', 'phone', 'walk_in', 'whatsapp', 'other'])], 'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:24'], 'category' => ['nullable', 'string', 'max:160'], 'message' => ['nullable', 'string', 'max:1000'], 'lead_id' => ['nullable', 'string', 'max:80']]);
        $e = $leads->add($d['source'], $d, $request->user()->id);
        if (! $e) {
            return back()->withErrors(['phone' => 'Enter a valid mobile number.'])->withInput();
        }

        return redirect()->route('admin.enquiries.show', $e)->with('status', $e->wasRecentlyCreated
            ? 'Lead added.'.($leads->autoWhatsApp() ? ' The AI is writing to them on WhatsApp now; reminders follow automatically until they reply (nothing is sent if WhatsApp is off or they sent STOP).' : ' The WhatsApp greeting is switched off.')
            : 'This person already has an open lead from the last 7 days (or the same lead id): the new request was added to it.');
    }

    /** Leads from a Justdial export (Excel .xlsx / CSV) or rows pasted from a sheet. */
    public function import(Request $request, LeadIntake $leads): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $d = $request->validate([
            'source' => ['required', Rule::in(['justdial', 'phone', 'walk_in', 'other'])],
            'file' => ['nullable', 'file', 'max:5120', 'mimes:csv,txt,xlsx'], 'rows' => ['nullable', 'string', 'max:200000'], 'greet' => ['nullable', 'boolean'],
        ], ['file.mimes' => 'Upload the Justdial export as Excel (.xlsx) or CSV. An old .xls file: open it and “Save as” .xlsx or CSV first.']);
        $file = $request->file('file');
        if (! $file && trim((string) ($d['rows'] ?? '')) === '') {
            return back()->withErrors(['file' => 'Choose a file or paste the rows.']);
        }
        $r = $leads->import($d['source'], $file ? (string) file_get_contents($file->getRealPath()) : (string) $d['rows'], $file ? $file->getClientOriginalName() : 'pasted.csv',
            $request->user()->id, (bool) ($d['greet'] ?? false));
        if ($r['rows'] === 0) {
            return back()->withErrors(['file' => 'No rows found. The first row should be the headings (Name, Mobile, Category…).']);
        }

        return redirect()->route('admin.enquiries.index', ['status' => 'all', 'source' => $d['source']])
            ->with('status', "Import done: {$r['added']} new leads, {$r['repeated']} already known, {$r['invalid']} without a valid mobile number.");
    }

    public function show(Enquiry $enquiry, AuditLogger $audit, LeadFollowUps $followUps): View
    {
        $this->authorize('bookings.view');
        $audit->record('enquiry.viewed', $enquiry); // personal data access is audited
        $contact = DB::table('whatsapp_contacts')->where('phone_e164', $enquiry->phone_e164)->first();

        return view('admin.enquiries.show', ['e' => $enquiry->load('offering.translations'), 'contact' => $contact,
            'messages' => $contact ? DB::table('whatsapp_messages')->where('contact_id', $contact->id)->orderByDesc('id')->limit(30)->get()->reverse()->values() : collect(),
            'steps' => $followUps->steps(), 'automates' => $followUps->enabled() && $followUps->appliesTo($enquiry),
            'assignee' => $enquiry->assigned_to ? DB::table('users')->where('id', $enquiry->assigned_to)->value('name') : null,
            'order' => $enquiry->order_id ? DB::table('orders')->find($enquiry->order_id) : null]);
    }

    public function update(Request $request, Enquiry $enquiry, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(Enquiry::STATUSES))], 'staff_note' => ['nullable', 'string', 'max:2000'],
            'next_follow_up_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'after:now']]);
        $before = $enquiry->status;
        $changes = ['status' => $data['status'], 'staff_note' => $data['staff_note'] ?? null, 'handled_by' => $request->user()->id];
        if (! in_array($data['status'], Enquiry::OPEN, true)) {
            $changes += ['next_follow_up_at' => null, 'needs_call' => false];   // booked, lost, closed or spam: no more reminders
        } elseif (! empty($data['next_follow_up_at'])) {
            $changes += ['next_follow_up_at' => CarbonImmutable::parse($data['next_follow_up_at'], 'Asia/Kolkata')->utc(), 'automation_paused' => false];
        }
        $enquiry->forceFill($changes)->save();
        $audit->record('enquiry.updated', $enquiry, ['from' => $before, 'to' => $data['status']]);

        return redirect()->route('admin.enquiries.show', $enquiry)->with('status', 'Lead updated.');
    }

    /** Lead automation buttons: pause / resume reminders, send the next reminder now, called, take the lead. */
    public function automation(Request $request, Enquiry $enquiry, LeadFollowUps $followUps, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('bookings.manage');
        $action = (string) $request->validate(['action' => ['required', Rule::in(['pause', 'resume', 'send_now', 'called', 'assign_me'])]])['action'];
        $open = in_array($enquiry->status, Enquiry::OPEN, true);
        $msg = match ($action) {
            'pause' => tap('Automatic reminders paused for this lead.', fn () => $enquiry->forceFill(['automation_paused' => true])->save()),
            'resume' => $open && isset($followUps->steps()[(int) $enquiry->follow_up_step])
                ? tap('Reminders resumed.', fn () => $enquiry->forceFill(['automation_paused' => false, 'replied_at' => null,
                    'next_follow_up_at' => $followUps->allowedTime(CarbonImmutable::now()->addMinutes(5))])->save())
                : 'Nothing to resume: every reminder was already sent (or the lead is closed).',
            'send_now' => $open && isset($followUps->steps()[(int) $enquiry->follow_up_step])
                ? tap('The next reminder goes out within 10 minutes (only between the allowed hours).', fn () => $enquiry->forceFill(['automation_paused' => false, 'replied_at' => null, 'next_follow_up_at' => now()])->save())
                : 'Every reminder was already sent. Call them, or send a message from the WhatsApp chat.',
            'called' => tap('Marked as called.', fn () => $enquiry->forceFill(['needs_call' => false, 'last_contacted_at' => now(), 'status' => $enquiry->status === 'new' ? 'contacted' : $enquiry->status, 'handled_by' => $request->user()->id])->save()),
            'assign_me' => tap('The lead is yours now.', fn () => $enquiry->forceFill(['assigned_to' => $request->user()->id])->save()),
        };
        $audit->record('lead.automation', $enquiry, ['action' => $action]);

        return back()->with('status', $msg);
    }

    /** Admin › Enquiries & leads › Lead automation: Justdial address, greeting and reminder messages, allowed hours. */
    public function settings(LeadIntake $leads, LeadFollowUps $followUps, SettingsRepository $settings): View
    {
        $this->authorize('bookings.view');

        return view('admin.enquiries.settings', ['justdialUrl' => route('webhooks.justdial', $leads->justdialToken()), 'auto' => $leads->autoWhatsApp(), 'aiGreeting' => (bool) $settings->get('leads.ai_greeting', true),
            'aiOn' => app(AiProviders::class)->withPurpose('whatsapp')->available(),
            'enabled' => $followUps->enabled(), 'steps' => array_pad($followUps->steps(), 3, ['hours' => '', 'text' => '']), 'hours' => $followUps->hours(),
            'canEdit' => auth()->user()->can('providers.manage'), 'whatsappOn' => app(WhatsAppGateway::class)->available(),
            'lastJustdial' => Enquiry::where('source', 'justdial')->latest('id')->value('created_at')]);
    }

    public function saveSettings(Request $request, LeadIntake $leads, SettingsRepository $settings, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('providers.manage');
        $d = $request->validate(['auto' => ['nullable', 'boolean'], 'ai_greeting' => ['nullable', 'boolean'], 'enabled' => ['nullable', 'boolean'], 'renew' => ['nullable', 'boolean'],
            'from_hour' => ['required', 'integer', 'between:0,23'], 'to_hour' => ['required', 'integer', 'between:1,24', 'gt:from_hour'],
            'steps' => ['array', 'max:3'], 'steps.*.hours' => ['nullable', 'integer', 'between:1,720'], 'steps.*.text' => ['nullable', 'string', 'max:900']],
            ['to_hour.gt' => 'The last hour must be after the first hour.']);
        $steps = array_values(array_filter(array_map(fn ($s) => ['hours' => (int) ($s['hours'] ?? 0) ?: 24, 'text' => trim(strip_tags((string) ($s['text'] ?? '')))], $d['steps'] ?? []), fn ($s) => $s['text'] !== ''));
        $settings->set('leads.auto_whatsapp', (bool) ($d['auto'] ?? false), group: 'leads');
        $settings->set('leads.ai_greeting', (bool) ($d['ai_greeting'] ?? false), group: 'leads');
        $settings->set('leads.follow_up.enabled', (bool) ($d['enabled'] ?? false), group: 'leads');
        $settings->set('leads.follow_up.steps', $steps, group: 'leads');
        $settings->set('leads.follow_up.from_hour', (int) $d['from_hour'], group: 'leads');
        $settings->set('leads.follow_up.to_hour', (int) $d['to_hour'], group: 'leads');
        if (! empty($d['renew'])) {
            $leads->justdialToken(true);
        }
        $audit->record('providers.leads_saved', null, ['renewed' => ! empty($d['renew']), 'follow_up' => (bool) ($d['enabled'] ?? false), 'steps' => count($steps)]);

        return redirect()->route('admin.enquiries.settings')->with('status', ! empty($d['renew']) ? 'Saved. A new Justdial address was made: give it to Justdial, the old one stops working now.' : 'Lead automation saved.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorize('bookings.manage');
        $source = (string) $request->query('source', '');
        $audit->record('enquiry.exported', null, ['status' => $request->query('status', 'all'), 'source' => $source ?: 'all']);

        return response()->streamDownload(function () use ($request, $source) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Reference', 'Received (IST)', 'Status', 'Source', 'Lead id', 'Service', 'Name', 'Phone', 'Email', 'Mode', 'Language', 'Preferred date', 'Replied on WhatsApp', 'Reminders sent', 'Needs a call', 'Message']);
            Enquiry::with('offering.translations')
                ->when(isset(Enquiry::STATUSES[(string) $request->query('status', 'all')]), fn ($q) => $q->where('status', $request->query('status')))
                ->when(isset(LeadIntake::SOURCES[$source]), fn ($q) => $q->where('source', $source))
                ->orderBy('id')->chunk(500, function ($rows) use ($out) {
                    foreach ($rows as $e) {
                        fputcsv($out, array_map([self::class, 'csvSafe'], [$e->ref, $e->created_at->tz('Asia/Kolkata')->format('Y-m-d H:i'), $e->status, $e->sourceLabel(), $e->source_ref, $e->offering?->t()?->title,
                            $e->name, $e->phone_e164, $e->email, $e->mode, $e->language, $e->preferred_date?->format('Y-m-d'), $e->replied_at?->tz('Asia/Kolkata')->format('Y-m-d H:i'),
                            (string) $e->follow_up_step, $e->needs_call ? 'yes' : '', $e->message]));
                    }
                });
            fclose($out);
        }, 'enquiries-'.now('Asia/Kolkata')->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Prevents spreadsheet formula injection. */
    public static function csvSafe(?string $v): string
    {
        $v = (string) $v;

        return preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
    }
}
