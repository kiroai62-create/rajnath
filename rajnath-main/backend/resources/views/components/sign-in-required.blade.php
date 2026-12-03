@props(['message' => null])
{{-- Shown instead of a form when the visitor is not signed in: every enquiry, puja request,
     booking and AI chat needs a mobile number verified by a one-time code. --}}
<div {{ $attributes->merge(['class' => 'rounded-2xl border border-gold-200 bg-gold-50 p-5 text-sm']) }}>
    <p class="font-semibold text-ink-900">{{ __('Verify your mobile number to continue') }}</p>
    <p class="mt-1 text-ink-700">{{ $message ?? __('Sign in with a one-time code (OTP). It takes less than a minute, and your details are filled in automatically next time.') }}</p>
    <a href="{{ route('account.sign-in', ['next' => '/'.ltrim(request()->path(), '/')]) }}" class="btn-primary mt-3">{{ __('Sign in with OTP') }}</a>
</div>
