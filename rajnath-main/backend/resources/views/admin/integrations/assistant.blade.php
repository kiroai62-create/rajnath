<x-layouts.admin title="AI assistant">
    <p class="max-w-3xl text-sm text-ink-600">The assistant answers questions about your services, prices, booking and policies, using only your catalogue, FAQs and the notes below. It hands customers over to your team when it is unsure. Keys are stored encrypted. Automatic rotation: when a key reaches its free limit (or a provider is down) it rests until the limit resets, and the next key or the next provider in your order answers instead. Put several free keys of one provider on separate lines to rotate between them too.</p>
    <p class="mt-2 text-sm">Status:
        @if ($enabled && $active)<span class="badge-success">On · {{ collect($active)->map(fn ($p) => $providers[$p]['label'])->implode(' → ') }}</span>
        @else<span class="badge-danger">Off (visitors get answers from the website guide)</span>@endif
    </p>
    @php $cooling = collect($status)->filter(fn ($s) => $s['cooling_until']); @endphp
    @if ($cooling->isNotEmpty())
        <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
            <span class="text-ink-600">Resting after a limit:</span>
            @foreach ($cooling as $k => $st)
                <span class="badge-ink">{{ $providers[$k]['label'] }}: {{ $st['ready'] }}/{{ $st['keys'] }} keys ready · until {{ \Illuminate\Support\Carbon::parse($st['cooling_until'])->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('H:i') }}</span>
            @endforeach
            @if ($canConfigure)<form method="POST" action="{{ route('admin.assistant.cooldowns') }}">@csrf<button class="btn-outline">Retry all now</button></form>@endif
        </div>
    @endif
    <div class="card mt-4 max-w-3xl border-gold-200 bg-gold-50 p-4 text-sm text-ink-800">
        <p class="font-semibold">How to switch on live AI in 2 minutes</p>
        <ol class="mt-2 list-decimal space-y-1 pl-5">
            <li>Get free keys: <a href="https://console.groq.com/keys" rel="noopener" target="_blank">Groq</a>, <a href="https://aistudio.google.com/app/apikey" rel="noopener" target="_blank">Google Gemini</a> (also gives Google Search), <a href="https://z.ai/manage-apikey/apikey-list" rel="noopener" target="_blank">Z.ai GLM</a>, <a href="https://openrouter.ai/keys" rel="noopener" target="_blank">OpenRouter</a>, <a href="https://platform.minimax.io" rel="noopener" target="_blank">MiniMax</a>, <a href="https://console.mistral.ai/api-keys" rel="noopener" target="_blank">Mistral</a>, <a href="https://build.nvidia.com" rel="noopener" target="_blank">NVIDIA</a>. The more you add, the less often a limit is felt: reports, rashifal, translations and WhatsApp replies all share these keys.</li>
            <li>Paste it in the provider box below, tick that provider and "Assistant switched on", then Save.</li>
            <li>Press "Test". From then on the chat answers with AI, and Rashifal for today, the week, month and year is rewritten with AI automatically.</li>
        </ol>
        <p class="mt-2 text-xs text-ink-600">Without a key the chat still answers from your website (services, prices, Panchang, Rashifal, FAQs, contact), and Rashifal is written by the built-in engine from the real planetary positions.</p>
    </div>

    @if ($canConfigure)
        <form method="POST" action="{{ route('admin.assistant.save') }}" class="card mt-6 space-y-5 p-5 sm:p-6" aria-labelledby="ai-h">
            @csrf @method('PUT')
            <h2 id="ai-h" class="text-lg">Providers</h2>
            <label class="flex items-center gap-2 text-sm"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" class="size-4 accent-ink-900" @checked($enabled)> Assistant switched on (website and app)</label>
                @foreach ([['web_search', 'ai.web_search', 'Allow the assistant to search the internet (Gemini Google Search, OpenAI web search or Groq compound — whichever key is active)'], ['rashifal_enabled', 'ai.rashifal.enabled', 'Write Rashifal automatically every day, week, month and year from the real planetary transits'], ['rashifal_autopublish', 'ai.rashifal.autopublish', 'Publish AI Rashifal at once (untick to keep them as drafts for a publisher)'], ['reports_enabled', 'ai.reports.enabled', 'Write the first draft of every booked report with AI as soon as the customer\'s details arrive (the team reviews and approves before the customer sees it)'], ['whatsapp_bot', 'whatsapp.bot.enabled', 'Answer WhatsApp messages with AI (Admin › WhatsApp)']] as [$n, $k, $l])
                    <input type="hidden" name="{{ $n }}" value="0">
                    <label class="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" name="{{ $n }}" value="1" class="size-4 accent-ink-900" @checked(app(\App\Support\Settings\SettingsRepository::class)->get($k, true))> {{ $l }}</label>
                @endforeach
            @error('provider')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <div class="grid gap-5 lg:grid-cols-2">
                @foreach ($providers as $k => $p)
                    <fieldset class="rounded-2xl border border-ink-200 p-4">
                        <legend class="px-1 text-sm font-semibold">{{ $p['label'] }} @if ($p['free'])<span class="badge-ink ml-1">free tier</span>@endif @if ($p['configured'])<span class="badge-success ml-1">ready · {{ $status[$k]['keys'] }} {{ $status[$k]['keys'] === 1 ? 'key' : 'keys' }}</span>@endif</legend>
                        <label class="flex items-center gap-2 text-sm"><input type="hidden" name="{{ $k }}_enabled" value="0"><input type="checkbox" name="{{ $k }}_enabled" value="1" class="size-4 accent-ink-900" @checked($p['enabled'])> Use {{ $p['label'] }}</label>
                        <div class="mt-3 grid gap-4 sm:grid-cols-2">
                            <div>
                                <label for="f-{{ $k }}_key" class="field-label">API key(s)</label>
                                <textarea id="f-{{ $k }}_key" name="{{ $k }}_key" rows="2" maxlength="3000" autocomplete="off" spellcheck="false" class="input font-mono text-xs" placeholder="{{ $p['key_masked'] ? 'Saved: '.$p['key_masked'] : 'Paste key' }}"></textarea>
                                <p class="mt-1 text-xs text-ink-600">One key per line to rotate. Leave blank to keep the saved keys. @if ($p['key_masked'])<label class="ml-1 inline-flex items-center gap-1"><input type="checkbox" name="{{ $k }}_clear" value="1" class="size-3"> remove saved keys</label>@endif</p>
                                @error($k.'_key')<p class="field-error">{{ $message }}</p>@enderror
                            </div>
                            <x-field :name="$k.'_model'" label="Model" :value="$p['current_model']" :hint="$p['model'] ? 'Default: '.$p['model'] : 'Required'" />
                            <x-field :name="$k.'_daily_tokens'" label="Daily token limit" type="number" min="0" :value="$p['daily_tokens'] ?: ''" :hint="'0 or empty = no limit. Today: '.number_format($status[$k]['tokens_today']).' tokens'.($status[$k]['over_limit'] ? ' — limit reached, resting until midnight' : '')" />
                            @if ($k === 'cloudflare')
                                <x-field name="cloudflare_account_id" label="Cloudflare account ID" :value="$cfAccount" />
                            @endif
                        </div>
                        <p class="mt-2 text-xs text-ink-600">{{ ! empty($p['custom']) ? 'Address: '.$p['base'] : 'Where to get it: '.$p['keys'] }}</p>
                    </fieldset>
                @endforeach
            </div>
            <fieldset class="rounded-2xl border border-ink-200 p-4">
                <legend class="px-1 text-sm font-semibold">Which AI for which job</legend>
                <p class="text-xs text-ink-600">Choose the AI that writes each kind of work (any provider above, Cloudflare, or your own platform). It is tried first; if it fails or reaches a limit the order below takes over. "Automatic" uses the order. The model box is optional (e.g. a vision model for palmistry).</p>
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    @foreach ($jobs as $job => $label)
                        <div class="grid grid-cols-[1fr_9rem] items-end gap-2">
                            <x-select :name="'route['.$job.']'" :label="$label" :value="$routes[$job]['provider']" :options="['' => 'Automatic (order below)'] + collect($providers)->map(fn ($p) => $p['label'])->all()" />
                            <x-field :name="'route_model['.$job.']'" :id="'rm-'.$job" label="Model (optional)" :value="$routes[$job]['model']" />
                        </div>
                    @endforeach
                </div>
            </fieldset>
            <fieldset>
                <legend class="field-label">Order to try (first is used; the next ones take over automatically when a limit is reached)</legend>
                <div class="mt-2 grid gap-3 sm:grid-cols-4">
                    @php
                        $ord = array_values(array_filter(explode(',', $order), fn ($p) => isset($providers[$p])));
                        $ord = array_values(array_unique(array_merge($ord, array_keys($providers))));
                    @endphp
                    @for ($i = 0; $i < count($providers); $i++)
                        <x-select :name="'order['.$i.']'" :label="($i + 1).'.'" :options="collect($providers)->map(fn ($p) => $p['label'])->all()" :value="$ord[$i]" />
                    @endfor
                </div>
            </fieldset>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-field name="daily_user" label="Questions per signed-in customer per day" type="number" :value="$limits['user']" hint="Customers must sign in with a verified OTP to use the assistant." />
                <x-field name="report_words" label="Report detail: words per section" type="number" min="300" max="1500" step="50" :value="$reportWords" hint="300–1500. 700 gives a detailed report; 1000+ a very detailed one (more AI tokens)." />
            </div>
            <button class="btn-primary">Save AI settings</button>
        </form>
        <section class="card mt-6 p-5 sm:p-6" aria-labelledby="custom-h">
            <h2 id="custom-h" class="text-lg">Add any OpenAI-compatible platform</h2>
            <p class="mt-1 max-w-3xl text-sm text-ink-600">freellmapi, LiteLLM, OpenRouter-style gateways, Together, Fireworks, DeepInfra, a self-hosted server… anything that answers <code>POST {base URL}/chat/completions</code> with a Bearer key. It joins the order above: when one fails or reaches its limit, the next one answers automatically. HTTPS only; private network addresses are refused.</p>
            <form method="POST" action="{{ route('admin.assistant.custom.add') }}" class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-5">
                @csrf
                <x-field name="label" label="Name" placeholder="freellmapi" />
                <x-field name="base" label="Base URL" placeholder="https://your-gateway.example.com/v1" />
                <x-field name="model" label="Model" placeholder="gpt-4o-mini" />
                <div><label for="f-ckey" class="field-label">API key(s)</label><textarea id="f-ckey" name="key" rows="1" maxlength="3000" autocomplete="off" class="input font-mono text-xs"></textarea>@error('key')<p class="field-error">{{ $message }}</p>@enderror</div>
                <x-field name="daily_tokens" label="Daily token limit" type="number" min="0" hint="0 = no limit" />
                <div class="md:col-span-2 xl:col-span-5"><button class="btn-primary">Add platform</button></div>
            </form>
            @php $customs = collect($providers)->filter(fn ($p) => ! empty($p['custom'])); @endphp
            @if ($customs->isNotEmpty())
                <ul class="mt-4 divide-y divide-ink-200/60 text-sm">
                    @foreach ($customs as $id => $c)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2"><span><strong>{{ $c['label'] }}</strong> · {{ $c['base'] }} · {{ $c['current_model'] }}</span>
                            <form method="POST" action="{{ route('admin.assistant.custom.delete', $id) }}" onsubmit="return confirm('Remove this platform and its keys?')">@csrf @method('DELETE')<button class="btn-ghost px-2 text-xs text-danger-700">Remove</button></form></li>
                    @endforeach
                </ul>
            @endif
        </section>
        <section class="card mt-6 p-5" aria-labelledby="test-h">
            <h2 id="test-h" class="text-base">Test a provider</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($providers as $k => $p)
                    <form method="POST" action="{{ route('admin.assistant.test') }}">@csrf<input type="hidden" name="provider" value="{{ $k }}"><button class="btn-outline" @disabled(! $p['configured'])>Test {{ $p['label'] }}</button></form>
                @endforeach
            </div>
        </section>
    @endif

    <section class="card mt-6 min-w-0 p-5" aria-labelledby="usage-h">
        <h2 id="usage-h" class="text-lg">Usage</h2>
        <div class="table-wrap mt-3" role="region" aria-label="AI usage by provider" tabindex="0"><table class="table">
            <thead><tr><th scope="col">Provider</th><th scope="col" class="text-right">Calls today</th><th scope="col" class="text-right">Failed today</th><th scope="col" class="text-right">Tokens today</th><th scope="col" class="text-right">Daily limit</th><th scope="col" class="text-right">Calls, 7 days</th><th scope="col" class="text-right">Tokens, 7 days</th></tr></thead>
            <tbody>
            @forelse (collect($usageWeek)->keys()->merge(array_keys($usageToday))->unique() as $k)
                @php $t = $usageToday[$k] ?? null; $w = $usageWeek[$k] ?? null; @endphp
                <tr><td>{{ $providers[$k]['label'] ?? $k }}</td>
                    <td class="text-right tabular-nums">{{ number_format((int) ($t->calls ?? 0)) }}</td><td class="text-right tabular-nums">{{ number_format((int) ($t->failures ?? 0)) }}</td>
                    <td class="text-right tabular-nums">{{ number_format((int) ($t->tokens_in ?? 0) + (int) ($t->tokens_out ?? 0)) }}</td>
                    <td class="text-right tabular-nums">{{ ($status[$k]['daily_limit'] ?? 0) ? number_format($status[$k]['daily_limit']) : '—' }}</td>
                    <td class="text-right tabular-nums">{{ number_format((int) ($w->calls ?? 0)) }}</td><td class="text-right tabular-nums">{{ number_format((int) ($w->tokens_in ?? 0) + (int) ($w->tokens_out ?? 0)) }}</td></tr>
            @empty
                <tr><td colspan="7" class="py-6 text-center text-ink-600">No AI calls yet.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <details class="mt-4">
            <summary class="cursor-pointer text-sm font-medium">Last 40 AI calls</summary>
            <div class="table-wrap mt-3" role="region" aria-label="AI call log" tabindex="0"><table class="table text-xs">
                <thead><tr><th scope="col">When (IST)</th><th scope="col">Provider · model</th><th scope="col">For</th><th scope="col">Result</th><th scope="col" class="text-right">Tokens</th><th scope="col" class="text-right">Time</th></tr></thead>
                <tbody>
                @foreach ($callLog as $c)
                    <tr><td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($c->created_at)->tz('Asia/Kolkata')->format('d M, g:i:s A') }}</td>
                        <td>{{ $providers[$c->provider]['label'] ?? $c->provider }} · {{ $c->model }}</td><td>{{ $c->purpose }}</td>
                        <td>@if ($c->status === 'ok')<span class="badge-success">ok</span>@elseif ($c->status === 'limit')<span class="badge-gold" title="{{ $c->error }}">limit</span>@else<span class="badge-danger" title="{{ $c->error }}">error</span>@endif</td>
                        <td class="text-right tabular-nums">{{ $c->tokens_in !== null ? number_format($c->tokens_in + $c->tokens_out) : '—' }}</td><td class="text-right tabular-nums">{{ $c->latency_ms ? round($c->latency_ms / 1000, 1).'s' : '—' }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="mt-2 text-xs text-ink-600">The log keeps 30 days. Questions and answers are not stored here, only the numbers.</p>
        </details>
    </section>

    <div class="mt-6 grid gap-6 xl:grid-cols-2">
        <section class="card min-w-0 p-5" aria-labelledby="kn-h">
            <h2 id="kn-h" class="text-lg">Knowledge notes</h2>
            <p class="text-sm text-ink-600">Facts the assistant may use: office timings, how puja is performed, language options, delivery areas… Do not add customer data.</p>
            <form method="POST" action="{{ route('admin.assistant.knowledge') }}" class="mt-4 space-y-3">
                @csrf
                <x-field name="title" label="Title" />
                <div><label for="f-body" class="field-label">Text</label><textarea id="f-body" name="body" rows="4" maxlength="4000" class="input"></textarea>@error('body')<p class="field-error">{{ $message }}</p>@enderror</div>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" class="size-4 accent-ink-900" checked> Use this note</label>
                <button class="btn-primary">Add note</button>
            </form>
            <ul class="mt-5 divide-y divide-ink-200/60">
                @foreach ($knowledge as $k)
                    <li class="py-3">
                        <details>
                            <summary class="cursor-pointer font-medium">{{ $k->title }} @unless ($k->active)<span class="badge-ink">off</span>@endunless</summary>
                            <form method="POST" action="{{ route('admin.assistant.knowledge') }}" class="mt-3 space-y-3">
                                @csrf <input type="hidden" name="id" value="{{ $k->id }}">
                                <x-field name="title" :id="'kt-'.$k->id" label="Title" :value="$k->title" />
                                <div><label for="kb-{{ $k->id }}" class="field-label">Text</label><textarea id="kb-{{ $k->id }}" name="body" rows="4" maxlength="4000" class="input">{{ $k->body }}</textarea></div>
                                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" class="size-4 accent-ink-900" @checked($k->active)> Use this note</label>
                                <button class="btn-outline">Save</button>
                            </form>
                        </details>
                    </li>
                @endforeach
            </ul>
        </section>
        <section class="card min-w-0 p-5" aria-labelledby="cv-h">
            <h2 id="cv-h" class="text-lg">Recent conversations</h2>
            <p class="text-sm text-ink-600">Ones that asked for a person (or mentioned self-harm) are listed first. Conversations are deleted after 90 days.</p>
            <ul class="mt-3 divide-y divide-ink-200/60 text-sm">
                @forelse ($conversations as $c)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a href="{{ route('admin.assistant.conversation', $c->ref) }}">{{ $c->customer ?? 'Visitor' }} · {{ $c->messages }} messages · {{ $c->channel }}</a>
                        <span>@if ($c->handoff)<span class="badge-danger">needs a person</span>@endif <span class="text-ink-600">{{ \Illuminate\Support\Carbon::parse($c->updated_at)->diffForHumans() }}</span></span>
                    </li>
                @empty
                    <li class="py-2 text-ink-600">No conversations yet.</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-layouts.admin>
