<?php

namespace Tests\Feature\Store;

use App\Domain\Payments\Checkout;
use App\Domain\Payments\Refunds;
use App\Domain\Store\Store;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** Gem-store admin: stock kept while editing, single courier booking, refunded and anonymised orders. */
class StoreAdminSafetyTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogueSeeder::class);
        $this->syncRbac();
        $s = app(SettingsRepository::class);
        $s->set('payments.razorpay.key_id', 'rzp_test_'.str_repeat('G', 14));
        $s->set('payments.razorpay.key_secret', 'sec', secret: true);
        Mail::fake();
        Http::fake([
            'api.razorpay.com/v1/orders' => fn ($r) => Http::response(['id' => 'order_G'.(++$this->seq), 'amount' => $r['amount']]),
            '*' => Http::response(['error' => 'unexpected'], 500),
        ]);
    }

    private function product(int $stock = 5): object
    {
        $ref = (string) Str::ulid();
        DB::table('products')->insert(['ref' => $ref, 'slug' => 'ruby-'.$ref, 'category' => 'gemstone', 'name' => 'Ruby', 'summary' => 'Burma', 'price_minor' => 500000,
            'stock' => $stock, 'max_per_order' => 2, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('products')->where('ref', $ref)->first();
    }

    private function paidOrder(object $product): object
    {
        $u = new User(['name' => 'Asha', 'email' => uniqid().'@example.com']);
        $u->save();
        $o = app(Store::class)->buy($u, $product->ref, 1, ['name' => 'Asha Devi', 'phone' => '9123456789', 'line1' => 'House 1', 'line2' => null, 'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001'], 'g'.uniqid())['order'];
        $p = DB::table('payments')->where('order_id', $o->id)->first();
        app(Checkout::class)->applyCapture($p->provider_order_id, 'pay_'.$o->id, (int) $p->amount_minor, 'upi');

        return DB::table('orders')->find($o->id);
    }

    /** @return array<string, mixed> */
    private function form(object $p, array $over = []): array
    {
        return $over + ['name' => $p->name, 'category' => $p->category, 'summary' => $p->summary, 'price' => '5000', 'stock' => $p->stock, 'stock_seen' => $p->stock, 'max_per_order' => 2, 'active' => '1'];
    }

    public function test_saving_a_product_keeps_stock_reserved_while_the_form_was_open(): void
    {
        $p = $this->product(5);
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->get(route('admin.store.edit', $p->ref))->assertOk()->assertSee('name="stock_seen" value="5"', false);
        $this->paidOrder($p);   // a customer buys one while the form is open
        $this->paidOrder($p);

        $this->asStaff($owner)->post(route('admin.store.update', $p->ref), $this->form($p, ['summary' => 'Burma, unheated']))->assertSessionHasNoErrors();
        $this->assertSame(3, (int) DB::table('products')->where('id', $p->id)->value('stock'));

        // Staff add 4 to the 5 they saw: the 2 sold meanwhile stay sold.
        $this->asStaff($owner)->post(route('admin.store.update', $p->ref), $this->form($p, ['stock' => 9, 'stock_seen' => 5]))->assertSessionHasNoErrors();
        $this->assertSame(7, (int) DB::table('products')->where('id', $p->id)->value('stock'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.product_saved']);

        $this->asStaff($owner)->post(route('admin.store.update', '01HZZZZZZZZZZZZZZZZZZZZZZZ'), $this->form($p))->assertNotFound();
    }

    public function test_add_product_is_offered_only_to_staff_who_can_set_prices(): void
    {
        $this->asStaff($this->makeStaff(['owner']))->get(route('admin.store.products'))->assertSee('Add product');
        $this->asStaff($this->makeStaff(['administrator']))->get(route('admin.store.products'))->assertOk()->assertDontSee('Add product');
    }

    public function test_a_courier_booking_already_running_is_not_started_twice(): void
    {
        $s = app(SettingsRepository::class);
        $s->set('courier.shiprocket.email', 'api@example.com');
        $s->set('courier.shiprocket.password', 'pw', secret: true);
        $s->set('courier.shiprocket.pickup_location', 'Primary');
        $o = $this->paidOrder($this->product());
        $staff = $this->makeStaff(['fulfilment']);
        $this->asStaff($staff)->get(route('admin.store.order', $o->ref))->assertSee('data-confirm="Book a paid Shiprocket shipment', false);

        $lock = Cache::lock('shiprocket:book:'.$o->id, 120);
        $this->assertTrue($lock->get());
        $this->asStaff($staff)->post(route('admin.store.courier', $o->ref))->assertSessionHasErrors('courier');
        $lock->release();

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'shiprocket'));
        $this->assertSame('awaiting_dispatch', DB::table('shipments')->where('order_id', $o->id)->value('status'));
    }

    public function test_a_fully_refunded_order_is_not_dispatched(): void
    {
        $o = $this->paidOrder($this->product());
        $maker = $this->makeStaff(['finance']);
        $r = app(Refunds::class)->request($o, (int) $o->subtotal_minor, 'wallet', 'Out of stock', $maker);
        app(Refunds::class)->decide($r->ref, true, $this->makeStaff(['finance']));
        $this->assertSame('refunded', DB::table('orders')->where('id', $o->id)->value('status'));
        $this->assertSame('cancelled', DB::table('shipments')->where('order_id', $o->id)->value('status'));

        // An older refunded order whose parcel is still waiting cannot be marked dispatched by hand.
        DB::table('shipments')->where('order_id', $o->id)->update(['status' => 'awaiting_dispatch']);
        $staff = $this->makeStaff(['fulfilment']);
        $this->asStaff($staff)->put(route('admin.store.shipment', $o->ref), ['status' => 'dispatched', 'courier' => 'India Post', 'awb' => 'EE1IN'])->assertSessionHasErrors('status');
        $this->asStaff($staff)->put(route('admin.store.shipment', $o->ref), ['status' => 'cancelled'])->assertSessionHasNoErrors();
    }

    public function test_a_refunded_parcel_already_on_its_way_can_still_get_its_tracking_corrected(): void
    {
        $o = $this->paidOrder($this->product());
        $r = app(Refunds::class)->request($o, (int) $o->subtotal_minor, 'wallet', 'Customer cancelled', $this->makeStaff(['finance']));
        app(Refunds::class)->decide($r->ref, true, $this->makeStaff(['finance']));
        DB::table('shipments')->where('order_id', $o->id)->update(['status' => 'dispatched', 'courier' => 'India Post', 'awb' => 'WRONG1']);
        $staff = $this->makeStaff(['fulfilment']);
        $this->asStaff($staff)->put(route('admin.store.shipment', $o->ref), ['status' => 'dispatched', 'courier' => 'India Post', 'awb' => 'EE123IN'])->assertSessionHasNoErrors();
        $this->assertSame('EE123IN', DB::table('shipments')->where('order_id', $o->id)->value('awb'));
        $this->asStaff($staff)->put(route('admin.store.shipment', $o->ref), ['status' => 'delivered'])->assertSessionHasErrors('status');
        $this->assertSame('dispatched', DB::table('shipments')->where('order_id', $o->id)->value('status'));
    }

    public function test_order_page_opens_after_the_customer_had_their_data_deleted(): void
    {
        $o = $this->paidOrder($this->product());
        DB::table('shipments')->where('order_id', $o->id)->update(['address' => Crypt::encryptString(json_encode(['name' => 'Deleted']))]);
        $this->asStaff($this->makeStaff(['fulfilment']))->get(route('admin.store.order', $o->ref))->assertOk()->assertSee('Delivery details deleted');
    }
}
