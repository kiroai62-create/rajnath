<x-layouts.admin :title="\Illuminate\Support\Str::headline($j->offering_slug)">
    <div class="grid gap-6 xl:grid-cols-[24rem_1fr]">
        <section class="card h-fit p-5 text-sm">
            @forelse ($subjects as $i => $s)
                <div class="mb-4"><p class="font-semibold">{{ $s['name'] }}</p><p class="text-ink-600">{{ $s['birth_date'] }} {{ $s['birth_time'] }} · {{ $s['place']['label'] }}</p>
                    @if (isset($chart['charts'][$i]))@php $c = $chart['charts'][$i]; @endphp
                        <p class="mt-1">Lagna {{ $c['lagna']['sign_name'] }} · Moon {{ $c['moon_sign']['name'] }} · {{ $c['nakshatra']['name'] }} {{ $c['nakshatra']['pada'] }}</p>
                        <div class="mt-2">@include('public.tools._chart', ['houses' => $c['houses'], 'label' => 'D1'])</div>
                        <details class="mt-2"><summary class="cursor-pointer">Planets & dasha</summary>
                            <ul class="mt-2 space-y-0.5 text-xs">@foreach ($c['planets'] as $k => $p) @continue(! $p['classical'])<li>{{ $p['name'] }}: {{ $p['sign_name'] }} {{ $p['degree'] }} H{{ $p['house'] }}</li>@endforeach</ul>
                            <ul class="mt-2 space-y-0.5 text-xs">@foreach ($c['dasha']['periods'] as $d)<li>{{ ucfirst($d['lord']) }} {{ $d['start'] }} – {{ $d['end'] }}</li>@endforeach</ul></details>
                    @endif</div>
            @empty<p class="text-ink-600">Waiting for the customer to choose birth details.</p>@endforelse
            @if (isset($chart['matching']))<p class="font-semibold">Guna milan {{ $chart['matching']['total'] }}/36</p>@endif
            @if ($j->question)<p class="mt-3 rounded-xl bg-ivory-100 p-3"><strong>Customer asks:</strong> {{ $j->question }}</p>@endif
            @if ($j->period_days ?? null)<p class="mt-3"><strong>Period:</strong> {{ \App\Domain\Reports\ReportJobs::periodLabel($j->period_days) }} from {{ \App\Domain\Reports\ReportDrafter::periodStart($j)->format('d M Y') }}</p>@endif
            @if ($order)<p class="mt-3"><strong>Payment:</strong> {{ \App\Domain\Payments\PaymentPlan::describe($order) ?? 'Paid in full' }}</p>@endif
            @php $ship = ($j->delivery ?? null) ? json_decode(\Illuminate\Support\Facades\Crypt::decryptString($j->delivery), true) : null; @endphp
            @if ($ship)<div class="mt-3 rounded-xl border border-gold-200 bg-gold-50 p-3 text-sm"><strong>Print and post to:</strong> {{ $ship['name'] }}, {{ $ship['phone'] }}<br>{{ $ship['address'] }}, {{ $ship['city'] }} – {{ $ship['pincode'] }}</div>@endif
            @if ($j->status === 'cancelled')<p class="mt-3 rounded-xl bg-ivory-100 p-3"><strong>Cancelled.</strong> This report will not be prepared.</p>
            @elseif ($j->status !== 'completed')
                @if ($order && $order->status === 'refunded')<p class="mt-3 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">This order was refunded. Cancel the report instead of approving it.</p>@endif
                <details class="mt-4"><summary class="cursor-pointer font-semibold text-danger-700">Cancel this report</summary>
                    <form method="POST" action="{{ route('admin.ops.report.cancel', $j->ref) }}" class="mt-3 space-y-3" data-confirm="Cancel this report? The customer is told and it cannot be reopened.">@csrf
                        <x-field name="reason" label="Reason (shown to the customer)" required />
                        <button class="btn-danger w-full">Cancel report</button>
                        <p class="text-xs text-ink-600">Issue any refund from Finance › order.</p>
                    </form></details>
            @endif
        </section>
        <form method="POST" action="{{ route('admin.ops.report.save', $j->ref) }}" class="card min-w-0 space-y-4 p-5">
            @csrf <h2 class="text-lg">Review the report ({{ $j->language === 'hi' ? 'Hindi' : 'English' }})</h2>
            @php $suggestion = ($j->ai_suggestion ?? null) ? (json_decode($j->ai_suggestion, true) ?: []) : []; $locked = (bool) $aiBusy; @endphp
            @if ($aiBusy)
                <p class="rounded-xl bg-ivory-100 p-3 text-sm" role="status">The AI is writing this report. Editing is paused until it has finished so nothing you type is lost.</p>
            @endif
            @if (($j->ai_drafted_at ?? null) && ($j->ai_error ?? null))
                <p class="rounded-xl border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700" role="alert"><strong>Check before approving:</strong> {{ $j->ai_error }}</p>
            @endif
            @if ($j->ai_drafted_at ?? null)
                <p class="rounded-xl bg-gold-50 p-3 text-sm ring-1 ring-gold-200">AI draft written {{ \Illuminate\Support\Carbon::parse($j->ai_drafted_at)->diffForHumans() }} ({{ $j->ai_provider }}). Read every section, correct or add anything you want (you can also rewrite one section with AI), then press <strong>Approve &amp; send</strong>. The customer sees nothing until you approve; then they get it by app, email and WhatsApp.</p>
            @elseif ($j->ai_error ?? null)
                <p class="rounded-xl bg-danger-50 p-3 text-sm text-danger-700">AI draft failed: {{ $j->ai_error }} — choose another AI below and press “Write the report with AI now”, or write it by hand.</p>
            @elseif ($j->status === 'in_preparation' && $aiReady && ! $aiBusy)
                <p class="rounded-xl bg-ivory-100 p-3 text-sm">No AI draft yet. Choose an AI below and press “Write the report with AI now”, or write it by hand.</p>
            @endif
            @foreach ($defs as $k => $h)
                @php $isNote = $k === \App\Domain\Reports\ReportJobs::NOTE; $len = mb_strlen((string) old("sections.$k", $sections[$k] ?? '')); @endphp
                <div @class(['rounded-2xl bg-gold-50 p-3 ring-1 ring-gold-200' => $isNote])>
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <label for="s-{{ $k }}" class="field-label">{{ $h }} @if ($isNote)<span class="font-normal text-ink-600">— written by Acharya Ji only (optional); shown first in the report</span>@endif</label>
                        <span class="flex items-center gap-2 text-xs text-ink-600">{{ number_format($len ? str_word_count(strip_tags((string) old("sections.$k", $sections[$k] ?? ''))) ?: (int) round($len / 6) : 0) }} words
                            @if (! $isNote && $j->status === 'in_preparation' && $aiReady && $chart)<button form="ai-section" name="section" value="{{ $k }}" class="btn-ghost min-h-8 px-2 text-xs" data-confirm="Rewrite this section with AI? Your text in this section will be replaced.">Rewrite with AI</button>@endif</span>
                    </div>
                    <textarea id="s-{{ $k }}" name="sections[{{ $k }}]" rows="{{ $isNote ? 5 : 12 }}" maxlength="30000" class="input mt-1" @disabled($j->status !== 'in_preparation' || $locked)>{{ old("sections.$k", $sections[$k] ?? '') }}</textarea>
                    @if (! $isNote && trim((string) ($suggestion[$k] ?? '')) !== '' && trim((string) ($suggestion[$k] ?? '')) !== trim((string) ($sections[$k] ?? '')))
                        <details class="mt-2 rounded-xl bg-ivory-100 p-3 text-sm"><summary class="cursor-pointer font-semibold">AI suggestion for this section (not applied: your text was kept)</summary>
                            <div class="mt-2 whitespace-pre-line">{{ $suggestion[$k] }}</div></details>
                    @endif
                </div>
            @endforeach
            @error('sections')<p class="field-error">{{ $message }}</p>@enderror
            @if ($j->status === 'in_preparation')
                @if ($j->ai_drafted_at ?? null)<label class="flex items-center justify-end gap-2 text-sm"><input type="checkbox" name="allow_empty" value="1" @disabled($locked)> Send with empty sections</label>@endif
                <div class="flex flex-col gap-3 sm:flex-row sm:justify-end"><button name="action" value="draft" class="btn-outline" @disabled($locked)>Save draft</button><button name="action" value="complete" class="btn-primary" @disabled($locked)>Approve &amp; send to customer</button></div>
                @if ($due > 0)<p class="text-right text-xs text-ink-600">The customer sees a preview and pays the balance of {{ \App\Support\Money::format($due) }} to download the full PDF.</p>@endif
            @elseif ($j->approved_at ?? null)<p class="text-sm text-ink-600">Approved {{ \Illuminate\Support\Carbon::parse($j->approved_at)->tz('Asia/Kolkata')->format('d M Y, g:i A') }}.</p>@endif
        </form>
        <form method="POST" action="{{ route('admin.ops.report.ai.section', $j->ref) }}" id="ai-section" class="hidden">@csrf<input type="hidden" name="provider" value="{{ $aiPick['provider'] }}" data-ai-mirror="provider"><input type="hidden" name="model" value="{{ $aiPick['model'] }}" data-ai-mirror="model"></form>
        @if ($j->status === 'in_preparation' && $aiReady && $chart)
            <div class="xl:col-start-2">
                <x-ai-picker form="ai-whole" :choices="$aiChoices" :default="$aiDefault" :pick="$aiPick" job="reports" :busy="$aiBusy">
                    <form method="POST" id="ai-whole" action="{{ route('admin.ops.report.ai', $j->ref) }}" data-confirm="Replace the current text with a new AI draft?">@csrf<button class="btn-primary min-h-10" @disabled($aiBusy)>{{ ($j->ai_drafted_at ?? null) ? 'Rewrite the whole report with AI' : 'Write the report with AI now' }}</button></form>
                </x-ai-picker>
            </div>
        @endif
    </div>
</x-layouts.admin>
