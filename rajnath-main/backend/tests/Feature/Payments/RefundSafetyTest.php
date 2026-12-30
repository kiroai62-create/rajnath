<?php

namespace Tests\Feature\Payments;

use App\Domain\Ledger\Ledger;
use App\Domain\Payments\Checkout;
use App\Domain\Payments\Refunds;
use App\Models\Offering;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** Refund caps under concurrency, refunded totals, the approval screens and money-field limits. */
class RefundSafetyTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    private int $seq = 0;

    /** @var \Closure|null runs inside the fake Razorpay refund call, to simulate work finishing at the same time */
    private ?\Closure $duringRefund = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogueSeeder::class);
        $this->syncRbac();
        $s = app(SettingsRepository::class);
        $s->set('payments.razorpay.key_id', 'rzp_test_'.str_repeat('R', 14));
        $s->set('payments.razorpay.key_secret', 'sec', secret: true);
        Http::fake([
            'api.razorpay.com/v1/orders' => fn ($r) => Http::response(['id' => 'order_R'.(++$this->seq), 'amount' => $r['amount']]),
            'api.razorpay.com/v1/payments/*/refund' => function () {
                if ($this->duringRefund) {
                    ($this->duringRefund)();
                }

                return Http::response(['id' => 'rfnd_R1', 'status' => 'processed']);
            },
        ]);
    }

    private function paidOrder(int $minor = 210000): object
    {
        $u = new User(['name' => 'Asha', 'email' => uniqid().'@example.com']);
        $u->save();
        $v = Offering::where('slug', 'janma-kundali-reading')->first()->variants()->first();
        $v->update(['price_minor' => $minor, 'mode' => 'report']);
        $this->actingAs($u)->post('/checkout', ['variant' => $v->ref, 'key' => 'k'.uniqid()]);
        $o = DB::table('orders')->where('user_id', $u->id)->first();
        $p = DB::table('payments')->where('order_id', $o->id)->first();
        $this->assertSame('applied', app(Checkout::class)->applyCapture($p->provider_order_id, 'pay_'.$o->id, (int) $p->amount_minor, 'upi'));

        return DB::table('orders')->find($o->id);
    }

    private function refundRow(object $o, int $amount, string $status, User $by, string $destination = 'wallet'): object
    {
        $id = DB::table('refunds')->insertGetId(['ref' => (string) Str::ulid(), 'order_id' => $o->id, 'payment_id' => DB::table('payments')->where('order_id', $o->id)->value('id'),
            'amount_minor' => $amount, 'destination' => $destination, 'reason' => 'x', 'status' => $status, 'requested_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('refunds')->find($id);
    }

    public function test_approval_rechecks_the_refundable_balance(): void
    {
        $o = $this->paidOrder();
        $maker = $this->makeStaff(['finance']);
        $checker = $this->makeStaff(['finance']);
        $this->asStaff($maker)->post(route('admin.finance.refund.request', $o->ref), ['amount' => '2000', 'destination' => 'wallet', 'reason' => 'Late'])->assertSessionHasNoErrors();
        // A second request that slipped past the check at the same moment (before the order lock existed).
        $racing = $this->refundRow($o, 50000, 'requested', $maker);
        $first = DB::table('refunds')->where('id', '!=', $racing->id)->first();

        $this->asStaff($checker)->post(route('admin.finance.refund.decide', $first->ref), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->asStaff($checker)->post(route('admin.finance.refund.decide', $racing->ref), ['decision' => 'approve'])->assertSessionHasErrors('refund');

        $this->assertSame('requested', DB::table('refunds')->where('id', $racing->id)->value('status'));
        $this->assertSame(200000, (int) DB::table('orders')->where('id', $o->id)->value('refunded_minor'));
        $this->asStaff($maker)->post(route('admin.finance.refund.request', $o->ref), ['amount' => '101', 'destination' => 'wallet', 'reason' => 'x'])->assertSessionHasErrors('amount');
        $this->assertSame([], app(Ledger::class)->verify());
    }

    public function test_refunds_finishing_together_both_count_towards_the_refunded_total(): void
    {
        $o = $this->paidOrder();
        $maker = $this->makeStaff(['finance']);
        $checker = $this->makeStaff(['finance']);
        $wallet = $this->refundRow($o, 50000, 'approved', $maker);
        $source = $this->refundRow($o, 160000, 'requested', $maker, 'source');
        // While Razorpay handles the card refund, the wallet refund finishes.
        $this->duringRefund = function () use ($wallet) {
            $this->duringRefund = null;
            app(Refunds::class)->execute($wallet);
        };

        $this->asStaff($checker)->post(route('admin.finance.refund.decide', $source->ref), ['decision' => 'approve'])->assertSessionHasNoErrors();

        $order = DB::table('orders')->find($o->id);
        $this->assertSame([210000, 'refunded'], [(int) $order->refunded_minor, $order->status]);
        $this->assertSame(['processed', 'processed'], DB::table('refunds')->where('order_id', $o->id)->orderBy('id')->pluck('status')->all());
        $this->assertSame([], app(Ledger::class)->verify());
    }

    public function test_awaiting_refunds_are_listed_and_can_be_decided_from_the_order_page(): void
    {
        $o = $this->paidOrder();
        $maker = $this->makeStaff(['finance'], ['name' => 'Meera Maker']);
        $checker = $this->makeStaff(['finance']);
        $old = $this->refundRow($o, 10000, 'requested', $maker);
        foreach (range(1, 21) as $i) {
            $this->refundRow($o, 100, 'rejected', $maker);
        }
        $decide = route('admin.finance.refund.decide', $old->ref);

        $this->asStaff($checker)->get(route('admin.finance.index'))->assertOk()->assertSee('Refunds awaiting approval')
            ->assertSee($decide)->assertSee('Meera Maker')->assertSee(route('admin.finance.order', $o->ref));
        $this->asStaff($checker)->get(route('admin.finance.order', $o->ref))->assertOk()->assertSee($decide)->assertSee('Approve');
        // The requester cannot approve their own refund, so the button is not offered to them.
        $this->asStaff($maker)->get(route('admin.finance.order', $o->ref))->assertOk()->assertDontSee('>Approve<', false)->assertSee('someone else must approve');
    }

    public function test_support_can_open_an_order_and_request_a_refund(): void
    {
        $o = $this->paidOrder();
        $support = $this->makeStaff(['support']);
        $this->asStaff($support)->get(route('admin.finance.order', $o->ref))->assertOk()->assertSee('Request refund');
        $this->asStaff($support)->post(route('admin.finance.refund.request', $o->ref), ['amount' => '100', 'destination' => 'wallet', 'reason' => 'Ticket'])->assertSessionHasNoErrors();
        $this->assertSame('requested', DB::table('refunds')->where('order_id', $o->id)->value('status'));
        $this->asStaff($this->makeStaff(['content_author']))->get(route('admin.finance.order', $o->ref))->assertForbidden();
    }

    public function test_recharge_package_and_percent_coupon_limits(): void
    {
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->post(route('admin.payments.package'), ['amount' => '500', 'bonus' => '5000', 'active' => '1'])->assertSessionHasErrors('bonus');
        $this->asStaff($owner)->post(route('admin.payments.package'), ['amount' => '200000', 'active' => '1'])->assertSessionHasErrors('amount');
        $this->asStaff($owner)->post(route('admin.payments.package'), ['amount' => '500', 'bonus' => '50', 'active' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([50000, 5000], [(int) DB::table('recharge_packages')->orderByDesc('id')->value('amount_minor'), (int) DB::table('recharge_packages')->orderByDesc('id')->value('bonus_minor')]);

        $coupon = ['code' => 'HALF', 'type' => 'percent', 'per_user_limit' => 1, 'active' => '1'];
        $this->asStaff($owner)->post(route('admin.coupons.save'), $coupon + ['value' => '12.5'])->assertSessionHasErrors('value');
        $this->asStaff($owner)->post(route('admin.coupons.save'), $coupon + ['value' => '1,000'])->assertSessionHasErrors('value');
        $this->assertDatabaseMissing('coupons', ['code' => 'HALF']);
        $this->asStaff($owner)->post(route('admin.coupons.save'), $coupon + ['value' => '12'])->assertSessionHasNoErrors();
        $this->assertSame(12, (int) DB::table('coupons')->where('code', 'HALF')->value('value'));
    }
}
