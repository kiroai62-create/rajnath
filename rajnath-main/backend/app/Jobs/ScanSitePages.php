<?php

namespace App\Jobs;

use App\Domain\Translation\PageTranslator;
use App\Http\Controllers\Api\V1\AppStringsController;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * "Translate the whole website now": opens every page in the sitemap once in each language, so
 * all of its text is queued for AI translation before the first visitor arrives.
 */
class ScanSitePages implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    /** @param  list<string>  $locales */
    public function __construct(public array $locales = [], public int $maxPages = 400) {}

    public function handle(): void
    {
        $locales = array_values(array_diff($this->locales ?: SetLocale::enabled(), ['en']));
        if (! $locales) {
            return;
        }
        // The pages are opened through the HTTP kernel inside this long-lived worker: the worker's request and locale
        // are put back afterwards so later jobs never build links from the internal requests.
        $original = app()->bound('request') ? app('request') : null;
        $originalLocale = app()->getLocale();
        try {
            $paths = array_slice(self::paths(), 0, $this->maxPages);
            $kernel = app(Kernel::class);
            foreach ($locales as $locale) {
                foreach ($paths as $path) {
                    try {
                        $request = self::request($path, ['lang' => $locale]);
                        $response = $kernel->handle($request);
                        $kernel->terminate($request, $response);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
                // The mobile app's own screen text is translated with the website.
                AppStringsController::translate(app(PageTranslator::class), $locale);
                PageTranslator::kick($locale);
            }
        } finally {
            self::restore($original, $originalLocale);
        }
    }

    /** A GET request for a site path on the real site address (APP_URL), never http://localhost. */
    private static function request(string $path, array $query = []): Request
    {
        return Request::create(rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/'), 'GET', $query);
    }

    private static function restore(?Request $original, string $locale): void
    {
        if ($original) {
            app()->instance('request', $original);
        }
        app()->setLocale($locale);
        if (app()->runningInConsole()) {
            URL::forceRootUrl(rtrim((string) config('app.url'), '/'));
            if (str_starts_with((string) config('app.url'), 'https://')) {
                URL::forceScheme('https');
            }
        }
    }

    /** @return list<string> Website paths from the sitemap, home page first. */
    public static function paths(): array
    {
        $kernel = app(Kernel::class);
        $original = app()->bound('request') ? app('request') : null;
        $locale = app()->getLocale();
        try {
            $xml = (string) $kernel->handle(self::request('/sitemap.xml'))->getContent();
        } finally {
            self::restore($original, $locale);
        }
        preg_match_all('#<loc>\s*([^<]+?)\s*</loc>#', $xml, $m);
        $paths = ['/'];
        foreach ($m[1] as $url) {
            $path = parse_url(html_entity_decode($url), PHP_URL_PATH) ?: '/';
            if (! str_contains((string) parse_url(html_entity_decode($url), PHP_URL_QUERY), 'lang=')) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique([...$paths, '/puja', '/contact', '/tools', '/panchang']));
    }
}
