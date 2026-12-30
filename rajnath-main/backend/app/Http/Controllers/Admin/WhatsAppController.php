<?php

namespace App\Http\Controllers\Admin;

use App\Domain\WhatsApp\LeadIntake;
use App\Domain\WhatsApp\WebSidecar;
use App\Domain\WhatsApp\WhatsAppConfig;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin › WhatsApp automation (connection, bot and follow-ups; providers.manage + step-up to change)
 * and Admin › WhatsApp inbox (every chat, the details the bot collected, replies by the team).
 */
class WhatsAppController extends Controller
{
    /** Ready-made replies for the team (one click fills the reply box). */
    public const QUICK_REPLIES = [
        'Namaste 🙏 Astro Rajnath Jha me aapka swagat hai. Hum aapki kya madad kar sakte hain?',
        'नमस्ते 🙏 आचार्य राजनाथ झा कार्यालय में आपका स्वागत है। हम आपकी क्या सहायता कर सकते हैं?',
        'Hello 🙏 Welcome to Acharya Dr. Rajnath Jha. How can we help you today?',
        'Kripya apni janm tithi, janm samay aur janm sthan bhej dijiye.',
        'Aap kab consultation chahenge? Hum time confirm kar denge.',
        'Booking ke liye yahan click karein: https://astrorajnathjha.com/services',
        'Dhanyavaad! Hamari team jaldi aapse sampark karegi.',
    ];

    public function __construct(private WhatsAppConfig $cfg, private SettingsRepository $settings, private AuditLogger $audit) {}

    public function edit(): View
    {
        $this->authorize('providers.manage');

        return view('admin.whatsapp.edit', [
            'mode' => $this->cfg->mode(), 'modes' => WhatsAppConfig::MODES,
            'cloud' => ['phone_number_id' => $this->cfg->get('whatsapp.cloud.phone_number_id'),
                'token' => $this->settings->masked('whatsapp.cloud.token'), 'app_secret' => $this->settings->masked('whatsapp.cloud.app_secret'),
                'template' => $this->cfg->get('whatsapp.cloud.template'), 'template_language' => $this->cfg->get('whatsapp.cloud.template_language', 'en'),
                'verify_token' => $this->cfg->verifyToken(), 'webhook' => route('webhooks.whatsapp.cloud')],
            'sidecarReady' => $this->cfg->sidecarConfigured(),
            'flags' => ['bot' => $this->cfg->botEnabled(), 'followups' => $this->cfg->followUpsEnabled(), 'notify' => $this->cfg->notificationsEnabled()],
            'delay' => ['min' => (int) $this->cfg->get('whatsapp.delay_min', 5), 'max' => (int) $this->cfg->get('whatsapp.delay_max', 8)],
            'available' => $this->cfg->available(),
            'justdialUrl' => route('webhooks.justdial', app(LeadIntake::class)->justdialToken()),
            'leadsAuto' => app(LeadIntake::class)->autoWhatsApp(),
            'recent' => DB::table('provider_deliveries')->where('channel', 'whatsapp')->orderByDesc('id')->limit(15)->get(),
        ]);
    }

    /**
     * Saves the connection and automation settings. The Cloud API needs the phone number ID, the access
     * token and the App secret (new or already saved): without the secret every incoming message fails
     * the signature check.
     */
    public function update(Request $request): RedirectResponse
    {
        $this->authorize('providers.manage');
        $d = $request->validate([
            'mode' => ['required', Rule::in(array_keys(WhatsAppConfig::MODES))],
            'phone_number_id' => ['nullable', 'regex:/^\d{6,20}$/'],
            'token' => ['nullable', 'string', 'max:600'], 'app_secret' => ['nullable', 'string', 'max:200'],
            'template' => ['nullable', 'regex:/^[a-z0-9_]{1,512}$/'], 'template_language' => ['nullable', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'bot' => ['nullable', 'boolean'], 'followups' => ['nullable', 'boolean'], 'notify' => ['nullable', 'boolean'],
            'delay_min' => ['nullable', 'integer', 'between:0,30'], 'delay_max' => ['nullable', 'integer', 'between:0,30', 'gte:delay_min'],
        ], ['phone_number_id.regex' => 'The phone number ID is the long number shown in Meta › WhatsApp › API setup.', 'template.regex' => 'Template names use lowercase letters, digits and _.']);
        if ($d['mode'] === 'cloud') {
            $missing = array_filter([
                'phone_number_id' => ($d['phone_number_id'] ?? $this->cfg->get('whatsapp.cloud.phone_number_id')) ? null : 'Enter the phone number ID to use the Cloud API.',
                'token' => (! empty($d['token']) || $this->cfg->get('whatsapp.cloud.token')) ? null : 'Enter the access token to use the Cloud API.',
                'app_secret' => (! empty($d['app_secret']) || $this->cfg->get('whatsapp.cloud.app_secret')) ? null : 'Enter the App secret: without it every incoming message is rejected.',
            ]);
            if ($missing) {
                return back()->withErrors($missing)->withInput($request->except(['token', 'app_secret']));
            }
        }
        $this->settings->set('whatsapp.mode', $d['mode'], group: 'whatsapp');
        foreach (['phone_number_id', 'template', 'template_language'] as $k) {
            if (array_key_exists($k, $d)) {
                $this->settings->set("whatsapp.cloud.$k", $d[$k] ?? '', group: 'whatsapp');
            }
        }
        foreach (['token', 'app_secret'] as $k) {
            if (! empty($d[$k])) {
                $this->settings->set("whatsapp.cloud.$k", trim($d[$k]), secret: true, group: 'whatsapp');
            }
        }
        foreach (['bot' => 'whatsapp.bot.enabled', 'followups' => 'whatsapp.followups', 'notify' => 'whatsapp.notify'] as $f => $key) {
            $this->settings->set($key, (bool) ($d[$f] ?? false), group: 'whatsapp');
        }
        foreach (['delay_min', 'delay_max'] as $k) {
            if (isset($d[$k])) {
                $this->settings->set("whatsapp.$k", (int) $d[$k], group: 'whatsapp');
            }
        }
        Cache::forget('wa.web.open');
        $this->audit->record('providers.whatsapp_saved', null, ['mode' => $d['mode']]);

        return back()->with('status', 'WhatsApp settings saved.');
    }

    public function saveLeads(Request $request, LeadIntake $leads): RedirectResponse
    {
        $this->authorize('providers.manage');
        $d = $request->validate(['auto' => ['nullable', 'boolean'], 'renew' => ['nullable', 'boolean']]);
        $this->settings->set('leads.auto_whatsapp', (bool) ($d['auto'] ?? false), group: 'leads');
        if (! empty($d['renew'])) {
            $leads->justdialToken(true);
        }
        $this->audit->record('providers.leads_saved', null, ['renewed' => ! empty($d['renew'])]);

        return back()->with('status', ! empty($d['renew']) ? 'New Justdial address made. Update it in your Justdial lead settings.' : 'Saved.');
    }

    /** Polled by the settings page: connection state and the QR code to scan (WhatsApp Web mode). */
    public function webStatus(WebSidecar $web): JsonResponse
    {
        $this->authorize('providers.manage');

        return response()->json($web->status())->header('Cache-Control', 'no-store');
    }

    public function webAction(Request $request, WebSidecar $web): RedirectResponse
    {
        $this->authorize('providers.manage');
        $a = $request->validate(['action' => ['required', 'in:logout,restart']])['action'];
        try {
            $a === 'logout' ? $web->logout() : $web->restart();
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['web' => 'The WhatsApp service did not respond. Is it running?']);
        }
        $this->audit->record('providers.whatsapp_web_'.$a);

        return back()->with('status', $a === 'logout' ? 'WhatsApp unlinked. Scan a new QR code to connect again.' : 'WhatsApp service restarted.');
    }

    public function test(Request $request, WhatsAppGateway $gateway): RedirectResponse
    {
        $this->authorize('providers.manage');
        $to = WhatsAppConfig::e164((string) $request->validate(['to' => ['required', 'string', 'max:24']])['to']);
        if (! $to) {
            return back()->withErrors(['to' => 'Enter a mobile number with country code.']);
        }
        $ok = $gateway->send($to, 'Test message from '.config('brand')['brand.name'].' WhatsApp automation ✅', 'staff:'.$request->user()->id, false, 'test');
        $this->audit->record('providers.whatsapp_test', null, ['result' => $ok ? 'ok' : 'failed']);

        return $ok ? back()->with('status', 'Test message sent.') : back()->withErrors(['to' => 'Not sent. Check the connection (and, for the Cloud API, that the number has messaged you in the last 24 hours or a template is set).']);
    }

    // ---------------- Inbox ----------------
    public function inbox(Request $request): View
    {
        $this->authorize('whatsapp.inbox');
        $q = trim((string) $request->query('q', ''));

        return view('admin.whatsapp.inbox', [
            'q' => $q, 'filter' => (string) $request->query('filter', 'all'), 'available' => $this->cfg->available(), 'mode' => $this->cfg->mode(),
            'rows' => DB::table('whatsapp_contacts as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
                ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('c.phone_e164', 'like', '%'.preg_replace('/\D/', '', $q).'%')->orWhere('c.name', 'like', '%'.addcslashes($q, '%_').'%')))
                ->when($request->query('filter') === 'person', fn ($x) => $x->where('c.needs_person', true))
                ->when($request->query('filter') === 'pending', fn ($x) => $x->whereNotNull('c.pending'))
                ->when($request->query('filter') === 'unread', fn ($x) => $x->where('c.unread', '>', 0))
                ->when($request->query('filter') === 'open', fn ($x) => $x->where('c.status', 'open'))
                ->when($request->query('filter') === 'resolved', fn ($x) => $x->where('c.status', 'resolved'))
                ->when($request->query('filter') === 'aioff', fn ($x) => $x->where('c.bot_paused', true))
                ->select('c.*', 'u.name as customer')
                ->selectSub(DB::table('whatsapp_messages')->whereColumn('contact_id', 'c.id')->orderByDesc('id')->limit(1)->select('body'), 'last_body')
                ->orderByDesc('c.needs_person')->orderByRaw('GREATEST(COALESCE(c.last_inbound_at, c.created_at), COALESCE(c.last_outbound_at, c.created_at)) DESC')
                ->paginate(30)->withQueryString(),
        ]);
    }

    /** One conversation. The page reloads itself every 25 s, so the view is audited at most once per 10 minutes per staff member. */
    public function show(Request $request, int $id): View
    {
        $this->authorize('whatsapp.inbox');
        $c = DB::table('whatsapp_contacts')->find($id);
        abort_unless($c, 404);
        DB::table('whatsapp_contacts')->where('id', $id)->update(['unread' => 0]);
        if (Cache::add('wa.viewed.'.$request->user()->id.'.'.$id, 1, 600)) {
            $this->audit->record('whatsapp.conversation_viewed', null, ['contact' => $id]);
        }

        return view('admin.whatsapp.show', [
            'quick' => self::QUICK_REPLIES,
            'stats' => DB::table('whatsapp_messages')->where('contact_id', $id)->selectRaw("count(*) n, sum(direction = 'in') inbound, sum(author = 'bot') ai, sum(author like 'staff:%') staff, min(created_at) first")->first(),
            'c' => $c, 'user' => $c->user_id ? DB::table('users')->find($c->user_id) : null,
            'messages' => DB::table('whatsapp_messages')->where('contact_id', $id)->orderByDesc('id')->limit(200)->get()->reverse(),
            'pending' => $c->pending ? json_decode($c->pending, true) : null, 'collected' => $c->collected ? json_decode($c->collected, true) : [],
            'enquiries' => DB::table('enquiries')->where('phone_e164', $c->phone_e164 ?? '-')->orderByDesc('id')->limit(10)->get(['ref', 'name', 'status', 'created_at']),
            'available' => $this->cfg->available(),
        ]);
    }

    public function reply(Request $request, int $id, WhatsAppGateway $gateway): RedirectResponse
    {
        $this->authorize('whatsapp.inbox');
        $c = DB::table('whatsapp_contacts')->find($id);
        abort_unless($c, 404);
        $text = trim($request->validate(['text' => ['required', 'string', 'max:3000']])['text']);
        $ok = $gateway->sendToContact($c, $text, 'staff:'.$request->user()->id, false, 'staff_reply');
        if ($ok) {
            DB::table('whatsapp_contacts')->where('id', $id)->update(['needs_person' => false, 'updated_at' => now()]);
        }

        return $ok ? back()->with('status', 'Sent.') : back()->withErrors(['text' => 'Not sent: WhatsApp is not connected (or, on the Cloud API, the 24-hour reply window has closed).']);
    }

    public function toggle(Request $request, int $id): RedirectResponse
    {
        $this->authorize('whatsapp.inbox');
        $d = $request->validate(['what' => ['required', 'in:bot,handled,clear_pending,resolve,notes'], 'name' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:5000']]);
        $c = DB::table('whatsapp_contacts')->find($id);
        abort_unless($c, 404);
        $upd = match ($d['what']) {
            'bot' => ['bot_paused' => ! $c->bot_paused],
            'handled' => ['needs_person' => false],
            'clear_pending' => ['pending' => null],
            'resolve' => ['status' => $c->status === 'resolved' ? 'open' : 'resolved', 'needs_person' => false, 'unread' => 0],
            'notes' => ['name' => isset($d['name']) ? mb_substr(trim(strip_tags($d['name'])), 0, 120) : $c->name, 'notes' => $d['notes'] ?? null],
        };
        DB::table('whatsapp_contacts')->where('id', $id)->update($upd + ['updated_at' => now()]);
        $this->audit->record('whatsapp.contact_updated', null, ['contact' => $id, 'what' => $d['what']]);

        return back()->with('status', 'Saved.');
    }
}
