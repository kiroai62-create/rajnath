<x-layouts.admin :title="'Palmistry '.substr($r->ref, -8)">
    <div class="grid gap-6 xl:grid-cols-[22rem_1fr]">
        <section class="card h-fit p-5 text-sm">
            <p><strong>{{ $customer->name }}</strong> · {{ str_replace('_', ' ', $r->status) }}</p>
            <p class="mt-1 text-ink-600">Writes with: {{ $r->dominant_hand ?? '—' }} · Age: {{ $r->age ?? '—' }} · Gender: {{ $r->gender ?? '—' }} · Language: {{ $r->report_language === 'hi' ? 'Hindi' : 'English' }}</p>
            @if ($r->question)<p class="mt-3 rounded-xl bg-ivory-100 p-3"><strong>Question:</strong> {{ $r->question }}</p>@endif
            @if ($r->left_photo)
                <div class="mt-4 grid grid-cols-2 gap-2">@foreach (['left' => 'Left palm', 'right' => 'Right palm'] as $s => $l)
                    <a href="{{ route('palm.photo', [$r->ref, $s]) }}" target="_blank" rel="noopener"><img src="{{ route('palm.photo', [$r->ref, $s]) }}" alt="{{ $l }}" class="aspect-[3/4] w-full rounded-xl object-cover"><span class="text-xs">{{ $l }} (open full size)</span></a>
                @endforeach</div>
            @elseif ($r->photos_purged_at)<p class="mt-4 text-ink-600">{{ $r->status === 'cancelled' ? 'Photos deleted when the reading was cancelled.' : 'Photos deleted under the retention policy.' }}</p>@endif
            @if (in_array($r->status, ['submitted', 'in_review']))
                @if (! $r->assigned_to)<form method="POST" action="{{ route('admin.palm.claim', $r->ref) }}" class="mt-4">@csrf<button class="btn-outline w-full">Assign to me</button></form>@endif
                <form method="POST" action="{{ route('admin.palm.need', $r->ref) }}" class="mt-4 space-y-2" data-confirm="Ask the customer for new photos? They are told at once.">@csrf
                    <x-field name="note" label="Ask for new photos — tell the customer why" />
                    <button class="btn-outline w-full">Request new photos</button></form>
            @endif
            @if ($r->status === 'cancelled')<p class="mt-4 rounded-xl bg-ivory-100 p-3"><strong>Cancelled.</strong> This reading will not be prepared.</p>
            @elseif ($r->status !== 'completed')
                @if ($orderRefunded)<p class="mt-4 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">This order was refunded. Cancel the reading instead of approving it.</p>@endif
                <details class="mt-4"><summary class="cursor-pointer font-semibold text-danger-700">Cancel this reading</summary>
                    <form method="POST" action="{{ route('admin.palm.cancel', $r->ref) }}" class="mt-3 space-y-3" data-confirm="Cancel this reading? The photos are deleted, the customer is told and it cannot be reopened.">@csrf
                        <x-field name="reason" label="Reason (shown to the customer)" required />
                        <button class="btn-danger w-full">Cancel reading</button>
                        <p class="text-xs text-ink-600">Issue any refund from Finance › order.</p>
                    </form></details>
            @endif
        </section>
        <form method="POST" action="{{ route('admin.palm.report', $r->ref) }}" class="card min-w-0 space-y-4 p-5">
            @csrf <h2 class="text-lg">Report</h2>
            @php $suggestion = ($r->ai_suggestion ?? null) ? (json_decode($r->ai_suggestion, true) ?: []) : []; $locked = (bool) $aiBusy; @endphp
            @if ($aiBusy)<p class="rounded-xl bg-ivory-100 p-3 text-sm" role="status">The AI is writing this reading. Editing is paused until it has finished so nothing you type is lost.</p>@endif
            @if (($r->ai_drafted_at ?? null) && ($r->ai_error ?? null))<p class="rounded-xl border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700" role="alert"><strong>Check before approving:</strong> {{ $r->ai_error }}</p>@endif
            @if ($r->ai_drafted_at ?? null)<p class="rounded-xl bg-gold-50 p-3 text-sm ring-1 ring-gold-200">AI draft written {{ \Illuminate\Support\Carbon::parse($r->ai_drafted_at)->diffForHumans() }} ({{ $r->ai_provider }}). Check it against the photos, correct or add anything, then press <strong>Approve &amp; send</strong>. The customer sees nothing before that.</p>
            @elseif ($r->ai_error ?? null)<p class="rounded-xl bg-danger-50 p-3 text-sm text-danger-700">AI draft failed: {{ $r->ai_error }} — choose another AI below and try again, or write it by hand.</p>@endif
            @foreach (\App\Domain\Palmistry\PalmReadings::SECTIONS as $k => $title)
                <div><label for="s-{{ $k }}" class="field-label">{{ $title }}</label>
                    <textarea id="s-{{ $k }}" name="sections[{{ $k }}]" rows="{{ in_array($k, ['overview', 'guidance']) ? 8 : 6 }}" maxlength="20000" class="input" @disabled($r->status === 'completed' || $locked)>{{ old("sections.$k", $report[$k] ?? '') }}</textarea>
                    @if (trim((string) ($suggestion[$k] ?? '')) !== '' && trim((string) ($suggestion[$k] ?? '')) !== trim((string) ($report[$k] ?? '')))
                        <details class="mt-2 rounded-xl bg-ivory-100 p-3 text-sm"><summary class="cursor-pointer font-semibold">AI suggestion for this section (not applied: your text was kept)</summary>
                            <div class="mt-2 whitespace-pre-line">{{ $suggestion[$k] }}</div></details>
                    @endif</div>
            @endforeach
            @error('overview')<p class="field-error">{{ $message }}</p>@enderror
            @if (in_array($r->status, ['submitted', 'in_review']))
                <div class="flex flex-col gap-3 sm:flex-row sm:justify-end"><button name="action" value="draft" class="btn-outline" @disabled($locked)>Save draft</button><button name="action" value="complete" class="btn-primary" @disabled($locked)>Approve &amp; send to customer</button></div>
            @endif
        </form>
        @if (in_array($r->status, ['submitted', 'in_review']) && $aiReady && $r->left_photo)
            <div class="xl:col-start-2">
                <x-ai-picker form="ai-palm" :choices="$aiChoices" :default="$aiDefault" :pick="$aiPick" job="palmistry" :busy="$aiBusy">
                    <form method="POST" id="ai-palm" action="{{ route('admin.palm.ai', $r->ref) }}" @if ($r->ai_drafted_at ?? null) data-confirm="Replace the current text with a new AI draft?" @endif>@csrf<button class="btn-primary min-h-10" @disabled($aiBusy)>{{ ($r->ai_drafted_at ?? null) ? 'Rewrite with AI' : 'Write with AI from the photos' }}</button></form>
                </x-ai-picker>
                <p class="mt-2 text-xs text-ink-600">Only AIs with a model that reads photos are listed (set “Model for photos” per provider in Admin › AI).</p>
            </div>
        @endif
    </div>
</x-layouts.admin>
