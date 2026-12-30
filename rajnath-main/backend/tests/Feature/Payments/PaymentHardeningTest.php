<?php

namespace Tests\Feature\Payments;

use App\Domain\Ledger\Ledger;
use App\Domain\Payments\Checkout;
use App\Domain\Payments\Reconciler;
use App\Models\Offering;
use App\Models\OfferingVariant;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit E-02/F-H2, E-04, E-05, E-06, E-07, E-09, E-10, E-11, I-M5 and the retired-puja checkout gap.
 */
class PaymentHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test_secret_abc';

    private const WEBHOOK = 'whsec_test_123';

    private int $orderSeq = 0;

    /** @var array<string, array<string, mixed>> Razorpay order id => captured payment */
    private array $captures = [];

    private bool $gatewayDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogueSeeder::class);
        $s = app(SettingsRepository::class);
        $s->set('payments.razorpay.key_id', 'rzp_test_'.str_repeat('A', 14));
        $s->set('payments.razorpay.key_secret', self::SECRET, secret: true);
        $s->set('payments.razorpay.webhook_secret', self::WEBHOOK, secret: true);
        Http::fake([
            'api.razorpay.com/v1/orders/*/payments' => function ($req) {
                preg_match('#orders/([^/]+)/payments#', $req->url(), $m);

                return Http::response(['items' => isset($this->captures[$m[1]]) ? [$this->captures[$m[1]]] : []]);
            },
            'api.razorpay.com/v1/orders' => fn ($req) => $this->gatewayDown
                ? Http::response(['error' => ['description' => 'Service unavailable']], 503)
                : Http::response(['id' => 'order_T'.(++$this->orderSeq), 'amount' => $req['amount'], 'status' => 'created'], 200),
        ]);
    }

    private function customer(int $walletMinor = 0): User
    {
        $u = new User(['name' => 'Pay', 'email' => 'pay'.uniqid().'@example.com']);
        $u->email_verified_at = now();
        $u->save();
        if ($walletMinor > 0) {
            $l = app(Ledger::class);
            $l->post('test_credit', 'seed-'.$u->id, [[$l->account('bonus_expense', 'expense'), 'debit', $walletMinor], [$l->wallet($u->id), 'credit', $walletMinor]]);
        }

        return $u;
    }

    private function variant(int $minor = 150000)
    {
        $v = Offering::where('slug', 'janma-kundali-reading')->first()->variants()->first();
        $v->update(['price_minor' => $minor, 'mode' => 'report']);

        return $v->fresh();
    }

    private function webhook(array $event, string $id)
    {
        $raw = json_encode($event);

        return $this->call('POST', '/webhooks/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $raw, self::WEBHOOK), 'HTTP_X_RAZORPAY_EVENT_ID' => $id], $raw);
    }

    private function captured(string $orderId, int $amount, string $pid): array
    {
        return ['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => $pid, 'order_id' => $orderId, 'amount' => $amount, 'status' => 'captured', 'method' => 'upi']]]];
    }

    private function balance(string $code): int
    {
        return (int) DB::table('ledger_accounts')->where('code', $code)->value('balance_minor');
    }

    public function test_wallet_part_is_reserved_at_order_creation_so_a_second_order_cannot_reuse_it(): void
    {
        $u = $this->customer(100000);
        $checkout = app(Checkout::class);
        $a = $checkout->startServiceOrder($u, $this->variant(150000), true, 'a')['order'];
        $this->assertSame([100000, 50000], [(int) $a->wallet_applied_minor, (int) $a->payable_minor]);
        $this->assertSame(0, app(Ledger::class)->walletBalance($u->id));
        $this->assertSame(100000, $this->balance("wallet_hold:{$u->id}"));

        // The second order finds nothing left in the wallet and is charged in full online.
        $b = $checkout->startServiceOrder($u, $this->variant(300000), true, 'b')['order'];
        $this->assertSame([0, 300000], [(int) $b->wallet_applied_minor, (int) $b->payable_minor]);

        // Both card payments land: both orders are paid, the hold is used exactly once.
        $this->webhook($this->captured('order_T1', 50000, 'pay_A'), 'evt_a')->assertJson(['status' => 'applied']);
        $this->webhook($this->captured('order_T2', 300000, 'pay_B'), 'evt_b')->assertJson(['status' => 'applied']);
        $this->assertSame(['paid', 'paid'], DB::table('orders')->orderBy('id')->pluck('status')->all());
        $this->assertSame(0, $this->balance("wallet_hold:{$u->id}"));
        $this->assertSame(450000, $this->balance('revenue'));
        $this->assertSame([], app(Ledger::class)->verify());
    }

    public function test_cancelling_or_expiring_an_order_gives_the_reserved_wallet_money_back(): void
    {
        $u = $this->customer(100000);
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), true, 'c')['order'];
        $this->actingAs($u)->post("/checkout/{$o->ref}/cancel")->assertRedirect(route('account.orders'));
        $this->assertSame('cancelled', DB::table('orders')->where('id', $o->id)->value('status'));
        $this->assertSame(100000, app(Ledger::class)->walletBalance($u->id));
        $this->assertSame(0, $this->balance("wallet_hold:{$u->id}"));
        $this->assertSame([], app(Ledger::class)->verify());
    }

    public function test_legacy_order_without_hold_whose_wallet_was_spent_keeps_the_capture_and_never_throws(): void
    {
        $u = $this->customer();
        // An order made before wallet holds existed: wallet part recorded, nothing reserved, wallet now empty.
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'legacy')['order'];
        DB::table('orders')->where('id', $o->id)->update(['wallet_applied_minor' => 100000, 'payable_minor' => 50000]);
        DB::table('payments')->where('order_id', $o->id)->update(['amount_minor' => 50000]);

        $this->webhook($this->captured('order_T1', 50000, 'pay_L'), 'evt_l')->assertOk()->assertJson(['status' => 'wallet_shortfall']);
        $this->assertSame('captured', DB::table('payments')->where('order_id', $o->id)->value('status'));
        $this->assertSame('cancelled', DB::table('orders')->where('id', $o->id)->value('status'));
        $this->assertSame(50000, $this->balance('refunds_payable'));
        $this->assertSame(1, DB::table('reconciliation_findings')->where('check', 'wallet_shortfall')->where('severity', 'critical')->count());
        $this->assertNotNull(DB::table('payment_events')->where('provider_event_id', 'evt_l')->value('processed_at'));
    }

    public function test_reconciler_reports_one_bad_payment_and_goes_on(): void
    {
        $u = $this->customer();
        $this->variant();
        $bad = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'bad')['order'];
        $good = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'good')['order'];
        // The first order is broken (its ledger posting cannot balance): applying its capture fails.
        DB::table('orders')->where('id', $bad->id)->update(['subtotal_minor' => 0]);
        $this->captures = ['order_T1' => ['id' => 'pay_X', 'amount' => 150000, 'status' => 'captured'], 'order_T2' => ['id' => 'pay_G', 'amount' => 150000, 'status' => 'captured']];
        $this->travel(10)->minutes();

        $s = app(Reconciler::class)->run();
        $this->assertSame(['checked' => 2, 'applied' => 1, 'errors' => 1], array_intersect_key($s, array_flip(['checked', 'applied', 'errors'])));
        $this->assertSame('paid', DB::table('orders')->where('id', $good->id)->value('status'));
        $this->assertSame(1, DB::table('reconciliation_findings')->where('check', 'reconcile_error')->count());
        app(Reconciler::class)->run();
        $this->assertSame(1, DB::table('reconciliation_findings')->where('check', 'reconcile_error')->count(), 'a repeat is not a new finding');
    }

    public function test_reconciler_recovers_a_successful_retry_after_a_failed_attempt(): void
    {
        $u = $this->customer();
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'retry')['order'];
        $this->webhook(['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => ['id' => 'pay_F', 'order_id' => 'order_T1', 'amount' => 150000, 'status' => 'failed', 'error_description' => 'declined']]]], 'evt_f')
            ->assertJson(['status' => 'failed_recorded']);
        $this->assertSame('failed', DB::table('payments')->where('order_id', $o->id)->value('status'));

        // The customer retried on the same Razorpay order and paid; both the callback and the webhook were lost.
        $this->captures = ['order_T1' => ['id' => 'pay_OK', 'amount' => 150000, 'status' => 'captured']];
        $this->travel(10)->minutes();
        $this->assertSame(1, app(Reconciler::class)->run()['applied']);
        $this->assertSame('paid', DB::table('orders')->where('id', $o->id)->value('status'));
    }

    public function test_webhook_that_fails_is_not_marked_processed_and_the_retry_applies_it(): void
    {
        $u = $this->customer();
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'wh')['order'];
        $real = app(Checkout::class);
        $this->app->instance(Checkout::class, \Mockery::mock(Checkout::class, function ($m) {
            $m->shouldReceive('applyCapture')->andThrow(new RuntimeException('Deadlock found'));
        }));
        $this->withoutExceptionHandling();
        try {
            $this->webhook($this->captured('order_T1', 150000, 'pay_W'), 'evt_w');
            $this->fail('the failure should surface as an error (500 to Razorpay)');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, DB::table('payment_events')->where('provider_event_id', 'evt_w')->count());

        $this->app->instance(Checkout::class, $real);
        $this->webhook($this->captured('order_T1', 150000, 'pay_W'), 'evt_w')->assertJson(['status' => 'applied']);
        $this->assertSame('paid', DB::table('orders')->where('id', $o->id)->value('status'));
        $this->webhook($this->captured('order_T1', 150000, 'pay_W'), 'evt_w')->assertJson(['status' => 'duplicate']);
    }

    public function test_amount_mismatch_is_raised_once_and_second_capture_is_recorded_for_refund(): void
    {
        $u = $this->customer();
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'mm')['order'];
        $this->captures = ['order_T1' => ['id' => 'pay_M', 'amount' => 100, 'status' => 'captured']];
        $this->travel(10)->minutes();
        app(Reconciler::class)->run();
        app(Reconciler::class)->run();
        $this->assertSame('mismatch', DB::table('payments')->where('order_id', $o->id)->value('status'));
        $this->assertSame(1, DB::table('reconciliation_findings')->where('check', 'amount_mismatch')->count());

        $this->webhook($this->captured('order_T1', 150000, 'pay_1'), 'evt_1')->assertJson(['status' => 'applied']);
        $this->webhook($this->captured('order_T1', 150000, 'pay_2'), 'evt_2')->assertJson(['status' => 'second_payment']);
        $this->assertSame(1, DB::table('reconciliation_findings')->where('check', 'second_capture')->where('severity', 'critical')->count());
        $this->assertSame(150000, $this->balance('refunds_payable'));
    }

    public function test_gateway_failure_after_the_order_is_made_cancels_it_and_releases_the_wallet(): void
    {
        $u = $this->customer(50000);
        $this->gatewayDown = true;
        try {
            app(Checkout::class)->startServiceOrder($u, $this->variant(150000), true, 'down');
            $this->fail('gateway error expected');
        } catch (RuntimeException) {
        }
        $this->assertSame('cancelled', DB::table('orders')->value('status'));
        $this->assertSame(50000, app(Ledger::class)->walletBalance($u->id));
    }

    public function test_unpaid_order_without_any_gateway_order_expires_after_a_day(): void
    {
        $u = $this->customer();
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'orphan')['order'];
        DB::table('payments')->where('order_id', $o->id)->delete();
        $this->travel(25)->hours();
        app(Reconciler::class)->run();
        $this->assertSame('cancelled', DB::table('orders')->where('id', $o->id)->value('status'));
    }

    public function test_paying_the_balance_twice_charges_once(): void
    {
        $u = $this->customer(500000);
        $parent = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'adv')['order'];
        DB::table('orders')->where('id', $parent->id)->update(['status' => 'paid', 'balance_due_minor' => 100000]);
        $parent = DB::table('orders')->find($parent->id);

        $first = app(Checkout::class)->startBalance($u, $parent, true)['order'];
        $this->assertSame('paid', $first->status);
        try {
            app(Checkout::class)->startBalance($u, $parent, true);   // the stale page is submitted again
            $this->fail('second balance accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order', $e->errors());
        }
        $this->assertSame(400000, app(Ledger::class)->walletBalance($u->id));
        $this->assertSame(1, DB::table('orders')->where('parent_order_id', $parent->id)->count());

        // Without the wallet a repeated click resumes the same balance order.
        $p2 = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'adv2')['order'];
        DB::table('orders')->where('id', $p2->id)->update(['status' => 'paid', 'balance_due_minor' => 100000]);
        $p2 = DB::table('orders')->find($p2->id);
        $x = app(Checkout::class)->startBalance($u, $p2)['order'];
        $y = app(Checkout::class)->startBalance($u, $p2)['order'];
        $this->assertSame($x->id, $y->id);
    }

    public function test_customer_cannot_cancel_while_the_payment_is_being_confirmed(): void
    {
        $u = $this->customer();
        $o = app(Checkout::class)->startServiceOrder($u, $this->variant(150000), false, 'auth')['order'];
        DB::table('payments')->where('order_id', $o->id)->update(['status' => 'authorized']);
        $this->actingAs($u)->post("/checkout/{$o->ref}/cancel")->assertSessionHasErrors('payment');
        $this->assertSame('pending_payment', DB::table('orders')->where('id', $o->id)->value('status'));
        $token = $u->createToken('Phone', ['customer'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/v1/orders/{$o->ref}/cancel")->assertStatus(409)->assertJsonPath('error.code', 'payment_in_progress');
    }

    public function test_retired_puja_cannot_be_bought_from_the_app_either(): void
    {
        $u = $this->customer();
        $v = OfferingVariant::whereHas('offering.family', fn ($f) => $f->where('code', 'puja'))->first();
        $v->update(['price_minor' => 110000, 'active' => true]);
        $v->offering->update(['status' => 'active']);
        $token = $u->createToken('Phone', ['customer'])->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/checkout/service', ['variant' => $v->ref, 'key' => Str::uuid()->toString()])
            ->assertStatus(422)->assertJsonValidationErrors('variant');
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_ledger_check_reports_a_persistent_problem_once(): void
    {
        $u = $this->customer(10000);
        DB::table('ledger_accounts')->where('code', "customer_wallet:{$u->id}")->update(['balance_minor' => 999999]);
        app(Reconciler::class)->run();
        app(Reconciler::class)->run();
        $this->assertSame(1, DB::table('reconciliation_findings')->where('check', 'ledger_invariant')->count());
    }
}
