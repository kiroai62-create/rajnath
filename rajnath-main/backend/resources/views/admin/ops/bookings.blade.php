<x-layouts.admin title="Bookings & working hours">
    @error('provider')<p class="field-error mb-4" role="alert">{{ $message }}</p>@enderror
    @php $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']; @endphp
    <div class="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <section class="min-w-0" aria-labelledby="up-h">
            <h2 id="up-h" class="text-base">Upcoming confirmed consultations</h2>
            {{-- One card per booking: readable on a phone, with the actions below the details. --}}
            <ul class="mt-3 space-y-3" aria-label="Upcoming bookings">@forelse ($upcoming as $b)<li class="card min-w-0 p-4 sm:p-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <p class="font-semibold">{{ \Illuminate\Support\Carbon::parse($b->start_utc, 'UTC')->tz('Asia/Kolkata')->format('D d M, g:i A') }} <span class="font-normal text-ink-600">IST</span></p>
                        <p class="text-sm text-ink-600">{{ $b->variant }}</p>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center gap-3"><x-join-button :b="$b" /></div>
                    <p class="mt-3">{{ $b->customer }}@if ($b->topic)<span class="mt-0.5 block text-sm text-ink-600">{{ \Illuminate\Support\Str::limit($b->topic, 160) }}</span>@endif</p>
                    <div class="mt-3 border-t border-ink-200/60 pt-3">@can('bookings.manage')<form method="POST" action="{{ route('admin.ops.booking', $b->ref) }}" class="flex flex-wrap gap-2">@csrf @method('PUT')
                        <label class="sr-only" for="ml-{{ $b->id }}">Meeting link</label><input id="ml-{{ $b->id }}" name="meeting_link" value="{{ $b->meeting_link }}" placeholder="https://meet…" class="input min-h-10 w-full min-w-0 py-1.5 text-sm sm:w-72">
                        <button class="btn-outline px-3">Save link</button>
                        <button name="provider" value="livekit" class="btn-ghost px-3">In-app call</button><button name="provider" value="zoom" class="btn-ghost px-3">Zoom</button><button name="provider" value="google_meet" class="btn-ghost px-3">Google Meet</button></form>
                        @if (\Illuminate\Support\Carbon::parse($b->start_utc, 'UTC')->isPast())
                            <form method="POST" action="{{ route('admin.ops.booking', $b->ref) }}" class="mt-2 flex flex-wrap items-center gap-2">@csrf @method('PUT')
                                <span class="text-sm text-ink-600">Close the consultation:</span>
                                <button name="status" value="completed" class="btn-ghost px-3" data-confirm="Mark this consultation as done? The customer is asked for a review and this cannot be undone.">Done</button>
                                <button name="status" value="no_show" class="btn-ghost px-3" data-confirm="Mark the customer as a no-show? This cannot be undone.">No-show</button></form>
                        @else<p class="mt-2 text-xs text-ink-600">Done / No-show appear once the consultation has started.</p>@endif
                        @if ($b->meeting_provider)<p class="mt-1 text-xs text-ink-600">{{ \App\Domain\Meetings\Meetings::PROVIDERS[$b->meeting_provider] ?? '' }}@if ($b->meeting_provider === 'livekit') · <a href="{{ route('call.join', $b->ref) }}">join</a> · <a href="{{ route('admin.ops.booking.calls', $b->ref) }}">call log{{ $b->call_events ? ' ('.$b->call_events.')' : '' }}</a>@endif</p>@endif
                        @if ($b->meeting_error)<p class="mt-1 text-xs text-danger-700">{{ $b->meeting_error }}</p>@endif
                        <details class="mt-2" @if (old('move_ref') === $b->ref) open @endif><summary class="cursor-pointer text-sm font-semibold text-gold-700">Move / serve today</summary>
                            <form method="POST" action="{{ route('admin.ops.booking.move', $b->ref) }}" class="mt-3 max-w-lg space-y-3 rounded-xl border border-ink-200 bg-ivory-50 p-3">@csrf
                                <input type="hidden" name="move_ref" value="{{ $b->ref }}">
                                <div><label class="field-label" for="mv-{{ $b->id }}">New date and time (IST)</label>
                                <input id="mv-{{ $b->id }}" type="datetime-local" name="start_local" value="{{ old('move_ref') === $b->ref ? old('start_local') : now('Asia/Kolkata')->addMinutes(30)->format('Y-m-d\TH:i') }}" min="{{ now('Asia/Kolkata')->format('Y-m-d\TH:i') }}" class="input w-full">
                                </div>
                                <div><label class="field-label" for="mn-{{ $b->id }}">Note for the customer (optional)</label>
                                <input id="mn-{{ $b->id }}" name="note" maxlength="300" value="{{ old('move_ref') === $b->ref ? old('note') : '' }}" placeholder="As discussed on the phone, Acharya Ji will see you today." class="input w-full"></div>
                                <div class="flex flex-wrap gap-2">
                                    <button name="when" value="time" class="btn-outline px-3">Move to this time</button>
                                    <button name="when" value="now" class="btn-primary px-3">Start now</button>
                                </div>
                                <p class="text-xs text-ink-600">Agree the new time with the customer first. Office hours, leave days and the 24-hour rule do not apply here; another booking at the same time does. The customer gets a notification and an email, and the app shows the new time.</p>
                                @if (old('move_ref') === $b->ref)@error('start_local')<p class="field-error" role="alert">{{ $message }}</p>@enderror @endif
                            </form>
                        </details>@endcan
                        @if ($b->moved_from_utc)<p class="mt-1 text-xs text-ink-600">Moved by the team (was {{ \Illuminate\Support\Carbon::parse($b->moved_from_utc, 'UTC')->tz('Asia/Kolkata')->format('D d M, g:i A') }})</p>@endif</div></li>
                @empty<li class="card py-8 text-center text-ink-600">No upcoming bookings.</li>@endforelse</ul>
            @if ($recentCalls->isNotEmpty())
                <h2 class="mt-8 text-base">In-app calls, last 14 days</h2>
                <div class="table-wrap mt-3" role="region" aria-label="Recent calls" tabindex="0"><table class="table">
                    <thead><tr><th scope="col">Booking (IST)</th><th scope="col">Customer</th><th scope="col">Drops</th><th scope="col">Camera / mic problems</th><th scope="col"></th></tr></thead>
                    <tbody>@foreach ($recentCalls as $c)<tr>
                        <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($c->start_utc, 'UTC')->tz('Asia/Kolkata')->format('D d M, g:i A') }}</td><td>{{ $c->customer }}</td>
                        <td @class(['text-danger-700 font-semibold' => $c->drops > 0])>{{ $c->drops }}</td><td @class(['text-danger-700 font-semibold' => $c->problems > 0])>{{ $c->problems }}</td>
                        <td><a href="{{ route('admin.ops.booking.calls', $c->ref) }}">Call log</a></td></tr>@endforeach</tbody>
                </table></div>
            @endif
        </section>
        <section class="space-y-6">
            <div class="card p-5"><h2 class="text-base">Working hours (IST)</h2>
                <ul class="mt-3 space-y-2 text-sm">@forelse ($rules as $r)<li class="flex items-center justify-between gap-2"><span>{{ $days[$r->weekday] }} {{ substr($r->start_local, 0, 5) }}–{{ substr($r->end_local, 0, 5) }} · {{ $r->slot_minutes }} min</span>
                    @can('bookings.manage')<form method="POST" action="{{ route('admin.ops.rule.delete', $r->id) }}" data-confirm="Remove these working hours? Existing bookings are not affected.">@csrf @method('DELETE')<button class="btn-ghost px-2 text-danger-700">Remove</button></form>@endcan</li>
                @empty<li class="text-ink-600">No hours set — customers cannot book online until you add hours.</li>@endforelse</ul>
                @can('bookings.manage')<form method="POST" action="{{ route('admin.ops.rule') }}" class="mt-4 grid grid-cols-2 gap-2">@csrf
                    <x-select name="weekday" label="Day" :options="$days" /><x-select name="slot_minutes" label="Slot" :options="[30 => '30 min', 15 => '15 min', 45 => '45 min', 60 => '60 min']" />
                    <x-field name="start_local" label="From" type="time" value="08:00" /><x-field name="end_local" label="To" type="time" value="12:00" />
                    <button class="btn-primary col-span-2">Add hours</button></form>@endcan
            </div>
            <div class="card p-5"><h2 class="text-base">Leave days</h2>
                <ul class="mt-2 space-y-1 text-sm">@forelse ($leave as $l)<li class="flex items-center justify-between gap-2"><span>{{ \Illuminate\Support\Carbon::parse($l->date)->format('D, d M Y') }} {{ $l->reason }}</span>
                    @can('bookings.manage')<form method="POST" action="{{ route('admin.ops.leave.delete', $l->id) }}" data-confirm="Remove this leave day? Customers can book that day again.">@csrf @method('DELETE')<button class="btn-ghost px-2 text-danger-700">Remove</button></form>@endcan</li>@empty<li class="text-ink-600">None.</li>@endforelse</ul>
                @can('bookings.manage')<form method="POST" action="{{ route('admin.ops.leave') }}" class="mt-3 grid grid-cols-2 gap-2">@csrf<x-field name="date" label="Date" type="date" /><x-field name="reason" label="Reason" /><button class="btn-outline col-span-2">Add leave day</button></form>@endcan
            </div>
        </section>
    </div>
</x-layouts.admin>
