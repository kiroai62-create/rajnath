<?php

namespace App\Domain\Assistant;

use App\Support\Net\SafeHost;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Every AI call goes through this class. All providers below speak the OpenAI Chat Completions
 * format (Bearer key, POST {base}/chat/completions). Most of them have a free tier with a daily or
 * per-minute limit, so the class rotates automatically:
 *
 *  - Each provider may hold several API keys (one per line). A key that hits a limit (HTTP 429,
 *    402, quota or rate-limit errors) is put on a cool-down, using the provider's Retry-After when
 *    given, and the next key or the next provider in the owner's order answers instead.
 *  - Server errors (5xx, timeouts) put the key on a short cool-down so a broken provider is
 *    skipped for a minute instead of slowing every request.
 *  - When every key is cooling down the full order is tried anyway, so a short limit never
 *    switches the AI off completely.
 *
 * Keys are stored encrypted in settings. Model names change often, so they are editable in
 * Admin › AI assistant (defaults below were checked in December 2026).
 *
 * Choosing the AI: staff can pick any provider with a key and a model for one piece of work (prefer()), and the
 * owner can give each job its own provider and model (JOBS, "ai.route.{job}"). The chosen one is always tried first;
 * if it fails, hits a limit or returns an unusable answer, the rotation order takes over automatically. Work with
 * photos (palmistry) only goes to models that read images ("vision" below, or the owner's "Model for photos").
 */
class AiProviders
{
    public const PROVIDERS = [
        'groq' => ['label' => 'Groq', 'base' => 'https://api.groq.com/openai/v1', 'model' => 'openai/gpt-oss-120b', 'free' => true, 'keys' => 'console.groq.com › API Keys (free, no card)', 'vision' => 'meta-llama/llama-4-scout-17b-16e-instruct'],
        'gemini' => ['label' => 'Google Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'model' => 'gemini-3.8-flash', 'free' => true, 'keys' => 'aistudio.google.com › Get API key (free tier)', 'vision' => ''],
        'zhipu' => ['label' => 'Z.ai GLM (Zhipu)', 'base' => 'https://api.z.ai/api/paas/v4', 'model' => 'glm-4.7-flash', 'free' => true, 'keys' => 'z.ai › API Keys. GLM-4.7-Flash and GLM-4.5-Flash are free; GLM-5.x models are paid (or free on OpenRouter)', 'vision' => 'glm-4.6v-flash'],
        'openrouter' => ['label' => 'OpenRouter (free models)', 'base' => 'https://openrouter.ai/api/v1', 'model' => 'openrouter/free', 'free' => true, 'keys' => 'openrouter.ai › Keys. "openrouter/free" picks any free model; or enter one, e.g. a GLM or MiniMax model id ending in :free', 'vision' => 'google/gemma-3-27b-it:free'],
        'minimax' => ['label' => 'MiniMax', 'base' => 'https://api.minimax.io/v1', 'model' => 'MiniMax-M3', 'free' => true, 'keys' => 'platform.minimax.io › API Keys (free credits for new accounts)', 'vision' => ''],
        'mistral' => ['label' => 'Mistral', 'base' => 'https://api.mistral.ai/v1', 'model' => 'mistral-small-latest', 'free' => true, 'keys' => 'console.mistral.ai › API Keys (free "Experiment" plan)', 'vision' => 'mistral-small-latest'],
        'nvidia' => ['label' => 'NVIDIA NIM', 'base' => 'https://integrate.api.nvidia.com/v1', 'model' => 'meta/llama-3.3-70b-instruct', 'free' => true, 'keys' => 'build.nvidia.com › Get API key (free developer access)', 'vision' => 'meta/llama-4-maverick-17b-128e-instruct'],
        'github' => ['label' => 'GitHub Models', 'base' => 'https://models.github.ai/inference', 'model' => 'openai/gpt-4.1-mini', 'free' => true, 'keys' => 'github.com › Settings › Developer settings › Fine-grained token with "Models" read permission (free, rate limited)', 'vision' => 'openai/gpt-4.1-mini'],
        'cloudflare' => ['label' => 'Cloudflare Workers AI', 'base' => 'https://api.cloudflare.com/client/v4/accounts/{account}/ai/v1', 'model' => '@cf/openai/gpt-oss-120b', 'free' => true, 'keys' => 'dash.cloudflare.com › AI › Workers AI › Use REST API (token with Workers AI permission) + Account ID (free daily allowance)', 'vision' => '@cf/meta/llama-4-scout-17b-16e-instruct'],
        'sambanova' => ['label' => 'SambaNova', 'base' => 'https://api.sambanova.ai/v1', 'model' => 'Meta-Llama-3.3-70B-Instruct', 'free' => true, 'keys' => 'cloud.sambanova.ai › API Keys', 'vision' => 'Llama-4-Maverick-17B-128E-Instruct'],
        'huggingface' => ['label' => 'Hugging Face', 'base' => 'https://router.huggingface.co/v1', 'model' => 'openai/gpt-oss-120b', 'free' => true, 'keys' => 'huggingface.co › Settings › Access Tokens (token with "Inference Providers" permission)', 'vision' => 'meta-llama/Llama-4-Scout-17B-16E-Instruct'],
        'cohere' => ['label' => 'Cohere', 'base' => 'https://api.cohere.ai/compatibility/v1', 'model' => 'command-a-03-2025', 'free' => true, 'keys' => 'dashboard.cohere.com › API Keys (free trial key)', 'vision' => 'command-a-vision-07-2025'],
        'cerebras' => ['label' => 'Cerebras', 'base' => 'https://api.cerebras.ai/v1', 'model' => 'gpt-oss-120b', 'free' => false, 'keys' => 'cloud.cerebras.ai › API Keys (trial credit, then paid)', 'vision' => ''],
        'openai' => ['label' => 'OpenAI', 'base' => 'https://api.openai.com/v1', 'model' => '', 'free' => false, 'keys' => 'platform.openai.com › API keys (paid). Enter a current model id from platform.openai.com/docs/models', 'vision' => ''],
    ];

    /** Fallback order used until the owner saves one. Free providers first. */
    public const DEFAULT_ORDER = 'groq,gemini,zhipu,openrouter,minimax,mistral,nvidia,github,cloudflare,sambanova,huggingface,cohere,cerebras,openai';

    /** Total time one assistant chat may spend on AI calls. Kept well below the app's 90 s wait. */
    public const CHAT_BUDGET_SECONDS = 55;

    /** Longest cool-down for a key that hit its limit (daily quotas reset at most a day later). */
    private const MAX_COOLDOWN_SECONDS = 6 * 3600;

    /** What the calls are for (usage log and the owner's choice per job): chat, report, palm, whatsapp, rashifal, translate, general… */
    private string $purpose = 'general';

    /** Provider chosen by the caller for these calls (staff pick on a page). Null = the job's choice, then the order. */
    private ?string $explicit = null;

    /** Model chosen by the caller for the explicit provider (null = the provider's model). */
    private ?string $explicitModel = null;

    public function __construct(private SettingsRepository $settings) {}

    /** Jobs the owner can give their own AI (Admin › AI › "Which AI for which job"). */
    public const JOBS = [
        'report' => 'Reports (Kundli, Varshphal and all written reports)',
        'palm' => 'Palmistry readings from photos (needs a model that reads images)',
        'whatsapp' => 'WhatsApp replies and bookings',
        'chat' => 'Website chat',
        'chat_app' => 'App chat',
        'rashifal' => 'Rashifal',
        'translate' => 'Website translation',
        'general' => 'Admin writing help, product and gallery text',
    ];

    /** Model ids accepted from the admin and from staff picks. */
    public const MODEL_PATTERN = '/^[A-Za-z0-9@\/._:\-]{1,100}$/';

    /** Same providers, for one job. A provider chosen with prefer() stays chosen. */
    /** Unix time (seconds) after which no further AI request is started; null = no overall limit. */
    private ?float $deadline = null;

    /**
     * Every request made through the copy ends by $deadline (unix time): each HTTP timeout is cut to the time left
     * and no provider or key is tried once less than 10 seconds remain. Used by background jobs that must finish
     * well before the queue kills them.
     */
    public function withDeadline(?float $deadline): static
    {
        $c = clone $this;
        $c->deadline = $deadline;

        return $c;
    }

    /**
     * The provider that would really write first: the first in order() with a model for the job (for photos, one
     * that reads images; complete() skips the others). For the "Now first" preview in Admin › AI.
     */
    public function firstWriter(bool $images = false): ?string
    {
        foreach ($this->order() as $p) {
            if (($images ? $this->visionModel($p) : $this->model($p)) !== '') {
                return $p;
            }
        }

        return null;
    }

    /** Seconds left before the deadline (PHP_INT_MAX without one). */
    public function secondsLeft(): int
    {
        return $this->deadline === null ? PHP_INT_MAX : (int) floor($this->deadline - microtime(true));
    }

    /** The timeout for one request, cut to the time left; throws when the deadline is (almost) reached. */
    private function timeoutWithinDeadline(string $p, int $timeout): int
    {
        $left = $this->secondsLeft();
        if ($left < 10) {
            throw new RuntimeException($this->label($p).': out of time');
        }

        return min($timeout, $left);
    }

    public function withPurpose(string $purpose): static
    {
        $c = clone $this;
        $c->purpose = preg_replace('/[^a-z_]/', '', strtolower($purpose)) ?: 'general';

        return $c;
    }

    /**
     * Use this provider first (and optionally this model on it). Every other provider stays an automatic
     * fallback, so a limit or an outage never stops the work. The provider only needs a key and a model: it does
     * not have to be ticked for the automatic rotation. Null or an unknown provider = the job's choice, then the order.
     */
    public function prefer(?string $provider, ?string $model = null): static
    {
        $c = clone $this;
        $c->explicit = $provider !== null && $provider !== '' && isset($this->providers()[$provider]) ? $provider : null;
        $c->explicitModel = $c->explicit && $model !== null && preg_match(self::MODEL_PATTERN, trim($model)) ? trim($model) : null;

        return $c;
    }

    public function purpose(): string
    {
        return $this->purpose;
    }

    /** Provider tried first for these calls: the staff pick, else the owner's choice for the job, else null (the order). */
    public function preferred(): ?string
    {
        if ($this->explicit !== null) {
            return $this->explicit;
        }
        $p = (string) $this->settings->get('ai.route.'.$this->purpose);

        return $p !== '' && isset($this->providers()[$p]) ? $p : null;
    }

    /** Model for the preferred provider (staff pick, else the job's model box), or null for the provider's own model. */
    public function preferredModel(): ?string
    {
        if ($this->explicit !== null) {
            return $this->explicitModel;
        }
        if ($this->preferred() === null) {
            return null;
        }
        $m = trim((string) $this->settings->get('ai.route.'.$this->purpose.'.model'));

        return $m !== '' && preg_match(self::MODEL_PATTERN, $m) ? $m : null;
    }

    /**
     * Providers staff may pick on a page ("Write with AI using…"): every provider with a key and a model, in the owner's
     * order, whether or not it is ticked for the automatic rotation.
     *
     * @return array<string, string> id => "Label · model"
     */
    public function choices(bool $images = false): array
    {
        $order = array_values(array_unique([...array_filter(explode(',', (string) $this->settings->get('ai.order', self::DEFAULT_ORDER))), ...array_keys($this->providers())]));
        $out = [];
        foreach ($order as $p) {
            if (! isset($this->providers()[$p]) || ! $this->configured($p)) {
                continue;
            }
            $model = $images ? $this->visionModel($p) : $this->baseModel($p);
            if ($images && $model === '') {
                continue;
            }
            $out[$p] = $this->label($p).' · '.$model.($this->settings->get("ai.$p.enabled") ? '' : ' (not in automatic rotation)');
        }

        return $out;
    }

    /**
     * Built-in providers plus the OpenAI-compatible platforms the owner added (freellmapi, LiteLLM,
     * Together, Fireworks, DeepInfra, any self-hosted gateway…): id => label, base, model, keys, free, custom.
     *
     * @return array<string, array{label: string, base: string, model: string, keys: string, free: bool, custom?: bool}>
     */
    public function providers(): array
    {
        $out = self::PROVIDERS;
        foreach ($this->customProviders() as $id => $c) {
            $out[$id] = ['label' => $c['label'], 'base' => $c['base'], 'model' => $c['model'], 'free' => true, 'custom' => true,
                'keys' => 'Your OpenAI-compatible platform ('.parse_url($c['base'], PHP_URL_HOST).')'];
        }

        return $out;
    }

    /** @return array<string, array{label: string, base: string, model: string}> */
    public function customProviders(): array
    {
        $list = json_decode((string) $this->settings->get('ai.custom', '[]'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $c) {
            if (is_array($c) && preg_match('/^c_[a-z0-9]{4,20}$/', (string) ($c['id'] ?? '')) && str_starts_with((string) ($c['base'] ?? ''), 'https://')) {
                $out[$c['id']] = ['label' => mb_substr((string) ($c['label'] ?? 'Custom'), 0, 60), 'base' => rtrim((string) $c['base'], '/'), 'model' => (string) ($c['model'] ?? '')];
            }
        }

        return $out;
    }

    public function label(string $p): string
    {
        return (string) ($this->providers()[$p]['label'] ?? $p);
    }

    /** Daily token budget of a provider (0 = no limit). */
    public function dailyTokenLimit(string $p): int
    {
        return max(0, (int) $this->settings->get("ai.$p.daily_tokens", 0));
    }

    /** The provider used up its daily token budget (it rests until midnight, India time). */
    public function overDailyLimit(string $p): bool
    {
        $limit = $this->dailyTokenLimit($p);

        return $limit > 0 && AiUsage::tokensToday($p) >= $limit;
    }

    /** Model used for $p in these calls: the chosen model when $p is the preferred provider, else the provider's model. */
    public function model(string $p): string
    {
        if ($p === $this->preferred() && ($m = $this->preferredModel()) !== null) {
            return $m;
        }

        return $this->baseModel($p);
    }

    /** The provider's own model (Admin › AI › provider card), or the built-in default. */
    public function baseModel(string $p): string
    {
        return trim((string) ($this->settings->get("ai.$p.model") ?: ($this->providers()[$p]['model'] ?? '')));
    }

    /**
     * Whether a model id is one that reads images (photos of palms). Model names follow the vendors' naming, so this
     * is a list of known multimodal families; the owner can set a "Model for photos" per provider for anything else.
     */
    public static function readsImages(string $model): bool
    {
        return (bool) preg_match('#(gemini|gemma-3|gpt-4o|gpt-4\.1|gpt-[5-9]|(^|/)o[34](-|$)|llama-4|llama-3\.2-(11|90)b-vision|vision|pixtral|mistral-(small|medium)|qwen[\d.]*-?vl|qvq|glm-[\d.]+v|claude|internvl|llava|phi-4-multimodal|minimax-vl|kimi-vl|nemotron[\w.-]*vl|-vl\b)#i', $model);
    }

    /**
     * Model of $p used for photos: the owner's "Model for photos", else the chosen/normal model when it reads images,
     * else the provider's known vision model. Empty = this provider cannot read the photos and is skipped for them.
     */
    public function visionModel(string $p): string
    {
        if ($p === $this->preferred() && ($m = $this->preferredModel()) !== null) {
            return $m;   // picked on purpose by staff or the owner: trusted
        }
        $own = trim((string) $this->settings->get("ai.$p.vision_model"));
        if ($own !== '') {
            return $own;
        }
        $model = $this->baseModel($p);
        if ($model !== '' && self::readsImages($model)) {
            return $model;
        }

        return (string) ($this->providers()[$p]['vision'] ?? '');
    }

    /** @param  list<array<string, mixed>>  $messages */
    public static function hasImages(array $messages): bool
    {
        foreach ($messages as $m) {
            foreach (is_array($m['content'] ?? null) ? $m['content'] : [] as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'image_url') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * API keys of one provider. Several keys (one per line, or separated by commas) rotate when
     * one reaches its free limit.
     *
     * @return list<string>
     */
    public function keys(string $p): array
    {
        $raw = (string) $this->settings->get("ai.$p.key");

        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []), fn ($k) => $k !== '')));
    }

    public function configured(string $p): bool
    {
        return $this->keys($p) !== [] && $this->model($p) !== '' && ($p !== 'cloudflare' || $this->settings->get('ai.cloudflare.account_id'));
    }

    /** Enabled and complete providers in the owner's order (cooling-down ones included). */
    public function enabledOrder(): array
    {
        $order = array_filter(explode(',', (string) $this->settings->get('ai.order', self::DEFAULT_ORDER)));

        return array_values(array_filter(array_unique($order), fn ($p) => isset($this->providers()[$p]) && $this->settings->get("ai.$p.enabled") && $this->configured($p)));
    }

    /**
     * Providers to try, in order: the provider chosen for these calls first (staff pick or the job's choice; it only
     * needs a key and a model), then the automatic rotation. Providers whose every key is cooling down after a limit
     * move to the end (the chosen one too, until it is ready again), so the next free provider answers first but
     * nothing is ever dropped completely. A provider over its daily token budget rests until midnight (India time),
     * even when it was chosen.
     */
    public function order(): array
    {
        $all = array_values(array_filter($this->enabledOrder(), fn ($p) => ! $this->overDailyLimit($p)));
        $ready = array_values(array_filter($all, fn ($p) => $this->readyKeys($p) !== []));
        $pref = $this->preferred();
        $usable = $pref !== null && $this->configured($pref) && ! $this->overDailyLimit($pref);
        // The chosen AI goes first while it has a key that is not resting; a resting one waits behind the ready ones.
        $first = $usable && $this->readyKeys($pref) !== [] ? [$pref] : [];
        $last = $usable ? [$pref] : [];

        return array_values(array_unique(array_merge($first, $ready, $all, $last)));
    }

    /** AI is switched on and at least one provider can answer these calls. */
    public function available(): bool
    {
        return (bool) $this->settings->get('ai.enabled') && $this->order() !== [];
    }

    private static function cooldownKey(string $p, string $key): string
    {
        return 'ai.cooldown.'.$p.'.'.substr(hash('sha256', $key), 0, 16);
    }

    /** @return list<string> keys of $p that are not cooling down */
    private function readyKeys(string $p): array
    {
        return array_values(array_filter($this->keys($p), fn ($k) => ! Cache::has(self::cooldownKey($p, $k))));
    }

    /** Keys to try for one provider: ready ones first, then the cooling ones as a last resort. */
    private function keysToTry(string $p): array
    {
        return array_values(array_unique(array_merge($this->readyKeys($p), $this->keys($p))));
    }

    /**
     * Status of every provider for the admin page.
     *
     * @return array<string, array{keys: int, ready: int, cooling_until: ?string, tokens_today: int, daily_limit: int, over_limit: bool}>
     */
    public function status(): array
    {
        $out = [];
        foreach (array_keys($this->providers()) as $p) {
            $keys = $this->keys($p);
            $until = null;
            foreach ($keys as $k) {
                $t = Cache::get(self::cooldownKey($p, $k));
                if ($t && (! $until || $t < $until)) {
                    $until = $t;
                }
            }
            $out[$p] = ['keys' => count($keys), 'ready' => count($this->readyKeys($p)), 'cooling_until' => $until,
                'tokens_today' => AiUsage::tokensToday($p), 'daily_limit' => $this->dailyTokenLimit($p), 'over_limit' => $this->overDailyLimit($p)];
        }

        return $out;
    }

    /** Clears every cool-down (Admin › AI assistant › "Retry all now"). */
    public function resetCooldowns(): void
    {
        foreach (array_keys($this->providers()) as $p) {
            foreach ($this->keys($p) as $k) {
                Cache::forget(self::cooldownKey($p, $k));
            }
        }
    }

    private function coolDown(string $p, string $key, int $seconds): void
    {
        $seconds = max(15, min(self::MAX_COOLDOWN_SECONDS, $seconds));
        Cache::put(self::cooldownKey($p, $key), now()->addSeconds($seconds)->toIso8601String(), $seconds);
    }

    /**
     * Whether a failed response means "this key reached its limit" (rotate to the next key or
     * provider) and for how long. Returns null for other errors.
     */
    public static function limitSeconds(Response $res): ?int
    {
        $status = $res->status();
        $text = strtolower(mb_substr($res->body(), 0, 2000));
        $isLimit = in_array($status, [402, 429], true)
            || ($status === 403 && preg_match('/quota|limit|exceed|credit|billing|balance/', $text))
            || preg_match('/rate.?limit|quota|insufficient_quota|too many requests|resource_exhausted|exceeded your|credits? (are )?exhausted|insufficient balance/', $text);
        if (! $isLimit) {
            return null;
        }
        $retry = $res->header('Retry-After');
        if (is_numeric($retry)) {
            return (int) $retry;
        }
        foreach (['x-ratelimit-reset-requests', 'x-ratelimit-reset-tokens', 'x-ratelimit-reset'] as $h) {
            $v = (string) $res->header($h);
            if ($v !== '' && preg_match('/^(?:(\d+)h)?(?:(\d+)m(?!s))?(?:([\d.]+)s)?$/', $v, $m) && $v !== '') {
                $sec = (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ceil((float) ($m[3] ?? 0));
                if ($sec > 0) {
                    return $sec;
                }
            }
            if (is_numeric($v) && (int) $v > 0) {
                // Some providers send an epoch time, others seconds.
                return (int) $v > 1_000_000_000 ? max(15, (int) $v - time()) : (int) $v;
            }
        }

        // Daily or monthly quota: wait an hour before trying this key again. Per-minute limit: one minute.
        return preg_match('/day|daily|month|quota|credit|balance|billing/', $text) ? 3600 : 60;
    }

    private function url(string $p): string
    {
        $base = (string) ($this->providers()[$p]['base'] ?? '');
        if (! empty($this->providers()[$p]['custom'])) {
            // Admin-entered address: https only and never a private network. Checked on every call and the connection is
            // pinned to the approved IP (no DNS rebinding); redirects are never followed (see httpOptions()).
            $host = (string) parse_url($base, PHP_URL_HOST);
            [$err, $ip] = str_starts_with($base, 'https://') ? SafeHost::vet($host) : ['https only', null];
            if ($err !== null) {
                throw new RuntimeException($this->label($p).': address not allowed ('.$err.')');
            }
            $port = (int) (parse_url($base, PHP_URL_PORT) ?: 443);
            $this->pinned[$p] = ['allow_redirects' => false]
                + ($ip ? ['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]]] : []);
        }
        if ($p === 'cloudflare') {
            $acct = (string) $this->settings->get('ai.cloudflare.account_id');
            if (! preg_match('/^[a-f0-9]{32}$/', $acct)) {
                throw new RuntimeException('Cloudflare account ID looks wrong.');
            }
            $base = str_replace('{account}', $acct, $base);
        }

        return $base.'/chat/completions';
    }

    /** @var array<string, array<string, mixed>> HTTP options for admin-entered providers, set by url() */
    private array $pinned = [];

    /** Guzzle options for the provider's last url(): custom providers get no redirects and a pinned IP. */
    private function httpOptions(string $p): array
    {
        return empty($this->providers()[$p]['custom']) ? [] : ($this->pinned[$p] ?? ['allow_redirects' => false]);
    }

    /** One HTTP request to a provider with one key. */
    private function send(string $p, string $key, array $body, int $timeout): Response
    {
        $url = $this->url($p);
        $req = Http::withToken($key)->acceptJson()->timeout($timeout)->connectTimeout(5)->withOptions($this->httpOptions($p));
        if ($p === 'openrouter') {
            $req = $req->withHeaders(['HTTP-Referer' => (string) config('app.url'), 'X-Title' => (string) config('app.name')]);
        }

        return $req->post($url, $body);
    }

    /**
     * Sends one request, rotating through the provider's keys. A key that hits a limit or a
     * server error is cooled down and the next key is tried. Throws when no key answered.
     */
    private function sendRotating(string $p, array $body, int $timeout): Response
    {
        $last = null;
        $model = (string) ($body['model'] ?? '');
        foreach ($this->keysToTry($p) as $key) {
            $timeout = $this->timeoutWithinDeadline($p, $timeout);
            $t0 = hrtime(true);
            $ms = fn () => (int) ((hrtime(true) - $t0) / 1e6);
            try {
                $res = $this->send($p, $key, $body, $timeout);
            } catch (ConnectionException $e) {
                $this->coolDown($p, $key, 60);
                $last = new RuntimeException($this->label($p).': '.mb_substr($e->getMessage(), 0, 160));
                AiUsage::record($p, $model, $this->purpose, 'error', null, null, $ms(), $last->getMessage());

                continue;
            }
            if ($res->successful()) {
                AiUsage::record($p, $model, $this->purpose, 'ok', (int) $res->json('usage.prompt_tokens'), (int) $res->json('usage.completion_tokens'), $ms());

                return $res;
            }
            if (($wait = self::limitSeconds($res)) !== null) {
                $this->coolDown($p, $key, $wait);
                $last = $this->errorFrom($p, $res, ' (limit reached; rotating)');
                AiUsage::record($p, $model, $this->purpose, 'limit', null, null, $ms(), $last->getMessage());

                continue;
            }
            if ($res->serverError()) {
                $this->coolDown($p, $key, 60);
            }
            $err = $this->errorFrom($p, $res);
            AiUsage::record($p, $model, $this->purpose, 'error', null, null, $ms(), 'HTTP '.$res->status().' '.$err->getMessage());
            if (in_array($res->status(), [401, 403], true)) {
                // A wrong or revoked key: skip it for an hour, the next key may still work.
                $this->coolDown($p, $key, 3600);
                $last = $err;

                continue;
            }
            throw $err;
        }
        throw $last ?? new RuntimeException($this->label($p).': no API key');
    }

    /** Removes "thinking" blocks some models (MiniMax, DeepSeek, Qwen) put in the answer text. */
    public static function cleanText(string $text): string
    {
        $text = preg_replace('#<think(?:ing)?>.*?</think(?:ing)?>#s', '', $text) ?? $text;

        return trim(preg_replace('#^.*?</think>#s', '', $text) ?? $text);
    }

    /**
     * Whether the model "thinks" before answering (GPT-OSS, Qwen 3, o-series, GPT-5+, Gemini 2.5+/3).
     * Thinking tokens count against the token limit, so a small limit can leave the answer empty.
     */
    public static function isReasoningModel(string $model): bool
    {
        return (bool) preg_match('#(gpt-oss|qwen3|(^|/)o\d|gpt-[5-9]|gemini-(2\.5|[3-9])|muse-spark|minimax|deepseek-r|glm-[45]\.[5-9]|glm-5|nemotron|openrouter/free)#i', $model);
    }

    /**
     * Request body for one Chat Completions call, with the token and reasoning parameters
     * each provider expects. Reasoning models get a low effort so the answer is not cut off.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    public function body(string $p, array $messages, int $maxTokens, ?string $model = null): array
    {
        $model ??= $this->model($p);
        $reasoning = self::isReasoningModel($model);
        $body = ['model' => $model, 'messages' => $messages];
        if ($p === 'openai') {
            // Current OpenAI models only accept max_completion_tokens, and reasoning models reject a custom temperature.
            $body['max_completion_tokens'] = $maxTokens;
            if ($reasoning) {
                $body['reasoning_effort'] = 'low';
            } else {
                $body['temperature'] = 0.3;
            }

            return $body;
        }
        $body['temperature'] = 0.3;
        $body['max_tokens'] = $maxTokens;
        if ($reasoning && in_array($p, ['groq', 'gemini'], true)) {
            $body['reasoning_effort'] = 'low';
        }
        if ($reasoning && $p === 'groq' && stripos($model, 'gpt-oss') !== false) {
            $body['include_reasoning'] = false;
        }
        if ($p === 'zhipu') {
            // GLM thinks by default; the answers here do not need it and it would eat the token limit.
            $body['thinking'] = ['type' => 'disabled'];
        }
        if ($p === 'minimax') {
            // Keeps the model's thinking out of the answer text.
            $body['reasoning_split'] = true;
        }
        if ($p === 'openrouter' && $reasoning) {
            $body['reasoning'] = ['effort' => 'low', 'exclude' => true];
        }

        return $body;
    }

    /** Readable error from a failed provider response. */
    private function errorFrom(string $p, Response $res, string $suffix = ''): RuntimeException
    {
        $err = $res->json('error.message') ?? $res->json('errors.0.message') ?? $res->json('0.error.message') ?? $res->json('message') ?? ('HTTP '.$res->status());

        return new RuntimeException($this->label($p).': '.mb_substr((string) (is_string($err) ? $err : json_encode($err)), 0, 200).$suffix);
    }

    /**
     * One provider call. Returns [text, tokens_in, tokens_out, latency_ms].
     * If a reasoning model spends the whole token limit thinking (empty answer, finish_reason
     * "length"), the call is retried once with a larger limit.
     *
     * @param  list<array{role: string, content: mixed}>  $messages
     * @param  string|null  $model  model to use instead of the provider's (e.g. its model for photos)
     */
    public function call(string $p, array $messages, int $maxTokens = 700, ?int $timeout = null, ?string $model = null): array
    {
        $t0 = hrtime(true);
        $limit = $maxTokens;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = $this->sendRotating($p, $this->body($p, $messages, $limit, $model), $timeout ?? ($limit > 6000 ? 180 : ($limit > 1000 ? 120 : 30)));
            $text = self::cleanText((string) $res->json('choices.0.message.content'));
            if ($text !== '') {
                return [$text, $res->json('usage.prompt_tokens'), $res->json('usage.completion_tokens'), (int) ((hrtime(true) - $t0) / 1e6)];
            }
            if ($res->json('choices.0.finish_reason') !== 'length' || $limit >= 4000) {
                break;
            }
            $limit = max(1024, $limit * 4);
        }
        $why = $res->json('choices.0.finish_reason') === 'length' ? ' (the model used all its tokens thinking; try a non-reasoning model)' : '';

        throw new RuntimeException($this->label($p).': empty reply'.$why);
    }

    /**
     * Tries providers in order until one gives a usable answer. Returns
     * [provider, model, text, tokens_in, tokens_out, latency_ms, attempts].
     *
     *  - Messages with photos only go to providers with a model that reads images (see visionModel()); the others
     *    are skipped instead of failing or guessing.
     *  - $accept (optional) checks the answer, e.g. "is it the JSON we asked for?". An unusable answer counts as a
     *    failure and the next provider writes it, so one weak model never ruins a report.
     *  - attempts lists every provider tried, with what happened, so staff can see who wrote it and why others did not.
     *
     * @param  list<array{role: string, content: mixed}>  $messages
     * @param  (callable(string): bool)|null  $accept
     * @return array{0: string, 1: string, 2: string, 3: ?int, 4: ?int, 5: int, 6: list<array{provider: string, model: string, ok: bool, error: ?string}>}
     *
     * @throws RuntimeException when no provider gave a usable answer
     */
    public function complete(array $messages, int $maxTokens = 700, ?callable $accept = null): array
    {
        $images = self::hasImages($messages);
        $attempts = [];
        $order = $this->order();
        foreach ($order as $p) {
            if ($this->secondsLeft() < 10) {
                $attempts[] = ['provider' => $p, 'model' => $images ? $this->visionModel($p) : $this->model($p), 'ok' => false, 'error' => 'not tried: out of time'];

                continue;
            }
            $model = $images ? $this->visionModel($p) : $this->model($p);
            if ($model === '') {
                $attempts[] = ['provider' => $p, 'model' => '', 'ok' => false, 'error' => 'no model that reads photos (set "Model for photos")'];

                continue;
            }
            try {
                [$text, $in, $out, $ms] = $this->call($p, $messages, $maxTokens, null, $model);
                if ($accept !== null && ! $accept($text)) {
                    throw new RuntimeException($this->label($p).': the answer was not in the expected format');
                }
                $attempts[] = ['provider' => $p, 'model' => $model, 'ok' => true, 'error' => null];

                return [$p, $model, $text, $in, $out, $ms, $attempts];
            } catch (Throwable $e) {
                $attempts[] = ['provider' => $p, 'model' => $model, 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
                report($e);
            }
        }
        if ($order === []) {
            throw new RuntimeException('No AI provider is ready: add a key and a model in Admin › AI, tick the provider and switch AI on.');
        }
        $errors = array_map(fn ($a) => $a['error'] && str_starts_with($a['error'], $this->label($a['provider'])) ? $a['error'] : $this->label($a['provider']).': '.$a['error'], $attempts);

        throw new RuntimeException(($images && collect($attempts)->every(fn ($a) => $a['model'] === '') ? 'No AI that reads photos is set up (Gemini, GPT-4o/4.1, Llama 4 or a vision model). ' : 'No AI provider answered. ').implode(' | ', $errors));
    }

    /**
     * One line for staff: who wrote it, and which chosen/earlier providers failed first.
     *
     * @param  list<array{provider: string, model: string, ok: bool, error: ?string}>  $attempts
     */
    public function describeAttempts(array $attempts): string
    {
        $failed = array_values(array_filter($attempts, fn ($a) => ! $a['ok']));
        $ok = collect($attempts)->firstWhere('ok', true);
        $line = $ok ? 'Written by '.$this->label($ok['provider']).' ('.$ok['model'].')' : 'Not written';
        if ($failed) {
            $line .= '. Tried first: '.collect($failed)->map(fn ($a) => $this->label($a['provider']).' — '.mb_substr(preg_replace('/^'.preg_quote($this->label($a['provider']), '/').':\s*/', '', (string) $a['error']), 0, 90))->implode('; ');
        }

        return $line.'.';
    }

    /**
     * Chat with function calling (OpenAI "tools" format, supported by every provider above).
     * Runs the tool loop on one provider; on an error it moves to the next provider and, as a
     * last resort, answers without tools. Returns [provider, model, text, tokens_in, tokens_out, latency_ms].
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  callable(string, array): array  $runTool  name, arguments → JSON-serialisable result
     */
    public function completeWithTools(array $messages, array $tools, callable $runTool, int $maxSteps = 6, int $budgetSeconds = self::CHAT_BUDGET_SECONDS): array
    {
        $errors = [];
        $deadline = microtime(true) + $budgetSeconds;
        foreach ($this->order() as $p) {
            $t0 = hrtime(true);
            $convo = $messages;
            $in = $out = 0;
            try {
                for ($step = 0; $step < $maxSteps; $step++) {
                    $left = (int) floor($deadline - microtime(true));
                    if ($left < 4) {
                        throw new RuntimeException($this->label($p).': out of time');
                    }
                    $body = $this->body($p, $convo, 1200);
                    if ($tools && $step < $maxSteps - 1) {
                        $body += ['tools' => $tools, 'tool_choice' => 'auto'];
                    }
                    $res = $this->sendRotating($p, $body, min(40, $left));
                    $in += (int) $res->json('usage.prompt_tokens');
                    $out += (int) $res->json('usage.completion_tokens');
                    $msg = (array) $res->json('choices.0.message');
                    $calls = $msg['tool_calls'] ?? [];
                    if (! $calls) {
                        $text = self::cleanText((string) ($msg['content'] ?? ''));
                        if ($text === '') {
                            throw new RuntimeException($this->label($p).': empty reply');
                        }

                        return [$p, $this->model($p), $text, $in, $out, (int) ((hrtime(true) - $t0) / 1e6)];
                    }
                    $convo[] = ['role' => 'assistant', 'content' => $msg['content'] ?? null, 'tool_calls' => $calls];
                    foreach (array_slice($calls, 0, 4) as $call) {
                        $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                        try {
                            $result = $runTool((string) ($call['function']['name'] ?? ''), is_array($args) ? $args : []);
                        } catch (ValidationException $e) {
                            $result = ['error' => mb_substr((string) collect($e->errors())->flatten()->first(), 0, 300)];
                        } catch (Throwable $e) {
                            // Internal details (SQL, gateway errors) never go to the model, which could repeat them.
                            report($e);
                            $result = ['error' => 'This lookup failed. Offer the office phone or try again.'];
                        }
                        $convo[] = ['role' => 'tool', 'tool_call_id' => (string) ($call['id'] ?? ''), 'name' => (string) ($call['function']['name'] ?? ''),
                            'content' => mb_substr((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 12000)];
                    }
                }
                throw new RuntimeException($this->label($p).': too many tool steps');
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                report($e);
            }
        }
        $left = (int) floor($deadline - microtime(true));
        if ($errors && $this->order() !== [] && $left >= 8) {
            $plain = array_values(array_filter($messages, fn ($m) => in_array($m['role'], ['system', 'user', 'assistant'], true) && is_string($m['content'] ?? null)));
            foreach ($this->order() as $p) {
                try {
                    [$text, $in, $out, $ms] = $this->call($p, $plain, 900, min(25, max(5, (int) floor($deadline - microtime(true)))));

                    return [$p, $this->model($p), $text, $in, $out, $ms];
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                    report($e);
                }
                if ($deadline - microtime(true) < 6) {
                    break;
                }
            }
        }
        throw new RuntimeException('No AI provider answered. '.implode(' | ', $errors));
    }

    /**
     * Model ids the provider offers to this key (GET {base}/models), for the model boxes in the admin. Cached for
     * 10 minutes. Empty when the provider does not list models.
     *
     * @return list<string>
     */
    public function listModels(string $p): array
    {
        $keys = $this->keys($p);
        if ($keys === [] || ! isset($this->providers()[$p])) {
            return [];
        }

        return Cache::remember('ai.models.'.$p.'.'.substr(hash('sha256', $keys[0]), 0, 12), 600, function () use ($p, $keys) {
            try {
                $url = substr($this->url($p), 0, -strlen('/chat/completions')).'/models';
                $res = Http::withToken($keys[0])->acceptJson()->timeout(15)->connectTimeout(5)->withOptions($this->httpOptions($p))->get($url);
                if (! $res->successful()) {
                    return [];
                }
                $rows = $res->json('data') ?? $res->json('models') ?? $res->json('result') ?? [];

                return collect(is_array($rows) ? $rows : [])->map(fn ($m) => is_array($m) ? (string) ($m['id'] ?? $m['name'] ?? '') : (string) $m)
                    ->map(fn ($id) => preg_replace('#^models/#', '', $id))->filter(fn ($id) => $id !== '' && preg_match(self::MODEL_PATTERN, $id))
                    ->unique()->sort()->values()->take(400)->all();
            } catch (Throwable $e) {
                report($e);

                return [];
            }
        });
    }

    /**
     * Health check of every provider with a key, all at once (Admin › AI › "Test all"). Each one is asked for a
     * one-word answer with its first ready key. Results are kept for a day for the admin page.
     *
     * @return array<string, array{ok: bool, ms: int, model: string, message: string, at: string}>
     */
    public function testAll(): array
    {
        $ids = array_values(array_filter(array_keys($this->providers()), fn ($p) => $this->configured($p)));
        $prepared = [];
        foreach ($ids as $p) {
            try {
                $prepared[$p] = ['url' => $this->url($p), 'options' => $this->httpOptions($p), 'key' => ($this->readyKeys($p) ?: $this->keys($p))[0],
                    'body' => $this->body($p, [['role' => 'user', 'content' => 'Reply with the single word OK.']], 300)];
            } catch (Throwable $e) {
                $prepared[$p] = ['error' => $e->getMessage()];
            }
        }
        $started = hrtime(true);
        $responses = Http::pool(function ($pool) use ($prepared) {
            $out = [];
            foreach ($prepared as $p => $r) {
                if (! isset($r['error'])) {
                    $req = $pool->as($p)->withToken($r['key'])->acceptJson()->timeout(30)->connectTimeout(5)->withOptions($r['options']);
                    if ($p === 'openrouter') {
                        $req = $req->withHeaders(['HTTP-Referer' => (string) config('app.url'), 'X-Title' => (string) config('app.name')]);
                    }
                    $out[] = $req->post($r['url'], $r['body']);
                }
            }

            return $out;
        });
        $ms = (int) ((hrtime(true) - $started) / 1e6);
        $results = [];
        foreach ($prepared as $p => $r) {
            $model = (string) ($r['body']['model'] ?? $this->model($p));
            $res = $responses[$p] ?? null;
            if (isset($r['error'])) {
                $results[$p] = ['ok' => false, 'ms' => 0, 'model' => $model, 'message' => mb_substr($r['error'], 0, 200)];
            } elseif (! $res instanceof Response) {
                $results[$p] = ['ok' => false, 'ms' => $ms, 'model' => $model, 'message' => $res instanceof Throwable ? mb_substr($res->getMessage(), 0, 200) : 'No answer'];
            } elseif ($res->successful() && self::cleanText((string) $res->json('choices.0.message.content')) !== '') {
                $results[$p] = ['ok' => true, 'ms' => (int) (($res->handlerStats()['total_time'] ?? 0) * 1000) ?: $ms, 'model' => $model, 'message' => mb_substr(self::cleanText((string) $res->json('choices.0.message.content')), 0, 40)];
            } else {
                $results[$p] = ['ok' => false, 'ms' => (int) (($res->handlerStats()['total_time'] ?? 0) * 1000), 'model' => $model,
                    'message' => $res->successful() ? 'Empty answer (reasoning model out of tokens?)' : 'HTTP '.$res->status().': '.mb_substr((string) ($res->json('error.message') ?? $res->json('message') ?? $res->body()), 0, 180)];
                if (! $res->successful() && ($wait = self::limitSeconds($res)) !== null) {
                    $this->coolDown($p, $r['key'], $wait);
                }
            }
            AiUsage::record($p, $model, 'test', $results[$p]['ok'] ? 'ok' : 'error', $res instanceof Response ? (int) $res->json('usage.prompt_tokens') : null,
                $res instanceof Response ? (int) $res->json('usage.completion_tokens') : null, $results[$p]['ms'], $results[$p]['ok'] ? null : $results[$p]['message']);
            $results[$p]['at'] = now()->toIso8601String();
        }
        Cache::put('ai.test_results', $results + (array) Cache::get('ai.test_results', []), now()->addDay());

        return $results;
    }

    /** @return array<string, array{ok: bool, ms: int, model: string, message: string, at: string}> last "Test" / "Test all" result per provider */
    public static function lastTests(): array
    {
        return (array) Cache::get('ai.test_results', []);
    }

    /** Remembers one provider's test result for the admin page. */
    public static function rememberTest(string $p, bool $ok, int $ms, string $model, string $message): void
    {
        Cache::put('ai.test_results', [$p => ['ok' => $ok, 'ms' => $ms, 'model' => $model, 'message' => mb_substr($message, 0, 200), 'at' => now()->toIso8601String()]] + self::lastTests(), now()->addDay());
    }

    /**
     * Searches the internet through whichever provider offers it: Gemini (Google Search
     * grounding), OpenAI (web search tool) or Groq (compound model with web search).
     * Returns ['answer' => text, 'sources' => [[title, url]...]] or null when none is set up.
     */
    public function webSearch(string $query): ?array
    {
        if (! $this->settings->get('ai.web_search', true)) {
            return null;
        }
        $query = mb_substr(trim($query), 0, 300);
        foreach (['gemini', 'openai', 'groq'] as $p) {
            $keys = $this->readyKeys($p) ?: $this->keys($p);
            if (! $this->settings->get("ai.$p.enabled") || $keys === []) {
                continue;
            }
            try {
                $key = $keys[0];
                if ($p === 'gemini') {
                    $res = Http::withHeaders(['x-goog-api-key' => $key])->acceptJson()->timeout(20)
                        ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($this->model('gemini')).':generateContent', [
                            'contents' => [['role' => 'user', 'parts' => [['text' => $query]]]], 'tools' => [['google_search' => (object) []]],
                        ]);
                    $text = collect($res->json('candidates.0.content.parts') ?? [])->pluck('text')->implode('');
                    $sources = collect($res->json('candidates.0.groundingMetadata.groundingChunks') ?? [])->map(fn ($c) => [$c['web']['title'] ?? '', $c['web']['uri'] ?? ''])->take(5)->all();
                } elseif ($p === 'openai') {
                    $res = Http::withToken($key)->acceptJson()->timeout(20)->post('https://api.openai.com/v1/responses', [
                        'model' => $this->model('openai'), 'input' => $query, 'tools' => [['type' => 'web_search']],
                    ]);
                    $text = (string) ($res->json('output_text') ?? collect($res->json('output') ?? [])->where('type', 'message')->flatMap(fn ($m) => $m['content'] ?? [])->pluck('text')->implode(''));
                    $sources = collect($res->json('output') ?? [])->where('type', 'message')->flatMap(fn ($m) => $m['content'] ?? [])
                        ->flatMap(fn ($c) => $c['annotations'] ?? [])->map(fn ($a) => [$a['title'] ?? '', $a['url'] ?? ''])->filter(fn ($s) => $s[1])->unique(1)->take(5)->values()->all();
                } else {
                    $res = Http::withToken($key)->acceptJson()->timeout(20)->post('https://api.groq.com/openai/v1/chat/completions', [
                        'model' => 'groq/compound', 'messages' => [['role' => 'user', 'content' => $query]],
                    ]);
                    $text = (string) $res->json('choices.0.message.content');
                    $sources = [];
                }
                if ($res->successful() && trim($text) !== '') {
                    return ['answer' => mb_substr(trim($text), 0, 4000), 'sources' => array_values(array_filter($sources, fn ($s) => str_starts_with((string) $s[1], 'https://')))];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return null;
    }
}
