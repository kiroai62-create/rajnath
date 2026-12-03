<x-layouts.public :title="__('Sign in')" robots="noindex,follow" :jsonld="false">
    <div class="container-page grid items-center gap-10 py-12 md:grid-cols-2">
        <div class="card mx-auto w-full max-w-md p-6 sm:p-8">
            <h1 class="text-2xl">{{ __('Sign in or create an account') }}</h1>
            @if ($method === 'sms')
                <p class="mt-2 text-sm text-ink-600">{{ __('Enter your mobile number. We will send a 6-digit code by SMS — no password needed.') }}</p>
            @else
                <p class="mt-2 text-sm text-ink-600">{{ __('Enter your mobile number and email. We will email you a 6-digit code — no password needed.') }}</p>
            @endif
            <form method="POST" action="{{ route('account.sign-in') }}" class="mt-6 space-y-4" novalidate>
                @csrf
                <input type="hidden" name="method" value="{{ $method }}">
                <x-field name="phone" type="tel" :label="__('Mobile number (WhatsApp)')" autocomplete="tel" inputmode="tel" required autofocus placeholder="98xxxxxxxx" :hint="__('10 digits, or with country code like +44…')" />
                @if ($method === 'email')
                    <x-field name="email" type="email" :label="__('Email address')" autocomplete="email" required placeholder="you@example.com" :hint="__('Your sign-in code is sent here.')" />
                @else
                    <x-field name="email" type="email" :label="__('Email address (optional)')" autocomplete="email" placeholder="you@example.com" :hint="__('For booking confirmations and reports by email.')" />
                @endif
                <div class="rounded-2xl bg-emerald-50 p-4 ring-1 ring-emerald-200">
                    <label class="flex items-start gap-2 text-sm">
                        <input type="hidden" name="whatsapp" value="0">
                        <input type="checkbox" name="whatsapp" value="1" class="mt-1 size-4 accent-emerald-700" @checked(old('whatsapp', '1') === '1')>
                        <span><strong>{{ __('Get updates on WhatsApp') }}</strong><br>
                            <span class="text-ink-700">{{ __('Booking confirmations, report-ready alerts, payment links and reminders will come on WhatsApp to the mobile number above. You can stop them any time from your profile.') }}</span></span>
                    </label>
                </div>
                <button class="btn-primary w-full">{{ __('Send code') }}</button>
            </form>
            <p class="mt-5 text-xs text-ink-600">
                @if ($method === 'sms')
                    <a href="{{ route('account.sign-in', ['with' => 'email']) }}">{{ __('Get the code by email instead') }}</a> ·
                @elseif ($smsAvailable)
                    <a href="{{ route('account.sign-in') }}">{{ __('Get the code by SMS instead') }}</a> ·
                @endif
                {{ __('Lost access to your number or email?') }} <a href="{{ route('contact') }}">{{ __('Contact us') }}</a>.
            </p>
        </div>
        <div class="hidden md:block">
            <x-framed-photo src="images/owner/writing-red-480.jpg" alt="Acharya Ji preparing a kundali" ratio="3/4" class="mx-auto w-full max-w-sm rounded-[var(--radius-card)] shadow-[var(--shadow-card)]" />
        </div>
    </div>
</x-layouts.public>
