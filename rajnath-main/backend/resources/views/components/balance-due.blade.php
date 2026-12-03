@props(['order', 'due', 'what' => 'report'])
{{-- Preview notice with the "Pay balance" button for work booked with an advance. --}}
<div {{ $attributes->merge(['class' => 'rounded-2xl border border-gold-300 bg-gold-50 p-5 print:hidden']) }}>
    <p class="font-semibold text-ink-900">{{ __('This is a preview') }}</p>
    <p class="mt-1 text-sm text-ink-700">{{ __('Your :what has been checked and approved by Acharya Ji\'s team. Pay the balance of :amount to read the complete :what and download the PDF.', ['what' => __($what), 'amount' => \App\Support\Money::format((int) $due)]) }}</p>
    <form method="POST" action="{{ route('checkout.balance', $order->ref) }}" class="mt-3 flex flex-wrap items-center gap-3">
        @csrf
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="use_wallet" value="1" class="size-4 accent-ink-900"> {{ __('Use my wallet balance') }}</label>
        <button class="btn-primary">{{ __('Pay balance :amount', ['amount' => \App\Support\Money::format((int) $due)]) }}</button>
    </form>
</div>
