<x-layouts.admin :title="'Enquiry from '.$e->name">
    @php $open = in_array($e->status, \App\Models\Enquiry::OPEN, true); $tz = 'Asia/Kolkata'; @endphp
    <div class="grid gap-6 lg:grid-cols-[1fr_22rem]">
        <div class="min-w-0 space-y-6">
            <section class="card p-5 sm:p-6">
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    @foreach ([
                        'Service' => $e->offering?->t()?->title ?? 'General enquiry',
                        'Received' => $e->created_at->tz($tz)->format('d M Y, g:i A').' IST',
                        'Phone' => $e->phone_e164, 'Email' => $e->email ?? '—',
                        'Mode' => $e->mode ? (\App\Models\OfferingVariant::MODES[$e->mode] ?? $e->mode) : 'No preference',
                        'Language' => $e->language ?? '—', 'Preferred date' => $e->preferred_date?->format('d M Y') ?? '—',
                        'Birth details' => $e->birth_date ? $e->birth_date->format('d M Y').($e->birth_time ? ' '.substr($e->birth_time, 0, 5) : '').($e->birth_place ? ', '.$e->birth_place : '') : '—',
                        'Source' => $e->sourceLabel().($e->source_ref ? ' · lead '.$e->source_ref : ''),
                        'Account' => $e->user_id ? 'Signed-in customer (OTP verified)' : 'No account yet', 'Reference' => $e->ref,
                        'Handled by' => $assignee ?? '—',
                    ] as $k => $v)
                        <div><dt class="text-ink-600">{{ $k }}</dt><dd class="mt-0.5 font-medium break-words">{{ $v }}</dd></div>
                    @endforeach
                </dl>
                <h2 class="mt-6 text-sm text-ink-600">Message</h2>
                <p class="mt-1 whitespace-pre-line rounded-xl bg-ivory-100 p-4 text-sm">{{ $e->message ?: '—' }}</p>
                @php $wa = $e->whatsapp_answers ? json_decode($e->whatsapp_answers, true) : []; @endphp
                @if ($wa)
                    <h2 class="mt-6 text-sm text-ink-600">Answers given on WhatsApp</h2>
                    <dl class="mt-1 grid gap-2 rounded-xl bg-emerald-50 p-4 text-sm ring-1 ring-emerald-200 sm:grid-cols-2">
                        @foreach ($wa as $k => $v)<div><dt class="text-ink-600">{{ \App\Domain\WhatsApp\WhatsAppBot::FIELD_LABELS[$k] ?? $k }}</dt><dd class="font-medium break-words">{{ is_scalar($v) ? $v : json_encode($v) }}</dd></div>@endforeach
                    </dl>
                @endif
                <div class="mt-6 flex flex-wrap gap-3">
                    <a href="tel:{{ $e->phone_e164 }}" class="btn-primary">Call</a>
                    @if ($contact)@can('whatsapp.inbox')<a href="{{ route('admin.whatsapp.inbox.show', $contact->id) }}" class="btn-outline">Open WhatsApp chat</a>@endcan @endif
                    <a href="https://wa.me/{{ ltrim($e->phone_e164, '+') }}" rel="noopener" class="btn-outline">WhatsApp from phone</a>
                    @if ($e->email)<a href="mailto:{{ $e->email }}" class="btn-outline">Email</a>@endif
                    @if ($order)@can('finance.view')<a href="{{ route('admin.finance.order', $order->ref) }}" class="btn-outline">Booked order {{ substr($order->ref, -8) }}</a>@endcan @endif
                </div>
            </section>

            <section class="card min-w-0 p-5" aria-labelledby="chat-h">
                <h2 id="chat-h" class="text-lg">WhatsApp conversation</h2>
                @if ($contact?->opted_out_at)<p class="mt-2 rounded-xl bg-danger-50 p-3 text-sm text-danger-700">They sent STOP on {{ \Illuminate\Support\Carbon::parse($contact->opted_out_at)->tz($tz)->format('d M Y') }}: no automatic messages are sent to this number.</p>@endif
                <ol class="mt-3 space-y-2 text-sm">
                    @forelse ($messages as $m)
                        <li @class(['max-w-[85%] rounded-2xl px-3 py-2', 'ml-auto bg-ink-900 text-white' => $m->direction === 'out', 'bg-ivory-100' => $m->direction === 'in'])>
                            <p class="whitespace-pre-line break-words">{{ $m->body }}</p>
                            <p @class(['mt-1 text-[0.7rem]', 'text-white/60' => $m->direction === 'out', 'text-ink-600' => $m->direction === 'in'])>
                                {{ \Illuminate\Support\Carbon::parse($m->created_at)->tz($tz)->format('d M, g:i A') }} · {{ $m->direction === 'in' ? 'Customer' : (str_starts_with((string) $m->author, 'staff') ? 'Team' : ($m->author === 'bot' ? 'AI assistant' : 'Automatic')) }}@if (($m->status ?? '') === 'failed') · <strong>not delivered</strong>@endif</p>
                        </li>
                    @empty
                        <li class="text-ink-600">No WhatsApp messages yet.</li>
                    @endforelse
                </ol>
            </section>
        </div>

        <div class="space-y-6">
            <section class="card h-fit space-y-3 p-5" aria-labelledby="auto-h">
                <h2 id="auto-h" class="text-lg">Lead automation</h2>
                @if (! $automates)
                    <p class="text-sm text-ink-600">{{ in_array($e->source, \App\Domain\WhatsApp\LeadFollowUps::SOURCES, true) ? 'Automatic reminders are switched off in the settings.' : 'Website, app and WhatsApp enquiries are followed up by their own WhatsApp flow.' }}</p>
                @else
                    <p class="text-sm">
                        @if ($e->needs_call)<span class="badge-danger">Please call: no reply after the reminders</span>
                        @elseif ($e->replied_at)<span class="badge-success">Replied {{ $e->replied_at->tz($tz)->format('d M, g:i A') }}</span> The AI assistant is talking to them.
                        @elseif (! $open)<span class="badge-ink">{{ \App\Models\Enquiry::STATUSES[$e->status] }}</span> No more reminders.
                        @elseif ($e->automation_paused)<span class="badge-ink">Paused by the team</span>
                        @elseif ($e->next_follow_up_at)Reminder {{ $e->follow_up_step + 1 }} of {{ count($steps) }} on <strong>{{ $e->next_follow_up_at->tz($tz)->format('d M, g:i A') }}</strong>
                        @else All {{ count($steps) }} reminders sent.@endif
                    </p>
                    <ol class="space-y-1 text-xs text-ink-600">
                        <li>{{ $e->last_contacted_at ? '✓' : '·' }} Greeting on WhatsApp</li>
                        @foreach ($steps as $i => $st)<li>{{ $e->follow_up_step > $i ? '✓' : '·' }} Reminder {{ $i + 1 }} after {{ $st['hours'] }} h</li>@endforeach
                    </ol>
                @endif
                @can('bookings.manage')
                    <div class="flex flex-wrap gap-2">
                        @if ($automates && $open)
                            @if ($e->automation_paused)<button form="auto-act" name="action" value="resume" class="btn-outline min-h-9 px-3 text-xs">Resume reminders</button>
                            @elseif ($e->next_follow_up_at)<button form="auto-act" name="action" value="pause" class="btn-outline min-h-9 px-3 text-xs">Pause reminders</button>@endif
                            @if (isset($steps[$e->follow_up_step]))<button form="auto-act" name="action" value="send_now" class="btn-outline min-h-9 px-3 text-xs" data-confirm="Send the next WhatsApp reminder now?">Send next reminder now</button>@endif
                        @endif
                        @if ($e->needs_call)<button form="auto-act" name="action" value="called" class="btn-primary min-h-9 px-3 text-xs">I called them</button>@endif
                        @if ($e->assigned_to !== auth()->id())<button form="auto-act" name="action" value="assign_me" class="btn-ghost min-h-9 px-3 text-xs">Take this lead</button>@endif
                    </div>
                    <form method="POST" action="{{ route('admin.enquiries.automation', $e) }}" id="auto-act" class="hidden">@csrf</form>
                @endcan
            </section>

            @can('bookings.manage')
            <form method="POST" action="{{ route('admin.enquiries.update', $e) }}" class="card h-fit space-y-4 p-5">
                @csrf @method('PUT')
                <h2 class="text-lg">Stage &amp; notes</h2>
                <x-select name="status" label="Stage" :value="$e->status" :options="\App\Models\Enquiry::STATUSES" hint="Booked, Lost, Closed or Spam stop every reminder. Paying for a service moves the lead to Booked by itself." />
                <x-field name="next_follow_up_at" type="datetime-local" label="Next reminder at (IST, optional)" :value="$open && $e->next_follow_up_at ? $e->next_follow_up_at->tz($tz)->format('Y-m-d\TH:i') : ''" hint="Moves the next WhatsApp reminder, e.g. when they asked you to write later." />
                <div><label for="f-note" class="field-label">Internal note (not shown to the customer)</label><textarea id="f-note" name="staff_note" rows="4" class="input">{{ old('staff_note', $e->staff_note) }}</textarea></div>
                <button class="btn-primary w-full">Save</button>
            </form>
            @endcan
        </div>
    </div>
</x-layouts.admin>
