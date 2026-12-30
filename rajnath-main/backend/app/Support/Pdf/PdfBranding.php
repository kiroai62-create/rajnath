<?php

namespace App\Support\Pdf;

use App\Support\AppConfig;
use App\Support\Business;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What every PDF carries at the bottom: the website name and address, the Android app's name and link, and the
 * "next step" buttons (book a consultation, ask on WhatsApp, all services, get the app). Links carry utm tags so
 * Analytics shows how many visits came from PDFs. Business details come from Admin › Settings; the app name and
 * link from Admin › Mobile app.
 */
class PdfBranding
{
    /** Offering opened by "Book a consultation" when it is live. */
    public const CONSULTATION_SLUG = 'consultation-with-acharya-ji';

    public function __construct(private SettingsRepository $settings, private Business $business, private AppConfig $app) {}

    /**
     * @param  string  $kind  what the PDF is (tool slug, "report", "palm", "invoice"); used in the utm tags
     * @return array{site: string, url: string, host: string, app_name: string, app_url: string, phone: ?string, email: ?string, practitioner: string,
     *               ctas: list<array{label: string, label_hi: string, url: string, primary: bool}>}
     */
    public function for(string $kind): array
    {
        $kind = preg_replace('/[^a-z0-9-]/', '', strtolower($kind)) ?: 'document';
        $base = rtrim((string) config('app.url'), '/');
        $utm = fn (string $url, string $content) => $url.(str_contains($url, '?') ? '&' : '?').http_build_query(['utm_source' => 'pdf', 'utm_medium' => $kind, 'utm_campaign' => 'pdf-cta', 'utm_content' => $content]);
        $site = $this->business->name();
        $appName = trim((string) $this->app->get('store_name', '')) ?: $site.' app';
        $appUrl = (string) $this->app->get('update_url', 'https://play.google.com/store/apps/details?id=com.astrorajnathjha.app');
        $wa = preg_replace('/\D/', '', (string) ($this->business->whatsapp() ?: $this->business->phone()));

        $ctas = [['label' => 'Book a consultation with Acharya Ji', 'label_hi' => 'आचार्य जी से परामर्श बुक करें', 'url' => $utm($this->consultationUrl(), 'consultation'), 'primary' => true]];
        if ($wa !== '') {
            $ctas[] = ['label' => 'Ask on WhatsApp', 'label_hi' => 'व्हाट्सऐप पर पूछें', 'url' => 'https://wa.me/'.$wa.'?'.http_build_query(['text' => 'Namaste, I read my '.str_replace('-', ' ', $kind).' PDF from '.$site.' and would like guidance.']), 'primary' => false];
        }
        $ctas[] = ['label' => 'All services & detailed reports', 'label_hi' => 'सभी सेवाएँ और विस्तृत रिपोर्ट', 'url' => $utm(route('services.index'), 'services'), 'primary' => false];
        if (str_starts_with($appUrl, 'https://')) {
            $ctas[] = ['label' => 'Get the '.$appName, 'label_hi' => $appName.' डाउनलोड करें', 'url' => $appUrl, 'primary' => false];
        }

        return [
            'site' => $site, 'url' => $base, 'host' => (string) (parse_url($base, PHP_URL_HOST) ?: $base), 'app_name' => $appName, 'app_url' => $appUrl,
            'phone' => $this->business->phone(), 'email' => $this->business->email(), 'practitioner' => $this->business->practitioner(), 'ctas' => $ctas,
            'website_url' => $utm($base.'/', 'website'),
        ];
    }

    /** The consultation page when that service is live, else the services list. */
    private function consultationUrl(): string
    {
        try {
            if (DB::table('offerings')->where('slug', self::CONSULTATION_SLUG)->where('status', 'active')->exists()) {
                return route('services.show', self::CONSULTATION_SLUG);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return route('services.index');
    }

    /** Text of the running footer printed at the bottom of every page (CSS @page margin box, plain text only). */
    public static function pageFooter(array $b): string
    {
        return $b['site'].' · '.$b['host'].' · '.$b['app_name'].' on Google Play';
    }
}
