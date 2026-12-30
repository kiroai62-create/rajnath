<x-layouts.admin title="Enquiries">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav aria-label="Filter by status"><ul class="flex flex-wrap gap-2">
            @foreach (['new' => 'New', 'contacted' => 'Contacted', 'closed' => 'Closed', 'spam' => 'Spam', 'all' => 'All'] as $k => $l)
                <li><a href="{{ route('admin.enquiries.index', ['status' => $k, 'source' => $source ?: null]) }}" @class(['btn px-4', 'bg-ink-900 text-white' => $status === $k, 'border border-ink-200 bg-white text-ink-800' => $status !== $k]) @if ($status === $k) aria-current="page" @endif>{{ $l }}@if ($k !== 'all') ({{ $counts[$k] ?? 0 }})@endif</a></li>
            @endforeach
        </ul></nav>
        @can('bookings.manage')<a href="{{ route('admin.enquiries.export', ['status' => $status, 'source' => $source ?: null]) }}" class="btn-outline">Export CSV</a>@endcan
    </div>
    <nav aria-label="Filter by source" class="mt-3"><ul class="flex flex-wrap gap-2 text-sm">
        <li><a href="{{ route('admin.enquiries.index', ['status' => $status]) }}" @class(['chip', 'bg-ink-900 text-white' => $source === ''])>All sources</a></li>
        @foreach ($sources as $k => $l)
            <li><a href="{{ route('admin.enquiries.index', ['status' => $status, 'source' => $k]) }}" @class(['chip', 'bg-ink-900 text-white' => $source === $k])>{{ $l }} ({{ $bySource[$k] ?? 0 }} in 30 days)</a></li>
        @endforeach
    </ul></nav>
    @can('bookings.manage')
    <details class="card mt-4 p-4">
        <summary class="cursor-pointer font-medium">Add a lead (Justdial, phone call, walk-in)</summary>
        <form method="POST" action="{{ route('admin.enquiries.lead') }}" class="mt-3 grid gap-3 md:grid-cols-3">
            @csrf
            <x-select name="source" label="Source" :options="['justdial' => 'Justdial', 'phone' => 'Phone call', 'walk_in' => 'Walk-in', 'whatsapp' => 'WhatsApp', 'other' => 'Other']" />
            <x-field name="name" label="Name" required />
            <x-field name="phone" label="Mobile number" type="tel" required />
            <x-field name="category" label="Looking for (service)" />
            <x-field name="lead_id" label="Justdial lead id (optional)" />
            <x-field name="message" label="Note" />
            <div class="md:col-span-3"><button class="btn-primary">Add lead</button> <span class="text-xs text-ink-600">The AI greets them on WhatsApp, answers questions and can book the service there.</span></div>
        </form>
    </details>
    @endcan
    <div class="table-wrap mt-5" role="region" aria-label="Enquiries" tabindex="0">
        <table class="table">
            <thead><tr><th scope="col">Received (IST)</th><th scope="col">Name</th><th scope="col">Service</th><th scope="col">Source</th><th scope="col">Phone</th><th scope="col">Status</th></tr></thead>
            <tbody>
            @forelse ($list as $e)
                <tr>
                    <td class="whitespace-nowrap">{{ $e->created_at->tz('Asia/Kolkata')->format('d M, g:i A') }}</td>
                    <td><a href="{{ route('admin.enquiries.show', $e) }}" class="font-medium">{{ $e->name }}</a></td>
                    <td>{{ $e->offering?->t()?->title ?? 'General' }}</td>
                    <td><span @class(['badge-gold' => $e->source === 'justdial', 'badge-success' => $e->source === 'whatsapp', 'badge-ink' => ! in_array($e->source, ['justdial', 'whatsapp'])])>{{ $e->sourceLabel() }}</span></td>
                    <td class="whitespace-nowrap">{{ \App\Support\Logging\Redactor::mask($e->phone_e164) }}</td>
                    <td><span class="badge-ink">{{ \App\Models\Enquiry::STATUSES[$e->status] }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-8 text-center text-ink-600">No enquiries here.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $list->links() }}</div>
</x-layouts.admin>
