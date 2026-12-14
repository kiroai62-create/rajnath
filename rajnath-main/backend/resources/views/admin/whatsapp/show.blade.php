<x-layouts.admin :title="'WhatsApp · '.($c->name ?: $c->phone_e164)">
    <div class="grid gap-6 xl:grid-cols-[1fr_22rem]">
        <section class="card flex min-w-0 flex-col p-5" x-data="waChat">
            <ol x-ref="log" class="max-h-[65vh] space-y-3 overflow-y-auto overscroll-contain pr-1" aria-label="Messages">
                @forelse ($messages as $m)
                    <li @class(['max-w-[85%] rounded-2xl p-3 text-sm', 'bg-ivory-100' => $m->direction === 'in', 'ml-auto bg-emerald-50 ring-1 ring-emerald-200' => $m->direction === 'out'])>
                        <p class="whitespace-pre-line break-words">{{ $m->body }}</p>
                        <p class="mt-1 text-[0.7rem] text-ink-600">{{ \Illuminate\Support\Carbon::parse($m->created_at)->tz('Asia/Kolkata')->format('d M, g:i A') }}
                            · {{ $m->direction === 'in' ? 'customer' : ($m->author === 'bot' ? 'AI' : (str_starts_with((string) $m->author, 'staff:') ? 'team' : 'system')) }}
                            @if ($m->status === 'failed')<span class="text-danger-700" title="{{ $m->error }}"> · not delivered</span>@endif</p>
                    </li>
                @empty
                    <li class="text-sm text-ink-600">No messages yet.</li>
                @endforelse
            </ol>
            <div class="mt-4 flex gap-2 overflow-x-auto border-t border-ink-200/60 pt-3" aria-label="Quick replies">
                @foreach ($quick as $q)<button type="button" class="chip shrink-0 whitespace-nowrap text-xs" data-t="{{ $q }}" @click="useQuick">{{ \Illuminate\Support\Str::limit($q, 34) }}</button>@endforeach
            </div>
            <form method="POST" action="{{ route('admin.whatsapp.inbox.reply', $c->id) }}" class="mt-3 flex items-end gap-2" x-ref="form">
                @csrf
                <div class="min-w-0 flex-1"><label for="f-text" class="field-label">Reply as the team (Enter = send, Shift+Enter = new line)</label><textarea id="f-text" x-ref="text" name="text" rows="2" maxlength="3000" class="input" required @keydown="onKey" @input="typing"></textarea>@error('text')<p class="field-error">{{ $message }}</p>@enderror</div>
                <button class="btn-primary" @disabled(! $available)>Send</button>
            </form>
            @unless ($c->bot_paused)<p class="mt-2 text-xs text-ink-600">Tip: press “Pause AI” if you want to handle this chat yourself; otherwise the AI keeps replying too.</p>@endunless
        </section>
        <aside class="space-y-4">
            <section class="card p-5 text-sm">
                <h2 class="text-base">Customer</h2>
                <p class="mt-2">@if ($c->phone_e164)<a href="https://wa.me/{{ ltrim($c->phone_e164, '+') }}" rel="noopener">{{ $c->phone_e164 }}</a>@else<span class="text-ink-600">Number hidden by WhatsApp (the AI asks for it)</span>@endif{{ $c->name ? ' · '.$c->name : '' }}</p>
                @if ($user)<p class="mt-1">Account: <a href="{{ route('admin.customers.show', $user->ref ?? $user->id) }}">{{ $user->name }}</a></p>@else<p class="mt-1 text-ink-600">No account with this number.</p>@endif
                <div class="mt-3 flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('admin.whatsapp.inbox.toggle', $c->id) }}">@csrf<input type="hidden" name="what" value="bot"><button class="btn-outline">{{ $c->bot_paused ? 'Resume AI replies' : 'Pause AI (team replies)' }}</button></form>
                    @if ($c->needs_person)<form method="POST" action="{{ route('admin.whatsapp.inbox.toggle', $c->id) }}">@csrf<input type="hidden" name="what" value="handled"><button class="btn-outline">Mark handled</button></form>@endif
                    <form method="POST" action="{{ route('admin.whatsapp.inbox.toggle', $c->id) }}">@csrf<input type="hidden" name="what" value="resolve"><button class="btn-outline">{{ $c->status === 'resolved' ? 'Reopen' : 'Mark done' }}</button></form>
                </div>
                <dl class="mt-4 space-y-1 text-xs">
                    <div class="flex justify-between"><dt class="text-ink-600">Messages</dt><dd>{{ (int) $stats->n }} ({{ (int) $stats->inbound }} from customer)</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-600">AI replies / team replies</dt><dd>{{ (int) $stats->ai }} / {{ (int) $stats->staff }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-600">First contact</dt><dd>{{ $stats->first ? \Illuminate\Support\Carbon::parse($stats->first)->tz('Asia/Kolkata')->format('d M Y') : '–' }}</dd></div>
                </dl>
            </section>
            <form method="POST" action="{{ route('admin.whatsapp.inbox.toggle', $c->id) }}" class="card space-y-3 p-5 text-sm">
                @csrf <input type="hidden" name="what" value="notes">
                <h2 class="text-base">Customer notes</h2>
                <x-field name="name" label="Name" :value="$c->name" />
                <div><label for="f-notes" class="field-label">Team notes (the AI reads these too)</label><textarea id="f-notes" name="notes" rows="4" maxlength="5000" class="input">{{ $c->notes }}</textarea></div>
                <button class="btn-outline">Save notes</button>
            </form>
            <section class="card p-5 text-sm">
                <h2 class="text-base">Details collected on WhatsApp</h2>
                @if ($pending)
                    <p class="mt-2 rounded-xl bg-gold-50 p-3 ring-1 ring-gold-200">Asking for: {{ collect($pending['fields'] ?? [])->diff(array_keys($collected))->map(fn ($f) => \App\Domain\WhatsApp\WhatsAppBot::FIELD_LABELS[$f] ?? $f)->implode(', ') ?: 'nothing more' }} <span class="text-ink-600">({{ $pending['label'] ?? '' }})</span></p>
                    <form method="POST" action="{{ route('admin.whatsapp.inbox.toggle', $c->id) }}" class="mt-2">@csrf<input type="hidden" name="what" value="clear_pending"><button class="btn-ghost px-2 text-xs">Stop asking</button></form>
                @endif
                <dl class="mt-3 space-y-1">
                    @forelse ($collected as $k => $v)
                        <div class="flex justify-between gap-3"><dt class="text-ink-600">{{ \App\Domain\WhatsApp\WhatsAppBot::FIELD_LABELS[$k] ?? $k }}</dt><dd class="text-right font-medium break-words">{{ $v }}</dd></div>
                    @empty
                        <p class="text-ink-600">Nothing yet.</p>
                    @endforelse
                </dl>
            </section>
            @if ($enquiries->isNotEmpty())
                <section class="card p-5 text-sm">
                    <h2 class="text-base">Enquiries from this number</h2>
                    <ul class="mt-2 space-y-1">@foreach ($enquiries as $e)<li><a href="{{ route('admin.enquiries.show', $e->ref) }}">{{ \Illuminate\Support\Carbon::parse($e->created_at)->tz('Asia/Kolkata')->format('d M Y') }} · {{ $e->name }}</a> <span class="badge-ink">{{ $e->status }}</span></li>@endforeach</ul>
                </section>
            @endif
        </aside>
    </div>
</x-layouts.admin>
