<x-layouts.admin title="WhatsApp inbox">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <form method="GET" class="flex flex-wrap items-end gap-2">
            <x-field name="q" label="Search name or number" :value="$q" />
            <x-select name="filter" label="Show" :value="$filter" :options="['all' => 'All chats', 'unread' => 'Unread', 'person' => 'Needs a person', 'pending' => 'Waiting for details', 'open' => 'Open', 'resolved' => 'Done', 'aioff' => 'AI paused']" />
            <button class="btn-outline">Filter</button>
        </form>
        <p class="text-sm">@if ($available)<span class="badge-success">WhatsApp connected</span>@else<span class="badge-danger">WhatsApp not connected</span> @can('providers.manage')<a href="{{ route('admin.whatsapp.edit') }}">Set up</a>@endcan @endif</p>
    </div>
    <ul class="card mt-5 divide-y divide-ink-200/60">
        @forelse ($rows as $c)
            <li><a href="{{ route('admin.whatsapp.inbox.show', $c->id) }}" class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-ivory-50">
                <span class="min-w-0"><span class="font-medium">{{ $c->name ?: ($c->phone_e164 ?: 'WhatsApp customer') }}</span> <span class="text-xs text-ink-600">{{ $c->phone_e164 ?: 'number hidden' }}{{ $c->customer ? ' · account: '.$c->customer : '' }}</span>
                    <span class="block truncate text-sm text-ink-600">{{ \Illuminate\Support\Str::limit((string) $c->last_body, 110) }}</span></span>
                <span class="flex items-center gap-2 text-xs">
                    @if ($c->needs_person)<span class="badge-danger">needs a person</span>@endif
                    @if ($c->pending)<span class="badge-gold">collecting details</span>@endif
                    @if ($c->bot_paused)<span class="badge-ink">AI paused</span>@endif
                    @if ($c->status === 'resolved')<span class="badge-success">done</span>@endif
                    @if ($c->unread)<span class="badge-success">{{ $c->unread }} new</span>@endif
                    <span class="text-ink-600">{{ \Illuminate\Support\Carbon::parse($c->last_inbound_at ?? $c->updated_at)->diffForHumans() }}</span>
                </span></a></li>
        @empty
            <li class="p-4 text-sm text-ink-600">No WhatsApp chats yet.</li>
        @endforelse
    </ul>
    <div class="mt-4">{{ $rows->links() }}</div>
</x-layouts.admin>
