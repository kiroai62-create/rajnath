<?php

namespace Tests\Feature\Website;

use App\Domain\Analytics\Tracker;
use App\Models\ToolRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Free-tool numbers count only people, and junk bots, scanners and probes are refused (search and AI crawlers pass). */
class BotTrafficTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    public function test_a_calculation_counts_only_after_the_same_browser_showed_a_real_page(): void
    {
        $page = $this->withHeaders(['User-Agent' => self::PHONE])->get('/tools/numerology')->assertOk();
        $vid = $page->getCookie(Tracker::VISITOR_COOKIE)->getValue();
        preg_match('/<meta name="arj-pv" content="([A-Za-z0-9]{32})">/', (string) $page->getContent(), $m);

        $this->withCookie(Tracker::VISITOR_COOKIE, $vid)->post(route('tools.compute', 'numerology'), ['name' => 'Ravi Kumar', 'birth_date' => '1990-05-14'])->assertOk();
        $this->assertNull(ToolRun::firstOrFail()->verified_at, 'no confirmed page view yet: not counted');
        $this->assertSame(0, DB::table('analytics_events')->where('type', 'tool_run')->count());

        $this->withCookie(Tracker::VISITOR_COOKIE, $vid)->post(route('analytics.event'), ['type' => 'pageview', 'pv' => $m[1], 'path' => '/tools/numerology'])->assertNoContent();
        $this->assertNotNull(ToolRun::firstOrFail()->verified_at);
        $this->assertSame(1, DB::table('analytics_events')->where('type', 'tool_run')->count());
    }

    public function test_known_bots_and_cookie_less_scripts_never_make_counted_runs(): void
    {
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)'])
            ->post(route('tools.compute', 'numerology'), ['name' => 'Bot', 'birth_date' => '1990-05-14'])->assertOk();
        $this->assertSame(0, ToolRun::count());

        $this->flushHeaders();
        $this->withHeaders(['User-Agent' => self::PHONE])->post(route('tools.compute', 'numerology'), ['name' => 'Script', 'birth_date' => '1990-05-14'])->assertOk();
        $this->assertSame(0, ToolRun::whereNotNull('verified_at')->count());
        $this->travel(2)->days();
        \App\Domain\Analytics\ToolHistory::purgeUnverified();
        $this->assertSame(0, ToolRun::count());
    }

    public function test_bad_bots_scanners_and_probes_are_refused_but_search_and_ai_crawlers_pass(): void
    {
        config(['security.guard_traffic' => true]);
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/faq')->assertOk();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot'])->get('/faq')->assertOk();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)'])->get('/faq')->assertForbidden();
        $this->withHeaders(['User-Agent' => 'python-requests/2.32.3'])->get('/faq')->assertForbidden();
        // Claims to be Googlebot but does not come from Google's network.
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])->get('/faq')->assertForbidden();
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/.env')->assertNotFound();
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/wp-login.php')->assertNotFound();
        // Webhooks and health checks are never blocked.
        $this->withHeaders(['User-Agent' => 'curl/8.5'])->get('/up')->assertOk();
    }

    public function test_repeated_probes_block_the_address_for_an_hour(): void
    {
        config(['security.guard_traffic' => true]);
        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders(['User-Agent' => self::PHONE])->get('/.git/config')->assertNotFound();
        }
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/faq')->assertForbidden();
    }
}
