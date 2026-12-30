<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Assistant\AiHealth;
use App\Domain\Assistant\AiProviders;
use App\Domain\Assistant\AiUsage;
use App\Domain\Assistant\Assistant;
use App\Domain\Notify\Fcm;
use App\Domain\Reports\ReportDrafter;
use App\Http\Controllers\Controller;
use App\Jobs\WriteAiRashifal;
use App\Support\Audit\AuditLogger;
use App\Support\Net\SafeHost;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Admin › Push notifications (Firebase) and Admin › AI assistant (providers, knowledge, conversations). */
class IntegrationsController extends Controller
{
    public function __construct(private SettingsRepository $settings, private AuditLogger $audit) {}

    // ---------------- Push (Firebase Cloud Messaging) ----------------
    public function push(Fcm $fcm): View
    {
        $this->authorize('providers.manage');

        return view('admin.integrations.push', [
            'account' => $fcm->account(), 'client' => $fcm->clientConfig(),
            'values' => ['api_key' => $this->settings->get('push.android.api_key'), 'app_id' => $this->settings->get('push.android.app_id'), 'sender_id' => $this->settings->get('push.android.sender_id')],
            'devices' => DB::table('push_tokens')->count(),
            'recent' => DB::table('user_notifications')->orderByDesc('id')->limit(20)->get(['kind', 'title', 'channels', 'created_at']),
        ]);
    }

    public function savePush(Request $request): RedirectResponse
    {
        $this->authorize('providers.manage');
        $d = $request->validate([
            'service_account' => ['nullable', 'string', 'max:10000'],
            'api_key' => ['required', 'string', 'regex:/^AIza[0-9A-Za-z_\-]{35}$/'],
            'app_id' => ['required', 'string', 'regex:/^1:\d{6,20}:android:[0-9a-f]{6,40}$/'],
            'sender_id' => ['required', 'string', 'regex:/^\d{6,20}$/'],
        ], ['api_key.regex' => 'The Android API key starts with AIza (Project settings › General › Your apps › Android).',
            'app_id.regex' => 'The Android App ID looks like 1:1234567890:android:abc123…',
            'sender_id.regex' => 'The sender ID is the project number (digits only).']);
        if (! empty($d['service_account'])) {
            if ($err = Fcm::validateServiceAccount($d['service_account'])) {
                throw ValidationException::withMessages(['service_account' => $err]);
            }
            $this->settings->set('push.fcm.service_account', $d['service_account'], secret: true, group: 'push');
        } elseif (! app(Fcm::class)->configured()) {
            throw ValidationException::withMessages(['service_account' => 'Paste the service-account JSON (Project settings › Service accounts › Generate new private key).']);
        }
        $this->settings->set('push.android.api_key', $d['api_key'], group: 'push');
        $this->settings->set('push.android.app_id', $d['app_id'], group: 'push');
        $this->settings->set('push.android.sender_id', $d['sender_id'], group: 'push');
        $this->audit->record('providers.push_saved', null, ['service_account_replaced' => ! empty($d['service_account'])]);

        return back()->with('status', 'Firebase settings saved. Use “Check credentials”, then open the app once so it registers for notifications.');
    }

    public function testPush(Request $request, Fcm $fcm): RedirectResponse
    {
        $this->authorize('providers.manage');
        $token = $request->validate(['token' => ['nullable', 'string', 'max:512']])['token'] ?? null;
        try {
            $fcm->accessToken(fresh: true);
            $msg = 'Credentials accepted by Google.';
            if ($token) {
                $r = $fcm->send($token, 'Test', 'Test notification', [], validateOnly: true);
                $msg .= $r === 'sent' ? ' The device token is valid.' : ' Device token check: '.$r;
            }
            $this->audit->record('providers.push_test', null, ['result' => 'ok']);

            return back()->with('status', $msg);
        } catch (Throwable $e) {
            $this->audit->record('providers.push_test', null, ['result' => 'failed']);

            return back()->withErrors(['token' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    // ---------------- AI assistant ----------------
    public function assistant(AiProviders $ai): View
    {
        $this->authorize('assistant.knowledge');
        $providers = [];
        foreach ($ai->providers() as $k => $p) {
            $providers[$k] = $p + ['daily_tokens' => $ai->dailyTokenLimit($k), 'enabled' => (bool) $this->settings->get("ai.$k.enabled"), 'current_model' => $ai->baseModel($k),
                'own_model' => (string) $this->settings->get("ai.$k.model"), 'vision_model' => (string) $this->settings->get("ai.$k.vision_model"), 'photos_model' => $ai->visionModel($k),
                'configured' => $ai->configured($k), 'key_masked' => $this->settings->masked("ai.$k.key")];
        }
        $order = (string) $this->settings->get('ai.order', AiProviders::DEFAULT_ORDER);
        $ord = array_values(array_unique(array_merge(array_values(array_filter(explode(',', $order), fn ($p) => isset($providers[$p]))), array_keys($providers))));
        $jobs = [];
        foreach (AiProviders::JOBS as $job => $label) {
            $jobAi = $ai->withPurpose($job);
            $first = $jobAi->firstWriter($job === 'palm');
            $jobs[$job] = ['label' => $label, 'provider' => (string) $this->settings->get("ai.route.$job"), 'model' => (string) $this->settings->get("ai.route.$job.model"),
                'first' => $first ? $ai->label($first).' · '.($job === 'palm' ? $jobAi->visionModel($first) : $jobAi->model($first)) : null];
        }

        return view('admin.integrations.assistant', [
            'providers' => $providers, 'enabled' => (bool) $this->settings->get('ai.enabled'), 'order' => $order, 'ord' => $ord,
            'jobs' => $jobs, 'status' => $ai->status(), 'tests' => AiProviders::lastTests(), 'reportWords' => app(ReportDrafter::class)->words(),
            'usageToday' => AiUsage::summary(1), 'usageWeek' => AiUsage::summary(7),
            'callLog' => DB::table('ai_call_log')->orderByDesc('id')->limit(60)->get(),
            'cfAccount' => $this->settings->get('ai.cloudflare.account_id'), 'limits' => ['user' => Assistant::dailyLimit(auth()->user()), 'guest' => Assistant::dailyLimit(null)],
            'active' => $ai->order(), 'canConfigure' => auth()->user()->can('providers.manage'), 'problem' => AiHealth::problem(),
            'knowledge' => DB::table('assistant_knowledge')->orderByDesc('active')->orderBy('title')->get(),
            'conversations' => DB::table('assistant_conversations as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
                ->select('c.*', 'u.name as customer')->selectSub(DB::table('assistant_messages')->whereColumn('conversation_id', 'c.id')->selectRaw('count(*)'), 'messages')
                ->orderByDesc('c.handoff')->orderByDesc('c.updated_at')->limit(30)->get(),
        ]);
    }

    /** Models one provider offers to the saved key (for the model boxes). */
    public function aiModels(string $provider, AiProviders $ai): JsonResponse
    {
        $this->authorize('providers.manage');
        abort_unless(isset($ai->providers()[$provider]), 404);
        if ($ai->keys($provider) === []) {
            return response()->json(['models' => [], 'message' => 'Save a key for '.$ai->label($provider).' first.']);
        }

        return response()->json(['models' => $ai->listModels($provider)]);
    }

    /** Tests every provider that has a key and a model, all at once. */
    public function testAllAssistant(AiProviders $ai): RedirectResponse
    {
        $this->authorize('providers.manage');
        $results = $ai->testAll();
        $this->audit->record('providers.ai_test_all', null, ['ok' => array_keys(array_filter($results, fn ($r) => $r['ok'])), 'failed' => array_keys(array_filter($results, fn ($r) => ! $r['ok']))]);
        if ($results === []) {
            return redirect(route('admin.assistant.edit').'#overview')->withErrors(['provider' => 'No provider has a key and a model yet.']);
        }
        $ok = count(array_filter($results, fn ($r) => $r['ok']));
        if ($ok > 0) {
            AiHealth::ok();
        }

        return redirect(route('admin.assistant.edit').'#overview')->with('status', "$ok of ".count($results).' providers answered. The results are in the table below.');
    }

    public function saveAssistant(Request $request, AiProviders $ai): RedirectResponse
    {
        $this->authorize('providers.manage');
        $ids = array_keys($ai->providers());
        $rules = ['enabled' => ['nullable', 'boolean'], 'order' => ['required', 'array', 'min:1'], 'order.*' => [Rule::in($ids)],
            'route' => ['nullable', 'array'], 'route.*' => ['nullable', Rule::in($ids)], 'route_model' => ['nullable', 'array'], 'route_model.*' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9@\/._:\-]+$/'],
            'daily_user' => ['required', 'integer', 'between:1,500'], 'report_words' => ['nullable', 'integer', 'between:300,1500'],
            'cloudflare_account_id' => ['nullable', 'regex:/^[a-f0-9]{32}$/'],
            'web_search' => ['nullable', 'boolean'], 'rashifal_enabled' => ['nullable', 'boolean'], 'rashifal_autopublish' => ['nullable', 'boolean'],
            'reports_enabled' => ['nullable', 'boolean'], 'whatsapp_bot' => ['nullable', 'boolean'], 'primary' => ['nullable', Rule::in($ids)]];
        foreach ($ids as $p) {
            $rules["{$p}_daily_tokens"] = ['nullable', 'integer', 'min:0', 'max:1000000000'];
            $rules["{$p}_enabled"] = ['nullable', 'boolean'];
            $rules["{$p}_key"] = ['nullable', 'string', 'max:3000', 'regex:/^[A-Za-z0-9_\-.:\/+=\s,]+$/'];
            $rules["{$p}_clear"] = ['nullable', 'boolean'];
            $rules["{$p}_model"] = ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9@\/._:\-]+$/'];
            $rules["{$p}_vision_model"] = ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9@\/._:\-]+$/'];
        }
        $d = $request->validate($rules, ['cloudflare_account_id.regex' => 'The Cloudflare account ID is 32 hexadecimal characters.']);
        foreach ($ids as $p) {
            $this->settings->set("ai.$p.daily_tokens", (int) ($d["{$p}_daily_tokens"] ?? 0), group: 'ai');
            $this->settings->set("ai.$p.enabled", (bool) ($d["{$p}_enabled"] ?? false), group: 'ai');
            if (! empty($d["{$p}_key"])) {
                // Several keys rotate when one reaches its limit: stored one per line.
                $keys = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $d["{$p}_key"]) ?: []))));
                $this->settings->set("ai.$p.key", implode("\n", array_slice($keys, 0, 20)), secret: true, group: 'ai');
            } elseif (! empty($d["{$p}_clear"])) {
                $this->settings->set("ai.$p.key", '', secret: true, group: 'ai');
            }
            $this->settings->set("ai.$p.model", trim((string) ($d["{$p}_model"] ?? '')), group: 'ai');
            if (array_key_exists("{$p}_vision_model", $d)) {
                $this->settings->set("ai.$p.vision_model", trim((string) ($d["{$p}_vision_model"] ?? '')), group: 'ai');
            }
        }
        $this->settings->set('ai.cloudflare.account_id', $d['cloudflare_account_id'] ?? '', group: 'ai');
        // "Main AI": the provider every job uses first unless the job has its own choice.
        $order = array_values(array_unique($d['order']));
        if (! empty($d['primary'])) {
            $order = array_values(array_unique([$d['primary'], ...$order]));
            if (! ($d["{$d['primary']}_enabled"] ?? false)) {
                $this->settings->set("ai.{$d['primary']}.enabled", true, group: 'ai');   // the main AI is always part of the rotation
            }
        }
        $this->settings->set('ai.order', implode(',', $order), group: 'ai');
        $this->settings->set('ai.daily_user', (int) $d['daily_user'], group: 'ai');
        foreach (array_keys(AiProviders::JOBS) as $job) {
            $this->settings->set("ai.route.$job", (string) ($d['route'][$job] ?? ''), group: 'ai');
            $this->settings->set("ai.route.$job.model", (string) ($d['route_model'][$job] ?? ''), group: 'ai');
        }
        if (! empty($d['report_words'])) {
            $this->settings->set('ai.reports.words', (int) $d['report_words'], group: 'ai');
        }
        $this->settings->set('ai.daily_guest', 0, group: 'ai'); // guest mode removed: the assistant needs a verified sign-in
        $this->settings->set('ai.enabled', (bool) ($d['enabled'] ?? false), group: 'ai');
        foreach (['web_search' => 'ai.web_search', 'rashifal_enabled' => 'ai.rashifal.enabled', 'rashifal_autopublish' => 'ai.rashifal.autopublish', 'reports_enabled' => 'ai.reports.enabled', 'whatsapp_bot' => 'whatsapp.bot.enabled'] as $field => $key) {
            if (array_key_exists($field, $d)) {
                $this->settings->set($key, (bool) $d[$field], group: strtok($key, '.'));
            }
        }
        $this->audit->record('providers.ai_saved', null, ['enabled' => (bool) ($d['enabled'] ?? false), 'order' => $order,
            'routes' => collect(AiProviders::JOBS)->keys()->mapWithKeys(fn ($j) => [$j => (string) ($d['route'][$j] ?? '')])->filter()->all()]);
        $fresh = app(AiProviders::class);
        $active = $fresh->order();
        $unready = collect(AiProviders::JOBS)->keys()->filter(fn ($j) => ($d['route'][$j] ?? '') !== '' && ! $fresh->configured((string) $d['route'][$j]))
            ->map(fn ($j) => $fresh->label((string) $d['route'][$j]))->unique()->values()->all();
        if (app(AiProviders::class)->available()) {
            AiHealth::ok();
            WriteAiRashifal::dispatch(); // queue worker writes the Rashifal with AI right away
        }

        $msg = ($d['enabled'] ?? false) && ! $active ? 'Saved, but no provider is both enabled and complete (key + model), so the AI stays off.'
            : 'AI settings saved. Main AI now: '.($active ? $fresh->label($active[0]) : 'none').'. Press "Test all" to check every key.';
        if ($unready) {
            $msg .= ' Note: '.implode(', ', $unready).' has no key or model yet, so the jobs given to it use the order until you add one.';
        }

        return redirect()->to(url()->previous(route('admin.assistant.edit')).(preg_match('/^[a-z]{3,12}$/', (string) $request->input('tab')) ? '#'.$request->input('tab') : ''))->with('status', $msg);
    }

    /** Adds an OpenAI-compatible platform (base URL + key + model); it joins the rotation like the built-in ones. */
    public function addCustomProvider(Request $request, AiProviders $ai): RedirectResponse
    {
        $this->authorize('providers.manage');
        $d = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'base' => ['required', 'string', 'max:300', 'url:https', 'regex:#^https://[^\s?#]+$#'],
            'model' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9@\/._:\-]+$/'],
            'key' => ['required', 'string', 'max:3000', 'regex:/^[A-Za-z0-9_\-.:\/+=\s,]+$/'],
            'daily_tokens' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ], ['base.regex' => 'Enter the base URL without ? or #, e.g. https://api.example.com/v1']);
        $base = rtrim(preg_replace('#/chat/completions/?$#', '', trim($d['base'])), '/');
        if ($err = SafeHost::check((string) parse_url($base, PHP_URL_HOST))) {
            return back()->withErrors(['base' => $err])->withInput();
        }
        $list = array_values($ai->customProviders());
        if (count($list) >= 20) {
            return back()->withErrors(['base' => 'At most 20 custom platforms.']);
        }
        $all = json_decode((string) $this->settings->get('ai.custom', '[]'), true) ?: [];
        $id = 'c_'.strtolower(Str::random(8));
        $all[] = ['id' => $id, 'label' => strip_tags(trim($d['label'])), 'base' => $base, 'model' => trim($d['model'])];
        $this->settings->set('ai.custom', json_encode(array_values($all)), group: 'ai');
        $keys = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $d['key']) ?: []))));
        $this->settings->set("ai.$id.key", implode("\n", array_slice($keys, 0, 20)), secret: true, group: 'ai');
        $this->settings->set("ai.$id.enabled", true, group: 'ai');
        $this->settings->set("ai.$id.daily_tokens", (int) ($d['daily_tokens'] ?? 0), group: 'ai');
        $order = array_filter(explode(',', (string) $this->settings->get('ai.order', AiProviders::DEFAULT_ORDER)));
        $this->settings->set('ai.order', implode(',', array_unique([...$order, $id])), group: 'ai');
        $this->audit->record('providers.ai_custom_added', null, ['id' => $id, 'host' => parse_url($base, PHP_URL_HOST)]);

        return redirect(route('admin.assistant.edit').'#custom')->with('status', $d['label'].' added at the end of the order. Press "Test" to check it.');
    }

    public function deleteCustomProvider(string $id): RedirectResponse
    {
        $this->authorize('providers.manage');
        abort_unless(preg_match('/^c_[a-z0-9]{4,20}$/', $id), 404);
        $all = array_values(array_filter(json_decode((string) $this->settings->get('ai.custom', '[]'), true) ?: [], fn ($c) => ($c['id'] ?? '') !== $id));
        $this->settings->set('ai.custom', json_encode($all), group: 'ai');
        $this->settings->set("ai.$id.key", '', secret: true, group: 'ai');
        $this->settings->set("ai.$id.enabled", false, group: 'ai');
        $this->settings->set('ai.order', implode(',', array_filter(explode(',', (string) $this->settings->get('ai.order', '')), fn ($p) => $p !== $id)), group: 'ai');
        $this->audit->record('providers.ai_custom_deleted', null, ['id' => $id]);

        return redirect(route('admin.assistant.edit').'#custom')->with('status', 'Platform removed.');
    }

    public function resetAiCooldowns(AiProviders $ai): RedirectResponse
    {
        $this->authorize('providers.manage');
        $ai->resetCooldowns();
        $this->audit->record('providers.ai_cooldowns_reset');

        return redirect(route('admin.assistant.edit').'#overview')->with('status', 'Every AI key will be tried again now.');
    }

    public function testAssistant(Request $request, AiProviders $ai): RedirectResponse
    {
        $this->authorize('providers.manage');
        $p = $request->validate(['provider' => ['required', Rule::in(array_keys($ai->providers()))]])['provider'];
        if (! $ai->configured($p)) {
            return back()->withErrors(['provider' => $ai->label($p).' needs an API key and a model first.']);
        }
        try {
            // Reasoning models (e.g. openai/gpt-oss-120b on Groq) spend tokens thinking first, so the limit must leave room for the answer.
            [$text, , , $ms] = $ai->withPurpose('test')->call($p, [['role' => 'user', 'content' => 'Reply with the single word OK.']], 300);
            $this->audit->record('providers.ai_test', null, ['provider' => $p, 'result' => 'ok']);
            AiProviders::rememberTest($p, true, (int) $ms, $ai->model($p), mb_substr($text, 0, 40));
            AiHealth::ok();

            return back()->with('status', $ai->label($p).' ('.$ai->model($p).") answered in {$ms} ms: “".mb_substr($text, 0, 40).'”');
        } catch (Throwable $e) {
            report($e);
            $this->audit->record('providers.ai_test', null, ['provider' => $p, 'result' => 'failed']);
            AiProviders::rememberTest($p, false, 0, $ai->model($p), $e->getMessage());

            return back()->withErrors(['provider' => mb_substr($e->getMessage(), 0, 300).' — model: '.$ai->model($p)]);
        }
    }

    public function saveKnowledge(Request $request): RedirectResponse
    {
        $this->authorize('assistant.knowledge');
        $d = $request->validate(['id' => ['nullable', 'integer', 'exists:assistant_knowledge,id'], 'title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:4000'], 'active' => ['nullable', 'boolean']]);
        $row = ['title' => $d['title'], 'body' => $d['body'], 'active' => (bool) ($d['active'] ?? false), 'updated_by' => $request->user()->id, 'updated_at' => now()];
        empty($d['id']) ? DB::table('assistant_knowledge')->insert($row + ['created_at' => now()]) : DB::table('assistant_knowledge')->where('id', $d['id'])->update($row);
        $this->audit->record('assistant.knowledge_saved', null, ['title' => $d['title']]);

        return redirect(route('admin.assistant.edit').'#knowledge')->with('status', 'Knowledge note saved. The assistant uses it from the next message.');
    }

    public function conversation(string $ref): View
    {
        $this->authorize('assistant.knowledge');
        $c = DB::table('assistant_conversations')->where('ref', $ref)->first();
        abort_unless($c, 404);
        $this->audit->record('assistant.conversation_viewed', null, ['conversation' => $ref]);

        return view('admin.integrations.conversation', ['c' => $c, 'customer' => $c->user_id ? DB::table('users')->find($c->user_id) : null,
            'messages' => DB::table('assistant_messages')->where('conversation_id', $c->id)->orderBy('id')->get()]);
    }
}
