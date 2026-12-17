<?php

namespace App\Domain\Assistant;

use App\Support\Net\SafeHost;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
 */
class AiProviders
{
    public const PROVIDERS = [
        'groq' => ['label' => 'Groq', 'base' => 'https://api.groq.com/openai/v1', 'model' => 'openai/gpt-oss-120b', 'free' => true, 'keys' => 'console.groq.com › API Keys (free, no card)'],
        'gemini' => ['label' => 'Google Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'model' => 'gemini-3.8-flash', 'free' => true, 'keys' => 'aistudio.google.com › Get API key (free tier)'],
        'zhipu' => ['label' => 'Z.ai GLM (Zhipu)', 'base' => 'https://api.z.ai/api/paas/v4', 'model' => 'glm-4.7-flash', 'free' => true, 'keys' => 'z.ai › API Keys. GLM-4.7-Flash and GLM-4.5-Flash are free; GLM-5.x models are paid (or free on OpenRouter)'],
        'openrouter' => ['label' => 'OpenRouter (free models)', 'base' => 'https://openrouter.ai/api/v1', 'model' => 'openrouter/free', 'free' => true, 'keys' => 'openrouter.ai › Keys. "openrouter/free" picks any free model; or enter one, e.g. a GLM or MiniMax model id ending in :free'],
        'minimax' => ['label' => 'MiniMax', 'base' => 'https://api.minimax.io/v1', 'model' => 'MiniMax-M3', 'free' => true, 'keys' => 'platform.minimax.io › API Keys (free credits for new accounts)'],
        'mistral' => ['label' => 'Mistral', 'base' => 'https://api.mistral.ai/v1', 'model' => 'mistral-small-latest', 'free' => true, 'keys' => 'console.mistral.ai › API Keys (free "Experiment" plan)'],
        'nvidia' => ['label' => 'NVIDIA NIM', 'base' => 'https://integrate.api.nvidia.com/v1', 'model' => 'meta/llama-3.3-70b-instruct', 'free' => true, 'keys' => 'build.nvidia.com › Get API key (free developer access)'],
        'github' => ['label' => 'GitHub Models', 'base' => 'https://models.github.ai/inference', 'model' => 'openai/gpt-4.1-mini', 'free' => true, 'keys' => 'github.com › Settings › Developer settings › Fine-grained token with "Models" read permission (free, rate limited)'],
        'cloudflare' => ['label' => 'Cloudflare Workers AI', 'base' => 'https://api.cloudflare.com/client/v4/accounts/{account}/ai/v1', 'model' => '@cf/openai/gpt-oss-120b', 'free' => true, 'keys' => 'dash.cloudflare.com › AI › Workers AI › Use REST API (token with Workers AI permission) + Account ID (free daily allowance)'],
        'sambanova' => ['label' => 'SambaNova', 'base' => 'https://api.sambanova.ai/v1', 'model' => 'Meta-Llama-3.3-70B-Instruct', 'free' => true, 'keys' => 'cloud.sambanova.ai › API Keys'],
        'huggingface' => ['label' => 'Hugging Face', 'base' => 'https://router.huggingface.co/v1', 'model' => 'openai/gpt-oss-120b', 'free' => true, 'keys' => 'huggingface.co › Settings › Access Tokens (token with "Inference Providers" permission)'],
        'cohere' => ['label' => 'Cohere', 'base' => 'https://api.cohere.ai/compatibility/v1', 'model' => 'command-a-03-2025', 'free' => true, 'keys' => 'dashboard.cohere.com › API Keys (free trial key)'],
        'cerebras' => ['label' => 'Cerebras', 'base' => 'https://api.cerebras.ai/v1', 'model' => 'gpt-oss-120b', 'free' => false, 'keys' => 'cloud.cerebras.ai › API Keys (trial credit, then paid)'],
        'openai' => ['label' => 'OpenAI', 'base' => 'https://api.openai.com/v1', 'model' => '', 'free' => false, 'keys' => 'platform.openai.com › API keys (paid). Enter a current model id from platform.openai.com/docs/models'],
    ];

    /** Fallback order used until the owner saves one. Free providers first. */
    public const DEFAULT_ORDER = 'groq,gemini,zhipu,openrouter,minimax,mistral,nvidia,github,cloudflare,sambanova,huggingface,cohere,cerebras,openai';

    /** Total time one assistant chat may spend on AI calls. Kept well below the app's 90 s wait. */
    public const CHAT_BUDGET_SECONDS = 55;

    /** Longest cool-down for a key that hit its limit (daily quotas reset at most a day later). */
    private const MAX_COOLDOWN_SECONDS = 6 * 3600;

    /** What the calls are for (usage log): chat, report, whatsapp, rashifal, translate, general… */
    private string $purpose = 'general';

    public function __construct(private SettingsRepository $settings) {}

    /** Same providers, with the purpose shown in the usage log. */
    /** Jobs the owner can give their own AI (Admin › AI assistant › "Which AI for which job"). */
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

    /** Provider tried first (null = the normal order) and an optional model for it. */
    private ?string $preferred = null;

    private ?string $preferredModel = null;

    /** True once a provider was chosen for these calls (by the job's setting or by prefer()). */
    private bool $routed = false;

    /** Applies the owner's choice for the current job once (callers that never set a purpose use "general"). */
    private function route(): void
    {
        if (! $this->routed) {
            $this->routed = true;
            $p = (string) $this->settings->get('ai.route.'.$this->purpose);
            $this->preferred = $p !== '' && isset($this->providers()[$p]) ? $p : null;
            $this->preferredModel = $this->preferred ? (((string) $this->settings->get('ai.route.'.$this->purpose.'.model')) ?: null) : null;
        }
    }

    public function withPurpose(string $purpose): static
    {
        $c = clone $this;
        $c->purpose = preg_replace('/[^a-z_]/', '', strtolower($purpose)) ?: 'general';
        if (! $this->routed || $this->preferred === null) {
            $c->routed = false;   // the owner's choice for this job, unless the caller already chose one
        }

        return $c;
    }

    /**
     * Use this provider first (and optionally this model on it). The others stay as automatic fallbacks, so a
     * limit or an outage never stops the work. Null or an unknown provider = the normal order.
     */
    public function prefer(?string $provider, ?string $model = null): static
    {
        $c = clone $this;
        $c->preferred = $provider !== null && $provider !== '' && isset($this->providers()[$provider]) ? $provider : null;
        $c->preferredModel = $c->preferred && $model !== null && preg_match('/^[A-Za-z0-9@\/._:\-]{1,100}$/', $model) ? $model : null;
        $c->routed = $c->preferred !== null;   // an explicit choice wins; "automatic" still follows the job setting

        return $c;
    }

    public function preferred(): ?string
    {
        $this->route();

        return $this->preferred;
    }

    /** @return array<string, string> enabled and complete providers, id => label (for "use this AI" menus) */
    public function choices(): array
    {
        return collect($this->enabledOrder())->mapWithKeys(fn ($p) => [$p => $this->label($p).' · '.$this->model($p)])->all();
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

    public function model(string $p): string
    {
        $this->route();
        if ($p === $this->preferred && $this->preferredModel) {
            return $this->preferredModel;
        }

        return (string) ($this->settings->get("ai.$p.model") ?: ($this->providers()[$p]['model'] ?? ''));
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
     * Providers to try, in order. Providers whose every key is cooling down after a limit move to
     * the end, so the next free provider answers first but nothing is ever dropped completely.
     */
    public function order(): array
    {
        $this->route();
        $all = array_values(array_filter($this->enabledOrder(), fn ($p) => ! $this->overDailyLimit($p)));
        $ready = array_values(array_filter($all, fn ($p) => $this->readyKeys($p) !== []));
        $first = $this->preferred && in_array($this->preferred, $all, true) ? [$this->preferred] : [];

        return array_values(array_unique(array_merge($first, $ready, $all)));
    }

    public function available(): bool
    {
        return (bool) $this->settings->get('ai.enabled') && $this->enabledOrder() !== [];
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
            // Admin-entered address: https only and never a private network (checked again here against DNS changes).
            $host = (string) parse_url($base, PHP_URL_HOST);
            if (! str_starts_with($base, 'https://') || ($err = Cache::remember('ai.safehost.'.md5($host), 600, fn () => SafeHost::check($host) ?? '')) !== '') {
                throw new RuntimeException($this->label($p).': address not allowed'.(isset($err) && $err ? ' ('.$err.')' : ''));
            }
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

    /** One HTTP request to a provider with one key. */
    private function send(string $p, string $key, array $body, int $timeout): Response
    {
        $req = Http::withToken($key)->acceptJson()->timeout($timeout)->connectTimeout(5);
        if ($p === 'openrouter') {
            $req = $req->withHeaders(['HTTP-Referer' => (string) config('app.url'), 'X-Title' => (string) config('app.name')]);
        }

        return $req->post($this->url($p), $body);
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
    public function body(string $p, array $messages, int $maxTokens): array
    {
        $model = $this->model($p);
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
     * @param  list<array{role: string, content: string}>  $messages
     */
    public function call(string $p, array $messages, int $maxTokens = 700, ?int $timeout = null): array
    {
        $t0 = hrtime(true);
        $limit = $maxTokens;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = $this->sendRotating($p, $this->body($p, $messages, $limit), $timeout ?? ($limit > 1000 ? 120 : 30));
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
     * Tries providers in order. Returns [provider, model, text, tokens_in, tokens_out, latency_ms].
     *
     * @param  list<array{role: string, content: string}>  $messages
     */
    public function complete(array $messages, int $maxTokens = 700): array
    {
        $errors = [];
        foreach ($this->order() as $p) {
            try {
                [$text, $in, $out, $ms] = $this->call($p, $messages, $maxTokens);

                return [$p, $this->model($p), $text, $in, $out, $ms];
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                report($e);
            }
        }
        throw new RuntimeException('No AI provider answered. '.implode(' | ', $errors));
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
                        } catch (Throwable $e) {
                            $result = ['error' => mb_substr($e->getMessage(), 0, 300)];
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
