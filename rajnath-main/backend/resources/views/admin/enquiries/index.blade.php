<x-layouts.admin title="Enquiries & leads">
    @php
        $pct = fn ($a, $b) => $b ? round($a * 100 / $b).'%' : '—';
        $tabs = ['new' => 'New', 'contacted' => 'Contacted', 'interested' => 'Interested', 'booked' => 'Booked', 'lost' => 'Lost', 'closed' => 'Closed', 'spam' => 'Spam', 'all' => 'All'];
    @endphp
    {{-- Lead funnel, last 30 days --}}
    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5" aria-label="Leads in the last 30 days">
        <div class="stat"><p class="stat-label">Leads, 30 days</p><p class="stat-value">{{ number_format($stats['leads']) }}</p><p class="text-xs text-ink-600">Justdial: {{ number_format($justdial['leads']) }}</p></div>
        <div class="stat"><p class="stat-label">Replied on WhatsApp</p><p class="stat-value">{{ $pct($stats['replied'], $stats['leads']) }}</p><p class="text-xs text-ink-600">Justdial: {{ $pct($justdial['replied'], $justdial['leads']) }}</p></div>
        <div class="stat"><p class="stat-label">Booked</p><p class="stat-value">{{ $pct($stats['booked'], $stats['leads']) }}</p><p class="text-xs text-ink-600">{{ number_format($stats['booked']) }} leads paid for a service</p></div>
        <a href="{{ route('admin.enquiries.index', ['status' => 'to_call']) }}" class="stat no-underline hover:border-gold-500"><p class="stat-label">Call these leads</p><p @class(['stat-value', 'text-danger-700' => $stats['to_call'] > 0])>{{ number_format($stats['to_call']) }}</p><p class="text-xs text-ink-600">No reply after the WhatsApp reminders</p></a>
        <a href="{{ route('admin.enquiries.index', ['status' => 'due']) }}" class="stat no-underline hover:border-gold-500"><p class="stat-label">Reminder planned</p><p class="stat-value">{{ number_format($stats['due']) }}</p><p class="text-xs text-ink-600">Sent automatically on WhatsApp</p></a>
    </section>

    <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
        <nav aria-label="Filter by stage"><ul class="flex flex-wrap gap-2">
            @foreach ($tabs as $k => $l)
                <li><a href="{{ route('admin.enquiries.index', ['status' => $k, 'source' => $source ?: null]) }}" @class(['btn px-4', 'bg-ink-900 text-white' => $status === $k, 'border border-ink-200 bg-white text-ink-800' => $status !== $k]) @if ($status === $k) aria-current="page" @endif>{{ $l }}@if ($k !== 'all') ({{ $counts[$k] ?? 0 }})@endif</a></li>
            @endforeach
            @foreach (\App\Http\Controllers\Admin\EnquiryController::VIEWS as $k => $l)
                <li><a href="{{ route('admin.enquiries.index', ['status' => $k, 'source' => $source ?: null]) }}" @class(['btn px-4', 'bg-ink-900 text-white' => $status === $k, 'border border-gold-200 bg-gold-50 text-ink-800' => $status !== $k]) @if ($status === $k) aria-current="page" @endif>{{ $l }}</a></li>
            @endforeach
        </ul></nav>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.enquiries.settings') }}" class="btn-outline">Justdial &amp; follow-up settings</a>
            @can('bookings.manage')<a href="{{ route('admin.enquiries.export', ['status' => $status, 'source' => $source ?: null]) }}" class="btn-outline">Export CSV</a>@endcan
        </div>
    </div>
    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
        <nav aria-label="Filter by source"><ul class="flex flex-wrap gap-2 text-sm">
            <li><a href="{{ route('admin.enquiries.index', ['status' => $status]) }}" @class(['chip', 'bg-ink-900 text-white' => $source === ''])>All sources</a></li>
            @foreach ($sources as $k => $l)
                <li><a href="{{ route('admin.enquiries.index', ['status' => $status, 'source' => $k]) }}" @class(['chip', 'bg-ink-900 text-white' => $source === $k])>{{ $l }} ({{ $bySource[$k] ?? 0 }} in 30 days)</a></li>
            @endforeach
        </ul></nav>
        <form method="GET" action="{{ route('admin.enquiries.index') }}" class="flex gap-2" role="search">
            <input type="hidden" name="status" value="all">
            <label for="lead-q" class="sr-only">Find a lead</label>
            <input id="lead-q" name="q" value="{{ $q }}" placeholder="Name, mobile or lead id" class="input min-h-10 w-64">
            <button class="btn-outline min-h-10">Find</button>
        </form>
    </div>

    @can('bookings.manage')
    <div class="mt-4 grid gap-4 xl:grid-cols-2">
        <details class="card p-4" @if ($errors->has('phone') || $errors->has('name')) open @endif>
            <summary class="cursor-pointer font-medium">Add a lead (Justdial, phone call, walk-in)</summary>
            <form method="POST" action="{{ route('admin.enquiries.lead') }}" class="mt-3 grid gap-3 md:grid-cols-2">
                @csrf
                <x-select name="source" label="Source" :options="['justdial' => 'Justdial', 'phone' => 'Phone call', 'walk_in' => 'Walk-in', 'whatsapp' => 'WhatsApp', 'other' => 'Other']" />
                <x-field name="name" label="Name" required />
                <x-field name="phone" label="Mobile number" type="tel" required />
                <x-field name="category" label="Looking for (service)" />
                <x-field name="lead_id" label="Justdial lead id (optional)" />
                <x-field name="message" label="Note" />
                <div class="md:col-span-2"><button class="btn-primary">Add lead</button> <span class="text-xs text-ink-600">The AI greets them on WhatsApp, sends reminders until they reply, answers questions and can book the service there.</span></div>
            </form>
        </details>
        <details class="card p-4" @if ($errors->has('file')) open @endif>
            <summary class="cursor-pointer font-medium">Import leads from Justdial (Excel or CSV)</summary>
            <p class="mt-2 text-xs text-ink-600">In the Justdial business panel (JD Biz › Leads) download your leads as Excel, then upload the file here. Columns are recognised by their heading: Name, Mobile, Email, Category / Requirement, City, Area, Lead ID, Date. Leads already in the list are skipped. You can also paste rows copied from a sheet (with the heading row).</p>
            <form method="POST" action="{{ route('admin.enquiries.import') }}" enctype="multipart/form-data" class="mt-3 space-y-3">
                @csrf
                <div class="grid gap-3 md:grid-cols-2">
                    <x-select name="source" label="Source" :options="['justdial' => 'Justdial', 'phone' => 'Phone call', 'walk_in' => 'Walk-in', 'other' => 'Other']" />
                    <div><label for="f-file" class="field-label">File (.xlsx or .csv, up to 5 MB)</label><input id="f-file" type="file" name="file" accept=".xlsx,.csv,.txt" class="input">@error('file')<p class="field-error">{{ $message }}</p>@enderror</div>
                </div>
                <div><label for="f-rows" class="field-label">…or paste rows</label><textarea id="f-rows" name="rows" rows="3" class="input font-mono text-xs" placeholder="Name, Mobile, Category&#10;Ramesh Kumar, 9876543210, Astrologers"></textarea></div>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="greet" value="0"><input type="checkbox" name="greet" value="1" class="size-4 accent-ink-900" checked> Greet new leads on WhatsApp and start the reminders (only leads from the last 3 days; older ones are just saved)</label>
                <button class="btn-primary">Import</button>
            </form>
        </details>
    </div>
    @endcan

    <div class="table-wrap mt-5" role="region" aria-label="Enquiries and leads" tabindex="0">
        <table class="table">
            <thead><tr><th scope="col">Received (IST)</th><th scope="col">Name</th><th scope="col">Service</th><th scope="col">Source</th><th scope="col">Phone</th><th scope="col">Stage</th><th scope="col">WhatsApp follow-up</th></tr></thead>
            <tbody>
            @forelse ($list as $e)
                <tr>
                    <td class="whitespace-nowrap">{{ $e->created_at->tz('Asia/Kolkata')->format('d M, g:i A') }}</td>
                    <td><a href="{{ route('admin.enquiries.show', $e) }}" class="font-medium">{{ $e->name }}</a></td>
                    <td>{{ $e->offering?->t()?->title ?? 'General' }}</td>
                    <td><span @class(['badge-gold' => $e->source === 'justdial', 'badge-success' => $e->source === 'whatsapp', 'badge-ink' => ! in_array($e->source, ['justdial', 'whatsapp'])])>{{ $e->sourceLabel() }}</span></td>
                    <td class="whitespace-nowrap">{{ \App\Support\Logging\Redactor::mask($e->phone_e164) }}</td>
                    <td><span @class(['badge-success' => $e->status === 'booked', 'badge-gold' => $e->status === 'interested', 'badge-ink' => ! in_array($e->status, ['booked', 'interested'])])>{{ \App\Models\Enquiry::STATUSES[$e->status] ?? $e->status }}</span></td>
                    <td class="text-xs">
                        @if ($e->needs_call)<span class="badge-danger">call them</span>
                        @elseif ($e->replied_at)<span class="badge-success">replied {{ $e->replied_at->diffForHumans() }}</span>
                        @elseif ($e->automation_paused)<span class="badge-ink">paused</span>
                        @elseif ($e->next_follow_up_at)Reminder {{ $e->follow_up_step + 1 }} · {{ $e->next_follow_up_at->tz('Asia/Kolkata')->format('d M, g:i A') }}
                        @elseif ($e->follow_up_step)All {{ $e->follow_up_step }} reminders sent
                        @else<span class="text-ink-600">—</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="py-8 text-center text-ink-600">No enquiries here.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $list->links() }}</div>
</x-layouts.admin>
