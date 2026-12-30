{{--
    "Which AI writes this?" for the report and palm editors: any provider with a key and a model, plus an optional
    model. The choice goes with the form named in $form and is copied to every other form on the page marked with
    data-ai-mirror (e.g. "Rewrite this section"). The chosen AI is tried first; the others take over if it fails.
--}}
@props(['form', 'choices', 'default' => null, 'pick' => ['provider' => '', 'model' => ''], 'job' => 'reports', 'busy' => null])
<div class="card flex flex-wrap items-end gap-3 p-4" x-data="aiMirror">
    <div class="min-w-[14rem] flex-1">
        <label for="ai-pick-provider" class="field-label">AI that writes it</label>
        <select id="ai-pick-provider" name="provider" form="{{ $form }}" class="input min-h-10" data-ai-source="provider" @change="mirror">
            <option value="">Default for {{ $job }}{{ $default ? ' ('.$default.')' : ' (automatic order)' }}</option>
            @foreach ($choices as $id => $label)<option value="{{ $id }}" @selected(($pick['provider'] ?? '') === $id)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="w-full sm:w-56">
        <label for="ai-pick-model" class="field-label">Model (optional)</label>
        <input id="ai-pick-model" name="model" form="{{ $form }}" value="{{ $pick['model'] ?? '' }}" maxlength="100" autocomplete="off" spellcheck="false"
               class="input min-h-10 font-mono text-xs" placeholder="the AI's own model" data-ai-source="model" @input="mirror">
    </div>
    {{ $slot }}
    <p class="w-full text-xs text-ink-600">The chosen AI is tried first. If it fails, reaches its limit or gives an unusable answer, the next AI in
        <a href="{{ route('admin.assistant.edit') }}#routing">Admin › AI</a> writes it automatically, and you are told which one did.
        @if (empty($choices)) <strong>No AI has a key yet.</strong>@endif</p>
    @if ($busy)
        <p role="status" class="w-full rounded-xl bg-gold-50 p-3 text-sm ring-1 ring-gold-200" x-data="autoRefresh" data-seconds="15">
            <strong>The AI is writing now</strong> with {{ $busy['by'] }} (started {{ \Illuminate\Support\Carbon::parse($busy['at'])->diffForHumans() }}). This page refreshes every 15 seconds.</p>
    @endif
</div>
