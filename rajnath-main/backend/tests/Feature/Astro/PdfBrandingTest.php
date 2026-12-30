<?php

namespace Tests\Feature\Astro;

use App\Models\ToolRun;
use App\Models\User;
use App\Support\Pdf\Documents;
use App\Support\Pdf\Pdf;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** Every PDF (free tools, reports, palmistry) names the website, its address and the app, and offers the next step. */
class PdfBrandingTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    public function test_free_tool_pdf_has_website_app_and_consultation_buttons(): void
    {
        $this->syncRbac();
        $this->mock(Pdf::class, fn (MockInterface $m) => $m->shouldReceive('render')->andReturnUsing(fn (string $html) => '%PDF-1.4 '.$html));
        app(SettingsRepository::class)->set('app.store_name', 'Astro Rajnath Jha <App>');
        $res = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'])->post(route('tools.compute', 'numerology'), ['name' => 'Ravi Kumar', 'birth_date' => '1990-05-14'])->assertOk();
        $this->assertSame(1, ToolRun::count());
        $html = $this->get($res->viewData('pdfUrl'))->assertOk()->getContent();
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        $this->assertStringContainsString('Your next step', $html);
        $this->assertStringContainsString('Book a consultation with Acharya Ji', $html);
        $this->assertStringContainsString('href="'.e(route('services.index').'?utm_source=pdf&utm_medium=numerology&utm_campaign=pdf-cta&utm_content=consultation').'"', $html, 'no live consultation offering: the services list');
        $this->assertStringContainsString('https://wa.me/919835258203?', $html);
        $this->assertStringContainsString('https://play.google.com/store/apps/details?id=com.astrorajnathjha.app', $html);
        $this->assertStringContainsString('Astro Rajnath Jha &lt;App&gt;', $html);
        $this->assertStringContainsString('>'.$host.'</a>', $html);
        // Running footer on every page; admin text cannot close the <style> element.
        $this->assertStringContainsString('@bottom-left { content: "Astro Rajnath Jha · '.$host.' · Astro Rajnath Jha \3C App\3E  on Google Play"', $html);
        $this->assertStringNotContainsString('<App>', $html);
        $this->assertStringContainsString('counter(pages)', $html);

        // The buttons can be switched off per template; the website and app line stays.
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->put(route('admin.pdf-templates.update', 'numerology'), ['enabled' => '1', 'accent' => '#7a1f2b', 'paper' => 'A4', 'show_cta' => '0', 'show_contact' => '1'])->assertRedirect();
        $html = $this->get($res->viewData('pdfUrl'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Your next step', $html);
        $this->assertStringContainsString('>'.$host.'</a>', $html);
    }

    public function test_report_and_palm_pdfs_carry_the_same_branding_in_their_language(): void
    {
        $u = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => 'paid', 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(8), 'paid_at' => now(), 'snapshot' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $job = (object) ['offering_slug' => 'career-report', 'language' => 'hi', 'subjects' => json_encode([['name' => 'Ravi']]), 'chart' => null,
            'sections' => json_encode(['tenth' => 'दशम भाव मजबूत है।']), 'completed_at' => now(), 'order_id' => $orderId];
        $html = app(Documents::class)->reportHtml($job);
        $this->assertStringContainsString('आचार्य जी से परामर्श बुक करें', $html);
        $this->assertStringContainsString('utm_medium=career-report', $html);
        $this->assertStringContainsString('गूगल प्ले', $html);

        $palm = app(Documents::class)->palmHtml((object) ['report' => json_encode(['overview' => 'Clear lines.']), 'completed_at' => now()]);
        $this->assertStringContainsString('Book a consultation with Acharya Ji', $palm);
        $this->assertStringContainsString('utm_medium=palmistry', $palm);
    }

    public function test_the_branded_pdf_prints_with_chromium(): void
    {
        if (! app(Pdf::class)->available()) {
            $this->markTestSkipped('Chromium not installed (PDF_CHROME_BINARY).');
        }
        $palm = app(Documents::class)->palmHtml((object) ['report' => json_encode(['overview' => str_repeat('Clear lines. ', 400)]), 'completed_at' => now()]);
        $pdf = app(Pdf::class)->render($palm);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2, preg_match_all('#/Type\s*/Page\b#', $pdf), 'several pages, each with the running footer');
    }
}
