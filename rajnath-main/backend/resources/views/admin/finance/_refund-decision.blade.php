{{-- Approve / reject buttons for a refund awaiting a decision. The requester cannot approve their own refund. --}}
@if ($r->status === 'requested')
    @can('refunds.approve')
        <form method="POST" action="{{ route('admin.finance.refund.decide', $r->ref) }}" class="flex gap-2">@csrf
            @if ((int) $r->requested_by !== auth()->id())
                <button name="decision" value="approve" class="btn-primary px-3" data-confirm="Approve and send {{ \App\Support\Money::format((int) $r->amount_minor) }} to the {{ $r->destination === 'wallet' ? 'customer wallet' : 'original payment' }} now?">Approve</button>
            @endif
            <button name="decision" value="reject" class="btn-outline px-3" data-confirm="Reject this refund request?">Reject</button>
        </form>
        @if ((int) $r->requested_by === auth()->id())<p class="mt-1 text-xs text-ink-600">You asked for this refund, so someone else must approve it.</p>@endif
    @endcan
@endif
