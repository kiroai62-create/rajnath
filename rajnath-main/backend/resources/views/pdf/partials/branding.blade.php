{{--
    Closing block of every PDF: "next step" buttons (clickable in the PDF) and the website, app and contact line.
    $b = App\Support\Pdf\PdfBranding::for(); $cta = show the buttons (false on invoices); $hi = Hindi labels;
    $ctaTitle / $ctaText = optional own wording (PDF templates).
--}}
@php $hi = $hi ?? false; @endphp
@if ($cta ?? true)
    <section class="cta">
        <p class="cta-title">{{ $ctaTitle ?? ($hi ? 'आगे का मार्गदर्शन' : 'Your next step') }}</p>
        <p class="cta-text">{{ $ctaText ?? ($hi ? $b['practitioner'].' से व्यक्तिगत परामर्श लें, या अपनी कुंडली पर आधारित विस्तृत रिपोर्ट मँगवाएँ।' : 'Speak to '.$b['practitioner'].' for a personal reading of your chart, or order a detailed written report.') }}</p>
        <div class="cta-buttons">
            @foreach ($b['ctas'] as $c)<a class="cta-btn{{ $c['primary'] ? ' primary' : '' }}" href="{{ $c['url'] }}">{{ $hi ? $c['label_hi'] : $c['label'] }}</a>@endforeach
        </div>
    </section>
@endif
<div class="brandline">
    <a href="{{ $b['website_url'] }}">{{ $b['site'] }}</a> · <a href="{{ $b['website_url'] }}">{{ $b['host'] }}</a>
    · {{ $hi ? 'ऐप' : 'App' }}: <a href="{{ $b['app_url'] }}">{{ $b['app_name'] }}</a> ({{ $hi ? 'गूगल प्ले' : 'Google Play' }})
    @if (($showContact ?? true) && $b['phone']) · {{ $b['phone'] }}@endif @if (($showContact ?? true) && $b['email']) · {{ $b['email'] }}@endif
</div>
