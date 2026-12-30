<x-layouts.admin title="Audit integrity">
    <div class="card max-w-xl p-6" role="status">
        @if ($result['ok'])
            <p class="badge-success">Chain intact</p>
            <p class="mt-3 text-sm">All {{ number_format($result['checked']) }} records verified, from the first record to the last one written. No record was altered, removed or inserted out of order since it was written.</p>
            <p class="mt-2 text-xs text-ink-600">This check uses the database itself: someone able to rewrite the whole database could also rewrite this chain. Older records, written before the browser (user agent) column was added to the check, do not cover that column.</p>
        @else
            <p class="badge-danger">Chain broken</p>
            @if (! empty($result['tail_missing']))
                <p class="mt-3 text-sm">The {{ number_format($result['checked']) }} records present are linked correctly, but the chain does not end at the last record written (#{{ $result['broken_at'] }}). The newest records were removed or replaced. Treat this as a security incident (see docs/security/incident-response.md).</p>
            @else
                <p class="mt-3 text-sm">Verification failed at record #{{ $result['broken_at'] }} after {{ $result['checked'] }} valid records. Treat this as a security incident (see docs/security/incident-response.md).</p>
            @endif
        @endif
        <a href="{{ route('admin.audit.index') }}" class="btn-outline mt-5">Back to audit log</a>
    </div>
</x-layouts.admin>
