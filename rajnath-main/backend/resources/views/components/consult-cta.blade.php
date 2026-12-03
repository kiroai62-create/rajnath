@props(['except' => null])
{{-- "Book a consultation with Acharya Ji" band shown at the end of every service, tool and reading page. --}}
@php
    $slug = 'consultation-with-acharya-ji';
    $exists = $except !== $slug && \Illuminate\Support\Facades\Cache::remember('cta.consult.exists', 600, fn () => \Illuminate\Support\Facades\DB::table('offerings')->where('slug', $slug)->where('status', 'active')->exists());
@endphp
@if ($exists)
    <section {{ $attributes->merge(['class' => 'bg-cosmic stars relative overflow-hidden rounded-3xl p-6 text-white sm:p-8']) }} aria-labelledby="consult-cta-h">
        <div class="relative flex flex-col items-start justify-between gap-4 md:flex-row md:items-center">
            <div>
                <h2 id="consult-cta-h" class="text-xl text-white">{{ __('Talk to Acharya Ji personally') }}</h2>
                <p class="mt-1 max-w-2xl text-sm text-white/80">{{ __('Book a live consultation (video, audio or in person in Patna) for a detailed reading of your chart and clear remedies.') }}</p>
            </div>
            <a href="{{ route('services.show', $slug) }}" class="btn-gold shrink-0">{{ __('Book consultation') }}</a>
        </div>
    </section>
@endif
