<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * First line of defence, before sessions and routing:
 *
 *  - Search engines and AI answer engines (SEO, AEO, GEO) are welcome: Google, Bing, Apple, DuckDuckGo, Yandex,
 *    Baidu, GPTBot / ChatGPT, Claude, Perplexity, Amazon, Meta and link previews (WhatsApp, Telegram…). Bots
 *    that claim to be Google, Bing, Apple, Yandex or Baidu are checked with reverse + forward DNS, so a scraper
 *    cannot pass by copying their user agent.
 *  - Every other bot is refused: SEO scrapers (Ahrefs, Semrush…), vulnerability scanners, headless browsers and
 *    plain scripts (curl, python, Go…), and requests without a browser user agent.
 *  - Probes for files that do not exist here (.env, .git, wp-admin, *.php…) get a bare 404.
 *  - Each refused request is a strike for the IP address; 20 strikes in 10 minutes block the address for an
 *    hour. A very fast stream of requests from one address is slowed down (429) and counted too.
 *
 * Health checks, payment and WhatsApp webhooks, robots.txt and llms.txt are never blocked.
 */
class GuardTraffic
{
    /** Paths that must always work (monitors, provider webhooks, crawler instructions). */
    private const OPEN = ['up', 'ready', 'health', 'health/*', 'webhooks/*', 'robots.txt', 'llms.txt', 'llms-full.txt', '.well-known/*'];

    /** Search, AI answer engines and link previews. */
    private const GOOD = '/googlebot|google-inspectiontool|googleother|storebot-google|adsbot-google|mediapartners-google|apis-google|feedfetcher-google|google-read-aloud|'
        .'google-site-verification|google-safety|chrome-lighthouse|bingbot|bingpreview|msnbot|adidxbot|applebot|duckduckbot|duckassistbot|yandex(?:bot|images|mobilebot|metrika)|'
        .'baiduspider|yahoo! slurp|gptbot|oai-searchbot|chatgpt-user|claudebot|claude-user|claude-searchbot|anthropic-ai|perplexitybot|perplexity-user|amazonbot|'
        .'meta-externalagent|meta-externalfetcher|facebookexternalhit|facebookbot|whatsapp|twitterbot|linkedinbot|telegrambot|slackbot|discordbot|pinterest|'
        .'cohere-ai|mistralai-user|youbot|phindbot|ccbot|bravebot|ai2bot|duckduckgo-favicons/i';

    /** Crawlers whose identity is checked by DNS: user agent pattern => allowed host name endings. */
    private const VERIFY = [
        '/googlebot|google-inspectiontool|googleother|storebot-google|adsbot-google|mediapartners-google|apis-google|feedfetcher-google/i' => ['.googlebot.com', '.google.com', '.googleusercontent.com'],
        '/bingbot|msnbot|adidxbot|bingpreview/i' => ['.search.msn.com'],
        '/applebot/i' => ['.applebot.apple.com'],
        '/yandex/i' => ['.yandex.ru', '.yandex.net', '.yandex.com'],
        '/baiduspider/i' => ['.baidu.com', '.baidu.jp'],
    ];

    /** Scrapers, scanners, automation and script clients. */
    private const BAD = '/(?<!cu)bot\b|(?<!cu)bot[\/;)_-]|crawl|spider|scrap|archiver|ahrefs|semrush|mj12|dotbot|petalbot|bytespider|blexbot|dataforseo|serpstat|barkrowler|megaindex|'
        .'screaming frog|sitebulb|seokicks|linkdex|rogerbot|exabot|seznam|sogou|zoominfo|diffbot|imagesift|omgili|timpibot|velenpublic|'
        .'headless|phantomjs|puppeteer|playwright|selenium|webdriver|cypress|electron\/|'
        .'curl|wget|python|httpclient|httpx|aiohttp|okhttp|go-http|java\/|libwww|lwp-|guzzle|axios|node-fetch|undici|postman|insomnia|scrapy|mechanize|ruby|perl\/|'
        .'zgrab|masscan|nmap|nikto|sqlmap|nuclei|wpscan|acunetix|netsparker|nessus|openvas|dirbuster|gobuster|ffuf|feroxbuster|whatweb|httprobe|censys|shodan|'
        .'expanse|internet-measurement|leakix|odin\.|binaryedge|paloalto|fuzz|scan/i';

    /** Requests for files this site never serves (exploit and config probes). */
    private const PROBE = '#(^|/)(\.env|\.git|\.svn|\.hg|\.ds_store|\.aws|\.ssh|\.docker|\.vscode|\.idea|\.htaccess|\.htpasswd|wp-admin|wp-login|wp-content|wp-includes|wp-json|'
        .'wordpress|xmlrpc|phpmyadmin|pma|myadmin|adminer|cgi-bin|phpinfo|vendor/|actuator|server-status|telescope|_ignition|horizon|config\.(json|ya?ml|php)|'
        .'composer\.(json|lock)|package(-lock)?\.json|web\.config|docker-compose|id_rsa|backup|dump|\.sql$|\.bak$|\.old$|\.swp$|\.tar(\.gz)?$|\.7z$|\.rar$)#i';

    private const STRIKES = 20;

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('security.guard_traffic', true) || $request->is(...self::OPEN)) {
            return $next($request);
        }
        $ip = (string) $request->ip();
        if (Cache::has('guard:ban:'.$ip)) {
            return $this->refuse(403);
        }
        $path = '/'.ltrim($request->path(), '/');
        if (preg_match(self::PROBE, $path) || (str_ends_with(strtolower($path), '.php') && $path !== '/index.php')) {
            return $this->refuse(404, $ip, 2);
        }

        $ua = trim((string) $request->userAgent());
        if (preg_match(self::GOOD, $ua)) {
            if (! $this->verifiedCrawler($ua, $ip)) {
                return $this->refuse(403, $ip, 5);
            }
            // Crawlers get a higher limit, but a limit: most "good bot" names are not verified and anyone can send them.
            if (RateLimiter::tooManyAttempts('guard:bot:'.$ip, 600)) {
                return $this->refuse(429, $ip, 1);
            }
            RateLimiter::hit('guard:bot:'.$ip, 60);

            return $next($request);
        }
        // The app is "Dart/…"; everything else must look like a real browser.
        $app = str_starts_with($ua, 'Dart/') && $request->is('api/*');
        if (! $app && ($ua === '' || mb_strlen($ua) < 25 || ! preg_match('/mozilla\/|opera\//i', $ua) || preg_match(self::BAD, $ua))) {
            return $this->refuse(403, $ip, 1);
        }
        // About 4 requests a second, sustained for a minute, is more than any person browsing.
        if (RateLimiter::tooManyAttempts('guard:rate:'.$ip, 240)) {
            return $this->refuse(429, $ip, 1);
        }
        RateLimiter::hit('guard:rate:'.$ip, 60);

        return $next($request);
    }

    /** Google, Bing, Apple, Yandex and Baidu must come from their own networks; others pass by user agent. */
    private function verifiedCrawler(string $ua, string $ip): bool
    {
        foreach (self::VERIFY as $pattern => $hosts) {
            if (preg_match($pattern, $ua)) {
                return (bool) Cache::remember('guard:crawler:'.$ip, now()->addDay(), fn () => self::dnsMatches($ip, $hosts) ? 1 : 0);
            }
        }

        return true;
    }

    /** Reverse DNS of the IP ends with an allowed host, and that host resolves back to the same IP. */
    public static function dnsMatches(string $ip, array $endings): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $host = strtolower((string) @gethostbyaddr($ip));
        if ($host === '' || $host === $ip || ! collect($endings)->contains(fn ($e) => str_ends_with($host, $e))) {
            return false;
        }
        $ips = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')
            : (@gethostbynamel($host) ?: []);

        return in_array(inet_ntop((string) inet_pton($ip)), array_map(fn ($a) => inet_ntop((string) inet_pton($a)), $ips), true);
    }

    private function refuse(int $status, ?string $ip = null, int $strikes = 0): Response
    {
        if ($ip !== null && $strikes > 0) {
            $key = 'guard:strikes:'.$ip;
            Cache::add($key, 0, now()->addMinutes(10));
            if (Cache::increment($key, $strikes) >= self::STRIKES && Cache::add('guard:ban:'.$ip, 1, now()->addHour())) {
                Log::warning('guard: address blocked for an hour', ['ip' => $ip]);
            }
        }

        return response($status === 404 ? 'Not found' : ($status === 429 ? 'Too many requests' : 'Forbidden'), $status, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex',
        ] + ($status === 429 ? ['Retry-After' => '60'] : []));
    }
}
