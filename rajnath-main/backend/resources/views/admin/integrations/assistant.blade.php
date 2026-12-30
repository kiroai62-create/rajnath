{{-- Admin › AI: one place for every AI provider, which AI does which job, the automatic fallback, usage and the assistant's knowledge. --}}
@php
    $tz = config('app.display_timezone', 'Asia/Kolkata');
    $label = fn ($k) => $providers[$k]['label'] ?? $k;
    $configured = collect($providers)->filter(fn ($p) => $p['configured']);
    $inRotation = collect($providers)->filter(fn ($p) => $p['configured'] && $p['enabled']);
    $callsToday = collect($usageToday)->sum(fn ($u) => (int) $u->calls);
    $failsToday = collect($usageToday)->sum(fn ($u) => (int) $u->failures);
    $tokensToday = collect($usageToday)->sum(fn ($u) => (int) $u->tokens_in + (int) $u->tokens_out);
    $cooling = collect($status)->filter(fn ($s) => $s['cooling_until']);
    $s = app(\App\Support\Settings\SettingsRepository::class);
    $providerOptions = collect($providers)->map(fn ($p, $k) => $p['label'].($p['configured'] ? '' : ' — no key yet'))->all();
@endphp
<x-layouts.admin title="AI & automation">
    <div x-data="tabs" class="space-y-6">
        {{-- Status strip --}}
        <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5" aria-label="AI status">
            <div class="stat xl:col-span-2">
                <p class="stat-label">Status</p>
                @if ($enabled && $active)
                    <p class="mt-1"><span class="badge-success">AI is on</span></p>
                    <p class="mt-2 text-sm text-ink-700">Main AI: <strong>{{ $label($active[0]) }}</strong> · {{ $providers[$active[0]]['current_model'] }}</p>
                    <p class="mt-1 text-xs text-ink-600">Then, automatically: {{ collect($active)->slice(1)->map($label)->implode(' → ') ?: 'no backup yet (add a second key)' }}</p>
                @else
                    <p class="mt-1"><span class="badge-danger">AI is off</span></p>
                    <p class="mt-2 text-sm text-ink-700">{{ $configured->isEmpty() ? 'Add a free key in “Providers”, then switch AI on in “Features”.' : 'Switch AI on in “Features” and tick at least one provider for the rotation.' }}</p>
                @endif
            </div>
            <div class="stat"><p class="stat-label">Providers ready</p><p class="stat-value">{{ $inRotation->count() }}<span class="text-base font-normal text-ink-600"> / {{ $configured->count() }} with key</span></p></div>
            <div class="stat"><p class="stat-label">Calls today</p><p class="stat-value">{{ number_format($callsToday) }}</p><p class="text-xs {{ $failsToday ? 'text-danger-700' : 'text-ink-600' }}">{{ number_format($failsToday) }} failed (then answered by the next AI)</p></div>
            <div class="stat"><p class="stat-label">Tokens today</p><p class="stat-value">{{ number_format($tokensToday) }}</p></div>
        </section>

        <nav class="tab-list" role="tablist" aria-label="AI sections">
            @foreach (['overview' => 'Overview & health', 'providers' => 'Providers & keys', 'routing' => 'Which AI for which job', 'features' => 'Features & limits', 'custom' => 'Own platforms', 'usage' => 'Usage & log', 'knowledge' => 'Knowledge & chats'] as $id => $t)
                @if ($canConfigure || in_array($id, ['overview', 'usage', 'knowledge'], true))
                    <a href="#{{ $id }}" class="tab" role="tab" data-tab="{{ $id }}" aria-controls="{{ $id }}" id="tab-{{ $id }}">{{ $t }}</a>
                @endif
            @endforeach
        </nav>

        {{-- ================= Overview & health ================= --}}
        <section id="overview" data-panel="overview" role="tabpanel" aria-labelledby="tab-overview" class="space-y-6">
            @error('provider')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <div class="card min-w-0 p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div><h2 class="text-lg">Health of every provider</h2>
                        <p class="text-sm text-ink-600">A provider that fails or reaches a limit rests for a while; the next one answers meanwhile, so customers never wait.</p></div>
                    @if ($canConfigure)
                        <div class="flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('admin.assistant.test-all') }}">@csrf<button class="btn-primary" @disabled($configured->isEmpty())>Test all now</button></form>
                            @if ($cooling->isNotEmpty())<form method="POST" action="{{ route('admin.assistant.cooldowns') }}">@csrf<button class="btn-outline">Retry resting keys now</button></form>@endif
                        </div>
                    @endif
                </div>
                <div class="table-wrap mt-4" role="region" aria-label="Provider health" tabindex="0"><table class="table text-sm">
                    <thead><tr><th scope="col">Provider</th><th scope="col">Model</th><th scope="col">Keys</th><th scope="col">In rotation</th><th scope="col">Last test</th><th scope="col" class="text-right">Calls today</th><th scope="col" class="text-right">Failed</th></tr></thead>
                    <tbody>
                    @foreach ($ord as $k)
                        @php $p = $providers[$k]; $st = $status[$k]; $t = $tests[$k] ?? null; $u = $usageToday[$k] ?? null; @endphp
                        @continue(! $p['configured'] && ! $p['enabled'] && ! $t && ! $u)
                        <tr>
                            <td class="font-medium">{{ $p['label'] }} @if (($active[0] ?? null) === $k)<span class="badge-gold ml-1">main</span>@endif</td>
                            <td class="font-mono text-xs">{{ $p['current_model'] ?: '—' }}</td>
                            <td>@if ($st['keys'])
                                    @if ($st['over_limit'])<span class="badge-danger">daily limit reached</span>
                                    @elseif ($st['cooling_until'])<span class="badge-gold" title="Resting after a limit or an error">{{ $st['ready'] }}/{{ $st['keys'] }} ready · until {{ \Illuminate\Support\Carbon::parse($st['cooling_until'])->tz($tz)->format('H:i') }}</span>
                                    @else<span class="badge-success">{{ $st['keys'] }} ready</span>@endif
                                @else<span class="badge-ink">no key</span>@endif</td>
                            <td>{{ $p['enabled'] && $p['configured'] ? 'Yes' : 'No' }}</td>
                            <td>@if ($t)<span @class(['badge-success' => $t['ok'], 'badge-danger' => ! $t['ok']]) title="{{ $t['message'] }}">{{ $t['ok'] ? 'OK' : 'Failed' }}</span>
                                    <span class="block text-xs text-ink-600">{{ \Illuminate\Support\Carbon::parse($t['at'])->diffForHumans() }}@if ($t['ok'] && $t['ms']) · {{ round($t['ms'] / 1000, 1) }}s @endif</span>
                                    @unless ($t['ok'])<span class="block max-w-xs truncate text-xs text-danger-700" title="{{ $t['message'] }}">{{ $t['message'] }}</span>@endunless
                                @else<span class="text-xs text-ink-600">not tested</span>@endif</td>
                            <td class="text-right tabular-nums">{{ number_format((int) ($u->calls ?? 0)) }}</td>
                            <td class="text-right tabular-nums">{{ number_format((int) ($u->failures ?? 0)) }}</td>
                        </tr>
                    @endforeach
                    @if ($configured->isEmpty())<tr><td colspan="7" class="py-6 text-center text-ink-600">No provider has a key yet. Open “Providers &amp; keys”.</td></tr>@endif
                    </tbody>
                </table></div>
            </div>

            <div class="card min-w-0 p-5">
                <h2 class="text-lg">Who does which job right now</h2>
                <p class="text-sm text-ink-600">The AI tried first for each job. If it fails, the next one in the order takes over by itself. Change it in “Which AI for which job”.</p>
                <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm md:grid-cols-2">
                    @foreach ($jobs as $job => $j)
                        <div class="flex flex-wrap justify-between gap-2 border-b border-ink-200/60 py-1.5"><dt class="text-ink-700">{{ $j['label'] }}</dt>
                            <dd class="font-medium">{{ $j['first'] ?? '—' }}@if ($j['provider'] && ! ($providers[$j['provider']]['configured'] ?? false)) <span class="badge-danger" title="The chosen AI has no key or model">{{ $label($j['provider']) }} not ready</span>@endif</dd></div>
                    @endforeach
                </dl>
            </div>

            <details class="card p-5 text-sm text-ink-800">
                <summary class="cursor-pointer font-semibold">How to switch on live AI in 2 minutes</summary>
                <ol class="mt-3 list-decimal space-y-1 pl-5">
                    <li>Get free keys: <a href="https://aistudio.google.com/app/apikey" rel="noopener" target="_blank">Google Gemini</a> (reads palm photos, gives Google Search), <a href="https://console.groq.com/keys" rel="noopener" target="_blank">Groq</a>, <a href="https://z.ai/manage-apikey/apikey-list" rel="noopener" target="_blank">Z.ai GLM</a>, <a href="https://openrouter.ai/keys" rel="noopener" target="_blank">OpenRouter</a>, <a href="https://console.mistral.ai/api-keys" rel="noopener" target="_blank">Mistral</a>, <a href="https://build.nvidia.com" rel="noopener" target="_blank">NVIDIA</a>, <a href="https://platform.minimax.io" rel="noopener" target="_blank">MiniMax</a>. The more you add, the less often a limit is felt.</li>
                    <li>Paste each key in “Providers &amp; keys” and tick “Use in automatic rotation”.</li>
                    <li>Choose the main AI and, if you like, a different AI per job in “Which AI for which job”.</li>
                    <li>Switch AI on in “Features &amp; limits”, save, then press “Test all now”.</li>
                </ol>
                <p class="mt-2 text-xs text-ink-600">Without a key the chat still answers from your website (services, prices, Panchang, Rashifal, FAQs, contact), and Rashifal is written by the built-in engine from the real planetary positions.</p>
            </details>
        </section>

        @if ($canConfigure)
            {{-- One form for providers, routing and features, so nothing is lost when switching tabs. --}}
            <form method="POST" action="{{ route('admin.assistant.save') }}" id="ai-settings" class="space-y-6">
                @csrf @method('PUT')

                {{-- ================= Providers & keys ================= --}}
                <section id="providers" data-panel="providers" role="tabpanel" aria-labelledby="tab-providers" class="space-y-4">
                    <p class="max-w-3xl text-sm text-ink-600">Keys are stored encrypted. Put several keys of one provider on separate lines to rotate between them. Leave the key box empty to keep the saved keys.
                        “Model for photos” is used for palm readings; leave it empty to use the provider's known vision model.</p>
                    <div class="grid gap-5 xl:grid-cols-2">
                        @foreach ($ord as $k)
                            @php $p = $providers[$k]; @endphp
                            <fieldset class="card min-w-0 p-4" id="prov-{{ $k }}">
                                <legend class="sr-only">{{ $p['label'] }}</legend>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="font-semibold">{{ $p['label'] }}
                                        @if ($p['free'])<span class="badge-ink ml-1">free tier</span>@endif
                                        @if ($p['configured'])<span class="badge-success ml-1">ready · {{ $status[$k]['keys'] }} {{ $status[$k]['keys'] === 1 ? 'key' : 'keys' }}</span>@endif</p>
                                    @if ($p['configured'])<button form="test-{{ $k }}" class="btn-outline min-h-9 px-3 text-xs">Test {{ $p['label'] }}</button>@endif
                                </div>
                                <label class="mt-2 flex items-center gap-2 text-sm"><input type="hidden" name="{{ $k }}_enabled" value="0"><input type="checkbox" name="{{ $k }}_enabled" value="1" class="size-4 accent-ink-900" @checked($p['enabled'])> Use in automatic rotation (fallback)</label>
                                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                                    <div class="sm:col-span-2">
                                        <label for="f-{{ $k }}_key" class="field-label">API key(s)</label>
                                        <textarea id="f-{{ $k }}_key" name="{{ $k }}_key" rows="2" maxlength="3000" autocomplete="off" spellcheck="false" class="input font-mono text-xs" placeholder="{{ $p['key_masked'] ? 'Saved: '.$p['key_masked'] : 'Paste key' }}"></textarea>
                                        <p class="mt-1 text-xs text-ink-600">One key per line to rotate. @if ($p['key_masked'])<label class="ml-1 inline-flex items-center gap-1"><input type="checkbox" name="{{ $k }}_clear" value="1" class="size-3"> remove saved keys</label>@endif</p>
                                        @error($k.'_key')<p class="field-error">{{ $message }}</p>@enderror
                                    </div>
                                    <div x-data="modelList" data-url="{{ route('admin.assistant.models', $k) }}" data-list="models-{{ $k }}" class="min-w-0">
                                        <x-field :name="$k.'_model'" label="Model" :value="$p['own_model']" :placeholder="$p['model'] ?: 'required'" list="models-{{ $k }}" autocomplete="off" spellcheck="false" class="font-mono text-xs" :hint="$p['model'] ? 'Empty = '.$p['model'] : 'Required'" />
                                        <datalist id="models-{{ $k }}"></datalist>
                                        @if ($p['key_masked'])<button type="button" class="btn-ghost mt-1 min-h-8 px-2 text-xs" @click="load" :disabled="busy">List models</button><span class="text-xs text-ink-600" x-text="note"></span>@endif
                                    </div>
                                    <x-field :name="$k.'_vision_model'" label="Model for photos" :value="$p['vision_model']" list="models-{{ $k }}" autocomplete="off" spellcheck="false" class="font-mono text-xs" :placeholder="$p['photos_model'] ?: 'none'" :hint="$p['photos_model'] ? 'Now: '.$p['photos_model'] : 'This provider is skipped for palm photos'" />
                                    <x-field :name="$k.'_daily_tokens'" label="Daily token limit" type="number" min="0" :value="$p['daily_tokens'] ?: ''" :hint="'0 or empty = no limit. Today: '.number_format($status[$k]['tokens_today']).' tokens'.($status[$k]['over_limit'] ? ' — limit reached, resting until midnight' : '')" />
                                    @if ($k === 'cloudflare')
                                        <x-field name="cloudflare_account_id" label="Cloudflare account ID" :value="$cfAccount" />
                                    @endif
                                </div>
                                <p class="mt-2 text-xs text-ink-600">{{ ! empty($p['custom']) ? 'Address: '.$p['base'] : 'Where to get it: '.$p['keys'] }}</p>
                            </fieldset>
                        @endforeach
                    </div>
                    <div class="flex justify-end"><button class="btn-primary" name="tab" value="providers">Save AI settings</button></div>
                </section>

                {{-- ================= Which AI for which job ================= --}}
                <section id="routing" data-panel="routing" role="tabpanel" aria-labelledby="tab-routing" class="space-y-6">
                    <div class="card p-5">
                        <h2 class="text-lg">Main AI</h2>
                        <p class="text-sm text-ink-600">Used first for every job that has no AI of its own below. Choosing one moves it to the top of the fallback order and adds it to the automatic rotation.</p>
                        <div class="mt-3 max-w-md">
                            <x-select name="primary" label="Main AI" value="" :options="['' => 'Keep as it is (now: '.($active ? $label($active[0]) : 'none').')'] + $providerOptions" />
                        </div>
                    </div>
                    <div class="card p-5">
                        <h2 class="text-lg">Which AI for which job</h2>
                        <p class="text-sm text-ink-600">Pick the AI (and, if you like, the model) for each kind of work. It is tried first; if it fails, reaches a limit or gives an unusable answer, the order below takes over automatically. Staff can still pick another AI on each report and palm reading.</p>
                        <div class="mt-4 grid gap-4 lg:grid-cols-2">
                            @foreach ($jobs as $job => $j)
                                <div class="grid grid-cols-1 gap-2 rounded-2xl border border-ink-200/70 p-3 sm:grid-cols-[1fr_11rem]">
                                    <x-select :name="'route['.$job.']'" :id="'rp-'.$job" :label="$j['label']" :value="$j['provider']" :options="['' => 'Main AI, then the order'] + $providerOptions" />
                                    <x-field :name="'route_model['.$job.']'" :id="'rm-'.$job" label="Model (optional)" :value="$j['model']" autocomplete="off" spellcheck="false" class="font-mono text-xs" />
                                    <p class="text-xs text-ink-600 sm:col-span-2">Now first: <strong>{{ $j['first'] ?? 'no AI ready' }}</strong>@if ($j['provider'] && ! ($providers[$j['provider']]['configured'] ?? false)) · <span class="text-danger-700">{{ $label($j['provider']) }} has no key or model yet, so this job uses the order</span>@endif</p>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <fieldset class="card p-5">
                        <legend class="sr-only">Fallback order</legend>
                        <h2 class="text-lg">Fallback order</h2>
                        <p class="text-sm text-ink-600">When the chosen AI cannot answer, these are tried one after another (only the ones ticked “Use in automatic rotation” and with a key). A provider that is resting after a limit moves to the end by itself.</p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            @for ($i = 0; $i < count($providers); $i++)
                                <x-select :name="'order['.$i.']'" :label="($i + 1).'.'" :options="$providerOptions" :value="$ord[$i]" />
                            @endfor
                        </div>
                    </fieldset>
                    <div class="flex justify-end"><button class="btn-primary" name="tab" value="routing">Save AI settings</button></div>
                </section>

                {{-- ================= Features & limits ================= --}}
                <section id="features" data-panel="features" role="tabpanel" aria-labelledby="tab-features" class="space-y-6">
                    <div class="card space-y-3 p-5">
                        <h2 class="text-lg">Features</h2>
                        <label class="flex items-center gap-2 text-sm font-semibold"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" class="size-4 accent-ink-900" @checked($enabled)> AI switched on (chat on the website and app, reports, palmistry, WhatsApp, Rashifal, translation)</label>
                        @foreach ([['web_search', 'ai.web_search', 'Allow the assistant to search the internet (Gemini Google Search, OpenAI web search or Groq compound — whichever key is active)'], ['rashifal_enabled', 'ai.rashifal.enabled', 'Write Rashifal automatically every day, week, month and year from the real planetary transits'], ['rashifal_autopublish', 'ai.rashifal.autopublish', 'Publish AI Rashifal at once (untick to keep them as drafts for a publisher)'], ['reports_enabled', 'ai.reports.enabled', 'Write the first draft of every booked report and palm reading with AI as soon as the customer\'s details arrive (the team reviews and approves before the customer sees it)'], ['whatsapp_bot', 'whatsapp.bot.enabled', 'Answer WhatsApp messages with AI (Admin › WhatsApp)']] as [$n, $k, $l])
                            <input type="hidden" name="{{ $n }}" value="0">
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="{{ $n }}" value="1" class="size-4 accent-ink-900" @checked($s->get($k, true))> {{ $l }}</label>
                        @endforeach
                    </div>
                    <div class="card grid gap-4 p-5 sm:grid-cols-2">
                        <x-field name="daily_user" label="Questions per signed-in customer per day" type="number" :value="$limits['user']" hint="Customers must sign in with a verified OTP to use the assistant." />
                        <x-field name="report_words" label="Report detail: words per section" type="number" min="300" max="1500" step="50" :value="$reportWords" hint="300–1500. 700 gives a detailed report; 1000+ a very detailed one (more AI tokens)." />
                    </div>
                    <div class="flex justify-end"><button class="btn-primary" name="tab" value="features">Save AI settings</button></div>
                </section>
            </form>
            @foreach ($providers as $k => $p)
                @if ($p['configured'])<form method="POST" action="{{ route('admin.assistant.test') }}" id="test-{{ $k }}" class="hidden">@csrf<input type="hidden" name="provider" value="{{ $k }}"></form>@endif
            @endforeach

            {{-- ================= Own platforms ================= --}}
            <section id="custom" data-panel="custom" role="tabpanel" aria-labelledby="tab-custom" class="card p-5 sm:p-6">
                <h2 class="text-lg">Add any OpenAI-compatible platform</h2>
                <p class="mt-1 max-w-3xl text-sm text-ink-600">freellmapi, LiteLLM, OpenRouter-style gateways, Together, Fireworks, DeepInfra, a self-hosted server… anything that answers <code>POST {base URL}/chat/completions</code> with a Bearer key. It joins the rotation and can be chosen for any job. HTTPS only; private network addresses are refused.</p>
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
                                <form method="POST" action="{{ route('admin.assistant.custom.delete', $id) }}" data-confirm="Remove this platform and its keys?">@csrf @method('DELETE')<button class="btn-ghost px-2 text-xs text-danger-700">Remove</button></form></li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif

        {{-- ================= Usage & log ================= --}}
        <section id="usage" data-panel="usage" role="tabpanel" aria-labelledby="tab-usage" class="card min-w-0 p-5">
            <h2 class="text-lg">Usage</h2>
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
            <h3 class="mt-6 text-base">Last {{ count($callLog) }} AI calls</h3>
            <div class="table-wrap mt-3" role="region" aria-label="AI call log" tabindex="0"><table class="table text-xs">
                <thead><tr><th scope="col">When (IST)</th><th scope="col">Provider · model</th><th scope="col">For</th><th scope="col">Result</th><th scope="col" class="text-right">Tokens</th><th scope="col" class="text-right">Time</th></tr></thead>
                <tbody>
                @foreach ($callLog as $c)
                    <tr><td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($c->created_at)->tz('Asia/Kolkata')->format('d M, g:i:s A') }}</td>
                        <td>{{ $providers[$c->provider]['label'] ?? $c->provider }} · {{ $c->model }}</td><td>{{ $c->purpose }}</td>
                        <td>@if ($c->status === 'ok')<span class="badge-success">ok</span>@elseif ($c->status === 'limit')<span class="badge-gold" title="{{ $c->error }}">limit</span>@else<span class="badge-danger" title="{{ $c->error }}">error</span>@endif
                            @if ($c->status !== 'ok' && $c->error)<span class="block max-w-xs truncate text-ink-600" title="{{ $c->error }}">{{ $c->error }}</span>@endif</td>
                        <td class="text-right tabular-nums">{{ $c->tokens_in !== null ? number_format($c->tokens_in + $c->tokens_out) : '—' }}</td><td class="text-right tabular-nums">{{ $c->latency_ms ? round($c->latency_ms / 1000, 1).'s' : '—' }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="mt-2 text-xs text-ink-600">The log keeps 30 days. Questions and answers are not stored here, only the numbers.</p>
        </section>

        {{-- ================= Knowledge & chats ================= --}}
        <div id="knowledge" data-panel="knowledge" role="tabpanel" aria-labelledby="tab-knowledge" class="grid gap-6 xl:grid-cols-2">
            <section class="card min-w-0 p-5" aria-labelledby="kn-h">
                <h2 id="kn-h" class="text-lg">Knowledge notes</h2>
                <p class="text-sm text-ink-600">Facts the assistant may use and may repeat word for word to any visitor (they are public): office timings, how puja is performed, language options, delivery areas… Never add customer data, private notes or prices you have not published.</p>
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
    </div>
</x-layouts.admin>
