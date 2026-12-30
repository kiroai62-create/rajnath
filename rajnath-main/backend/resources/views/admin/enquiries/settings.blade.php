<x-layouts.admin title="Justdial & lead follow-ups">
    <div class="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <div class="min-w-0 space-y-6">
            <section class="card p-5 sm:p-6" aria-labelledby="flow-h">
                <h2 id="flow-h" class="text-lg">How every Justdial lead is handled</h2>
                <ol class="mt-3 list-decimal space-y-1.5 pl-5 text-sm text-ink-800">
                    <li>Justdial sends the lead to your secret address below (or you import the Excel file / type it in on <a href="{{ route('admin.enquiries.index') }}">Enquiries &amp; leads</a>). It is saved once; the same person asking again within 7 days is added to the same lead.</li>
                    <li>The team gets an alert, and within seconds the AI writes to the person on WhatsApp: a personal first message about what they asked for, with one question to move forward.</li>
                    <li>No reply? Up to three reminders go out automatically at the times below, only between the allowed hours.</li>
                    <li>When they reply, the reminders stop and the WhatsApp assistant answers their questions, collects birth details and books the service with a payment link. The lead moves to “Interested”, and to “Booked” when they pay.</li>
                    <li>Still no reply after the last reminder: the lead goes on the <a href="{{ route('admin.enquiries.index', ['status' => 'to_call']) }}">Call these leads</a> list and the team is alerted.</li>
                    <li>Anyone who writes STOP never gets an automatic message again.</li>
                </ol>
                @unless ($whatsappOn)<p role="alert" class="mt-4 rounded-xl bg-gold-50 p-3 text-sm ring-1 ring-gold-200">WhatsApp is not connected, so leads are saved and the team is alerted, but no message is sent. Connect it in <a href="{{ route('admin.whatsapp.edit') }}">WhatsApp automation</a>.</p>@endunless
            </section>

            @if ($canEdit)
            <form method="POST" action="{{ route('admin.enquiries.settings.save') }}" class="card space-y-5 p-5 sm:p-6">
                @csrf @method('PUT')
                <h2 class="text-lg">Messages and timing</h2>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="auto" value="0"><input type="checkbox" name="auto" value="1" class="size-4 accent-ink-900" @checked($auto)> Greet every new lead on WhatsApp straight away</label>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="ai_greeting" value="0"><input type="checkbox" name="ai_greeting" value="1" class="size-4 accent-ink-900" @checked($aiGreeting)> Let the AI write the first message for what each person asked (falls back to the fixed greeting){{ $aiOn ? '' : ' — AI is off now, so the fixed greeting is used' }}</label>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" class="size-4 accent-ink-900" @checked($enabled)> Send the reminders below until they reply</label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="from_hour" type="number" min="0" max="23" label="Send from (hour, India time)" :value="$hours[0]" hint="e.g. 9 = 9 am" />
                    <x-field name="to_hour" type="number" min="1" max="24" label="Send until (hour, India time)" :value="$hours[1]" hint="e.g. 21 = 9 pm. Later reminders wait until the next morning." />
                </div>
                @foreach ($steps as $i => $st)
                    <fieldset class="rounded-2xl border border-ink-200/70 p-4">
                        <legend class="px-1 text-sm font-semibold">Reminder {{ $i + 1 }}</legend>
                        <div class="grid gap-3 sm:grid-cols-[9rem_1fr]">
                            <x-field :name="'steps['.$i.'][hours]'" :id="'st-h-'.$i" type="number" min="1" max="720" :label="$i === 0 ? 'Hours after the greeting' : 'Hours after the last one'" :value="$st['hours']" />
                            <div><label for="st-t-{{ $i }}" class="field-label">Message (empty = no reminder {{ $i + 1 }})</label>
                                <textarea id="st-t-{{ $i }}" name="steps[{{ $i }}][text]" rows="3" maxlength="900" class="input">{{ old('steps.'.$i.'.text', $st['text']) }}</textarea></div>
                        </div>
                    </fieldset>
                @endforeach
                <p class="text-xs text-ink-600">You can use {name}, {service}, {practitioner}, {brand}, {phone} and {link} (the services page). With the WhatsApp Cloud API, messages to someone who has not written in the last 24 hours go out through your approved template (set in WhatsApp automation).</p>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="renew" value="1" class="size-4 accent-ink-900"> Make a new Justdial address (the old one stops working at once)</label>
                <button class="btn-primary">Save lead automation</button>
            </form>
            @endif
        </div>

        <aside class="space-y-6">
            <section class="card p-5" aria-labelledby="jd-h">
                <h2 id="jd-h" class="text-lg">Your Justdial lead address</h2>
                @can('providers.manage')
                    <p class="mt-1 text-sm text-ink-600">Give this address to Justdial as the lead / “API integration” URL (JD Biz app › Settings › Lead settings, or ask your Justdial account manager to add it). Keep it private.</p>
                    <p class="mt-3 break-all rounded-xl bg-ivory-100 p-3 font-mono text-xs">{{ $justdialUrl }}</p>
                @else
                    <p class="mt-1 text-sm text-ink-600">Ask an owner or administrator for the address.</p>
                @endcan
                <p class="mt-3 text-sm">Last Justdial lead: <strong>{{ $lastJustdial ? \Illuminate\Support\Carbon::parse($lastJustdial)->tz('Asia/Kolkata')->format('d M Y, g:i A') : 'none yet' }}</strong></p>
                <p class="mt-2 text-xs text-ink-600">No API from Justdial? Download the leads as Excel in JD Biz and use “Import leads” on the Enquiries &amp; leads page, as often as you like; known leads are skipped.</p>
            </section>
        </aside>
    </div>
</x-layouts.admin>
