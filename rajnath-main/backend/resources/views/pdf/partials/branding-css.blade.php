{{--
    Running footer on every page (CSS @page margin boxes, plain text) and the styles of the closing "next step" block.
    $b = App\Support\Pdf\PdfBranding::for(), $accent = colour. Text comes from admin settings, so it is escaped for CSS.
--}}
@php
    $cssText = fn (string $t) => '"'.str_replace(['\\', '"', '<', '>', "\n", "\r"], ['\\\\', '\\"', '\\3C ', '\\3E ', ' ', ' '], $t).'"';
    $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($accent ?? '')) ? $accent : '#b8891d';
@endphp
    @page {
        @bottom-left { content: {!! $cssText(\App\Support\Pdf\PdfBranding::pageFooter($b)) !!}; font-family: "Noto Sans", "DejaVu Sans", Arial, sans-serif; font-size: 7.5pt; color: #555c7a; }
        @bottom-right { content: "Page " counter(page) " of " counter(pages); font-family: "Noto Sans", "DejaVu Sans", Arial, sans-serif; font-size: 7.5pt; color: #555c7a; }
    }
    .cta { margin-top: 18pt; padding: 12pt 14pt; border: 1.5pt solid {{ $accent }}; border-radius: 10pt; background: {{ $accent }}0f; break-inside: avoid; }
    .cta-title { font-size: 13pt; font-weight: 700; margin: 0 0 3pt; color: #141a3c; }
    .cta-text { font-size: 10pt; margin: 0 0 8pt; color: #2b3152; }
    .cta-buttons { display: flex; flex-wrap: wrap; gap: 6pt; margin: 0 0 8pt; }
    .cta-btn { display: inline-block; padding: 6pt 11pt; border-radius: 999pt; border: 1pt solid {{ $accent }}; color: #141a3c; font-size: 9.5pt; font-weight: 700; text-decoration: none; background: #fff; }
    .cta-btn.primary { background: {{ $accent }}; color: #fff; }
    .brandline { margin-top: 10pt; padding-top: 6pt; border-top: 1px solid #e3e5ef; font-size: 8.5pt; color: #555c7a; }
    .brandline a { color: #141a3c; font-weight: 700; text-decoration: none; }
