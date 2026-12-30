<?php

namespace Tests\Feature\Accounts;

use App\Domain\Payments\Checkout;
use App\Domain\Payments\PaymentPlan;
use App\Domain\WhatsApp\FollowUps;
use App\Domain\WhatsApp\WhatsAppConfig;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsAppInbox;
use App\Http\Controllers\FileLinkController;
use App\Models\Enquiry;
use App\Models\Offering;
use App\Models\User;
use App\Support\Pdf\Documents;
use App\Support\Settings\SettingsRepository;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Audit E-03/F-H3 (signed PDF links), E-18, F-M5/I-M3 (enquiry follow-up), F-M6 (analytics), F-L1 (orders N+1),
 * F-L2 (error envelope), F-L3 (no-store) and E-15 (robots).
 */
class ApiHardeningTest extends TestCase
{
    use RefreshDatabase;

    private int $orderSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogueSeeder::class);
        $s = app(SettingsRepository::class);
        $s->set('payments.razorpay.key_id', 'rzp_test_'.str_repeat('A', 14));
        $s->set('payments.razorpay.key_secret', 'test_secret_abc', secret: true);
        Http::fake(['api.razorpay.com/v1/orders' => fn ($req) => Http::response(['id' => 'order_T'.(++$this->orderSeq), 'amount' => $req['amount'], 'status' => 'created'], 200)]);
    }

    private function customer(?string $phone = null): User
    {
        $u = new User(['name' => 'Api', 'email' => 'api'.uniqid().'@example.com', 'phone_e164' => $phone]);
        $u->email_verified_at = now();
        $u->save();

        return $u;
    }

    private function paidOrder(User $u, int $balanceDue = 0): object
    {
        $v = Offering::where('slug', 'janma-kundali-reading')->first()->variants()->first();
        $v->update(['price_minor' => 150000, 'mode' => 'report']);
        $o = app(Checkout::class)->startServiceOrder($u, $v->fresh(), false, (string) Str::uuid())['order'];
        DB::table('orders')->where('id', $o->id)->update(['status' => 'paid', 'paid_at' => now(), 'balance_due_minor' => $balanceDue]);

        return DB::table('orders')->find($o->id);
    }

    private function completedReport(User $u, object $order): string
    {
        DB::table('report_jobs')->insert(['ref' => $ref = (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $order->id, 'offering_slug' => 'career-report', 'status' => 'completed',
            'language' => 'hi', 'sections' => json_encode(['tenth' => 'Strong tenth house.']), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $ref;
    }

    public function test_signed_report_link_from_the_app_opens_the_pdf(): void
    {
        $this->mock(Documents::class, function ($m) {
            $m->shouldReceive('reportHtml')->andReturn('<html></html>');
            $m->shouldReceive('download')->andReturn(response('%PDF-1.4 test', 200, ['Content-Type' => 'application/pdf']));
        });
        $u = $this->customer();
        $ref = $this->completedReport($u, $this->paidOrder($u));
        $this->get(FileLinkController::url('report', $ref, $u->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $due = $this->completedReport($u, $this->paidOrder($u, 100000));
        $this->get(FileLinkController::url('report', $due, $u->id))->assertStatus(402);
    }

    public function test_a_refunded_order_does_not_unlock_the_deliverable(): void
    {
        $u = $this->customer();
        $o = $this->paidOrder($u, 100000);
        DB::table('orders')->where('id', $o->id)->update(['status' => 'refunded']);
        $o = DB::table('orders')->find($o->id);
        $this->assertSame(0, PaymentPlan::balanceDue($o));
        $this->assertFalse(PaymentPlan::unlocked($o));
        $this->get(FileLinkController::url('report', $this->completedReport($u, $o), $u->id))->assertStatus(402);
    }

    public function test_enquiry_follow_up_goes_only_to_the_customers_own_verified_number(): void
    {
        $u = $this->customer('+919835258203');
        DB::table('consents')->insert(['user_id' => $u->id, 'type' => 'whatsapp_updates', 'version' => 'x', 'granted_at' => now()]);
        $cfg = \Mockery::mock(WhatsAppConfig::class, ['mode' => 'cloud', 'followUpsEnabled' => true]);
        $gateway = \Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('available')->andReturn(true);
        $sent = [];
        $gateway->shouldReceive('send')->andReturnUsing(function ($to, $text) use (&$sent) {
            $sent[] = [$to, $text];

            return true;
        });
        $followUps = new FollowUps($cfg, $gateway, app(WhatsAppInbox::class));
        $enquiry = fn (string $phone, string $name = 'Asha') => Enquiry::create(['user_id' => $u->id, 'name' => $name, 'phone_e164' => $phone, 'message' => 'Hello']);

        // A number typed on the form never gets a message, and the phone of the account is not verified yet.
        $followUps->enquiry($enquiry('+919999988888'));
        $followUps->enquiry($enquiry('+919835258203'));
        $this->assertSame([], $sent);

        $u->forceFill(['phone_verified_at' => now()])->save();
        $followUps->enquiry($enquiry('+919999988888'));
        $this->assertSame([], $sent);
        DB::table('whatsapp_contacts')->insert(['phone_e164' => '+919835258203', 'bot_paused' => true, 'created_at' => now(), 'updated_at' => now()]);
        $followUps->enquiry($enquiry('+919835258203', 'Asha visit www.evil.example now'));
        $this->assertCount(1, $sent);
        $this->assertSame('+919835258203', $sent[0][0]);
        $this->assertStringNotContainsString('evil', $sent[0][1]);
        $this->assertSame(1, (int) DB::table('whatsapp_contacts')->where('phone_e164', '+919835258203')->value('bot_paused'), 'a paused chat stays paused');
    }

    public function test_app_analytics_is_bounded(): void
    {
        $app = ['User-Agent' => 'Dart/3.9 (dart:io)', 'X-App-Install' => 'c0ffee00-1111-2222-3333-444455556666'];
        $events = array_map(fn ($i) => ['type' => 'screen', 'name' => 'Screen '.$i, 'seconds' => 3], range(1, 30));
        $events[0]['name'] = 'x"; DROP TABLE users';
        $events[1]['name'] = 'http://spam.example/?a=b';
        $this->withHeaders($app)->postJson('/api/v1/analytics/events', ['events' => $events])->assertNoContent();
        $this->assertSame(18, DB::table('analytics_events')->where('type', 'app_screen')->count(), 'first 20 only, invalid names dropped');

        for ($i = 0; $i < 9; $i++) {
            $this->withHeaders($app)->postJson('/api/v1/analytics/events', ['events' => [['type' => 'tap', 'name' => 'Book']]])->assertNoContent();
        }
        $this->withHeaders($app)->postJson('/api/v1/analytics/events', ['events' => [['type' => 'tap', 'name' => 'Book']]])->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_order_list_runs_a_fixed_number_of_queries(): void
    {
        $u = $this->customer();
        $token = $u->createToken('Phone', ['customer'])->plainTextToken;
        $count = function () use ($token) {
            $this->app['auth']->forgetGuards();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withToken($token)->getJson('/api/v1/orders')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->paidOrder($u);
        $this->paidOrder($u);
        $count();   // warm-up (settings and caches loaded once)
        $few = $count();
        for ($i = 0; $i < 4; $i++) {
            $this->paidOrder($u);
        }
        $this->assertSame($few, $count());
    }

    public function test_private_api_answers_are_not_stored_and_errors_have_one_envelope(): void
    {
        $u = $this->customer();
        $token = $u->createToken('Phone', ['customer'])->plainTextToken;
        $me = $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->assertStringContainsString('no-store', (string) $me->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $me->headers->get('Cache-Control'));

        $this->withToken($token)->getJson('/api/v1/orders/'.Str::ulid())->assertNotFound()->assertJsonPath('error.code', 'not_found');
        // Validation keeps "errors" (the app reads it for field messages) and adds the same envelope.
        $this->withToken($token)->postJson('/api/v1/checkout/service', [])->assertStatus(422)
            ->assertJsonValidationErrors('variant')->assertJsonPath('error.code', 'validation_failed');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        // Codes already in the envelope are kept as they are.
        $this->postJson('/api/v1/auth/otp/resend', ['challenge' => (string) Str::ulid()])->assertStatus(422)->assertJsonPath('error.code', 'expired');
    }

    public function test_every_named_crawler_group_gets_the_full_disallow_list(): void
    {
        $txt = $this->get('/robots.txt')->assertOk()->getContent();
        $google = substr($txt, strpos($txt, "User-agent: Googlebot\n"));
        $google = substr($google, 0, strpos($google, "\n\n"));
        foreach (['/call', '/files', '/palm-photos', '/webhooks/', '/assistant/chat'] as $path) {
            $this->assertStringContainsString("Disallow: $path\n", $google);
        }
        $this->assertStringNotContainsString('festivals?year=', $this->get('/sitemap.xml')->getContent());
    }
}
