<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Booking\Slots;
use App\Domain\Ledger\Ledger;
use App\Domain\Payments\Checkout;
use App\Domain\Payments\Coupons;
use App\Domain\Payments\PaymentPlan;
use App\Domain\Payments\Razorpay;
use App\Domain\Payments\ServiceDetails;
use App\Domain\Practitioners\Practitioners;
use App\Domain\Store\ProductGuide;
use App\Domain\Store\Store;
use App\Http\Controllers\Controller;
use App\Models\BirthProfile;
use App\Models\Offering;
use App\Models\OfferingVariant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** App: wallet, buying (service, consultation slot, recharge, gem), orders and Razorpay verification. */
class CommerceController extends Controller
{
    public function __construct(private Checkout $checkout, private Razorpay $rzp) {}

    /**
     * @param  array<string, mixed>|null  $preloaded  from preloadOrders() when listing many orders
     */
    public static function order(object $o, ?array $preloaded = null): array
    {
        $snap = json_decode($o->snapshot, true) ?: [];
        $review = $preloaded !== null ? ($preloaded['reviews'][$o->id] ?? null) : DB::table('reviews')->where('order_id', $o->id)->first(['ref', 'status']);

        return ['ref' => $o->ref, 'kind' => $o->kind, 'status' => $o->status, 'label' => Checkout::label($o->kind, $snap),
            'subtotal_minor' => (int) $o->subtotal_minor, 'list_minor' => (int) ($o->list_minor ?? $o->subtotal_minor), 'discount_minor' => (int) ($o->discount_minor ?? 0),
            'coupon' => $snap['coupon']['code'] ?? null, 'tax_minor' => (int) ($o->tax_minor ?? 0),
            'wallet_applied_minor' => (int) $o->wallet_applied_minor, 'payable_minor' => (int) $o->payable_minor,
            'refunded_minor' => (int) $o->refunded_minor, 'created_at' => self::iso($o->created_at), 'paid_at' => self::iso($o->paid_at ?? null),
            // Advance bookings: {type: full|advance|balance, percent, full_minor, balance_minor}; balance_due_minor is what is still to pay.
            'payment_plan' => $snap['payment_plan'] ?? ['type' => 'full'], 'balance_due_minor' => PaymentPlan::balanceDue($o),
            'balance_paid_at' => self::iso($o->balance_paid_at ?? null), 'plan_note' => PaymentPlan::describe($o),
            'appointment_at' => self::iso($o->appointment_at ?? null), 'appointment_note' => $o->appointment_note ?? null,
            // {state: waiting|working|review|ready|scheduled|done, label} where the work of the order stands
            'work' => ($w = Checkout::workStatus($o, $preloaded['work'] ?? null)) ? ['state' => $w['state'], 'label' => $w['label']] : null,
            'next' => in_array($o->status, ['paid', 'partially_refunded'], true) ? Checkout::next($o, $preloaded['work'] ?? null) : null,
            'invoices' => DocumentApiController::invoicesFor($o, $preloaded !== null ? ($preloaded['invoices'][$o->id] ?? collect()) : null),
            // the customer's review of this order, if any: {ref, status}
            'review' => $review ? ['ref' => $review->ref, 'status' => $review->status] : null];
    }

    /**
     * Everything order() reads for a list of orders, in a fixed number of queries.
     *
     * @return array{work: array<string, array<int, object>>, invoices: array<int, Collection>, reviews: array<int, object>}
     */
    public static function preloadOrders(Collection $orders): array
    {
        $ids = $orders->pluck('id')->all() ?: [0];

        return [
            'work' => Checkout::preloadWork($orders),
            'invoices' => DB::table('invoices')->whereIn('order_id', $ids)->orderBy('id')->get()->groupBy('order_id')->all(),
            'reviews' => DB::table('reviews')->whereIn('order_id', $ids)->orderBy('id')->get(['order_id', 'ref', 'status'])->groupBy('order_id')->map(fn ($r) => $r->first())->all(),
        ];
    }

    public static function iso(?string $t): ?string
    {
        return $t ? CarbonImmutable::parse($t, 'UTC')->toIso8601ZuluString() : null;
    }

    private function payload(array $r, Request $request): array
    {
        $o = DB::table('orders')->find($r['order']->id);
        $rp = $r['razorpay'];

        return ['order' => self::order($o), 'razorpay' => $rp ? $rp + ['name' => config('brand')['brand.name'], 'description' => Checkout::label($o->kind, json_decode($o->snapshot, true)),
            'prefill' => ['email' => $request->user()->email, 'contact' => $request->user()->phone_e164]] : null];
    }

    private function unavailable(RuntimeException $e): JsonResponse
    {
        report($e);

        return AuthController::error('payments_unavailable', 'Online payment is not available right now. Please try again later.', 503);
    }

    public function wallet(Request $request, Ledger $ledger): JsonResponse
    {
        $u = $request->user();
        $acct = DB::table('ledger_accounts')->where('code', "customer_wallet:{$u->id}")->first();
        $tx = $acct ? DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.transaction_id')->where('e.account_id', $acct->id)
            ->orderByDesc('e.id')->limit(50)->get(['e.direction', 'e.amount_minor', 't.kind', 't.memo', 't.occurred_at']) : collect();

        return response()->json(['balance_minor' => $ledger->walletBalance($u->id),
            'recharge' => ['min_minor' => Checkout::RECHARGE_MIN, 'max_minor' => Checkout::RECHARGE_MAX],
            'packages' => DB::table('recharge_packages')->where('active', true)->orderBy('sort')->orderBy('amount_minor')->get(['id', 'amount_minor', 'bonus_minor'])
                ->map(fn ($p) => ['id' => $p->id, 'amount_minor' => (int) $p->amount_minor, 'bonus_minor' => (int) $p->bonus_minor]),
            'transactions' => $tx->map(fn ($t) => ['kind' => $t->kind, 'amount_minor' => (int) $t->amount_minor, 'direction' => $t->direction, 'memo' => $t->memo, 'at' => self::iso($t->occurred_at)])]);
    }

    private function variant(string $ref): OfferingVariant
    {
        $v = OfferingVariant::where('ref', $ref)->first();
        if (! $v) {
            throw ValidationException::withMessages(['variant' => 'This option is not available.']);
        }

        return $v;
    }

    public function service(Request $request): JsonResponse
    {
        $d = $request->validate(['variant' => ['required', 'string', 'size:26'], 'use_wallet' => ['nullable', 'boolean'], 'key' => ['required', 'string', 'max:64'], 'coupon' => ['nullable', 'string', 'max:32']]);
        $v = $this->variant($d['variant']);
        $extra = [];
        // App 1.9+: the details come with the order (palm photos as multipart), so nothing is asked after paying.
        if (($kind = ServiceDetails::kind($v)) && $request->boolean('with_details')) {
            // A repeated submit returns its order, and the unpaid-orders limit is checked, before any photo is stored.
            if ($existing = $this->checkout->precheck($request->user(), $d['key'])) {
                return response()->json($this->payload($this->checkout->checkoutPayload($existing), $request));
            }
            if ($kind === 'puja') {
                $request->merge(['devotees' => array_values(array_filter((array) $request->input('devotees', []), fn ($x) => is_array($x) && trim((string) ($x['name'] ?? '')) !== ''))]);
            }
            $details = $request->validate(ServiceDetails::rules($kind, $v), ServiceDetails::messages());
            $extra = ServiceDetails::prepare($kind, $request->user(), $v, $details, ['left' => $request->file('left'), 'right' => $request->file('right')]);
        }
        try {
            return response()->json($this->payload($this->checkout->startServiceOrder($request->user(), $v, (bool) ($d['use_wallet'] ?? false), $d['key'], $extra, $d['coupon'] ?? null), $request));
        } catch (RuntimeException $e) {
            return $this->unavailable($e);
        }
    }

    public function slots(Request $request, Slots $slots): JsonResponse
    {
        $d = $request->validate(['variant' => ['required', 'string', 'size:26'], 'practitioner' => ['nullable', 'string', 'size:26']]);
        $v = $this->variant($d['variant']);
        abort_unless(Slots::bookable($v) && $v->active, 404);
        $p = Practitioners::forBooking($v, $d['practitioner'] ?? null);

        return response()->json(['data' => (object) $slots->available((int) $v->duration_min, 21, (int) ($p->id ?? 0))]);
    }

    public function booking(Request $request, Slots $slots): JsonResponse
    {
        $d = $request->validate(['variant' => ['required', 'string', 'size:26'], 'start' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z$/'], 'practitioner' => ['nullable', 'string', 'size:26'],
            'birth_profile' => ['nullable', 'string', 'size:26'], 'topic' => ['nullable', 'string', 'max:1000'], 'use_wallet' => ['nullable', 'boolean'], 'key' => ['required', 'string', 'max:64'], 'coupon' => ['nullable', 'string', 'max:32']]);
        $v = $this->variant($d['variant']);
        $o = Offering::find($v->offering_id);
        if (! $o || ! Checkout::sellable($o, $v)) {
            throw ValidationException::withMessages(['variant' => 'This option is not available.']);
        }
        $bp = ! empty($d['birth_profile']) ? BirthProfile::where('user_id', $request->user()->id)->where('ref', $d['birth_profile'])->value('id') : null;
        try {
            [$b, $r] = $slots->hold($request->user(), $v, $d['start'], $bp, $d['topic'] ?? null, $d['key'], (bool) ($d['use_wallet'] ?? false), $d['practitioner'] ?? null, $d['coupon'] ?? null);
        } catch (RuntimeException $e) {
            return $this->unavailable($e);
        }
        $b = DB::table('bookings')->find($b->id);

        return response()->json($this->payload($r, $request) + ['booking' => ['ref' => $b->ref, 'status' => $b->status]]);
    }

    public function recharge(Request $request): JsonResponse
    {
        $d = $request->validate(['package' => ['nullable', 'integer'], 'amount' => ['nullable', 'numeric'], 'key' => ['required', 'string', 'max:64']]);
        $pkg = Checkout::rechargeChoice($d['package'] ?? null, $d['amount'] ?? null);
        try {
            return response()->json($this->payload($this->checkout->startRecharge($request->user(), $pkg, $d['key']), $request));
        } catch (RuntimeException $e) {
            return $this->unavailable($e);
        }
    }

    public function product(Request $request, Store $store): JsonResponse
    {
        $d = $request->validate(['product' => ['required', 'string', 'size:26'], 'quantity' => ['required', 'integer', 'min:1', 'max:10'], 'key' => ['required', 'string', 'max:64'],
            'address' => ['required', 'array'], 'address.name' => ['required', 'string', 'max:120'], 'address.phone' => ['required', 'regex:/^(?:\+?91)?[6-9]\d{9}$/'],
            'address.line1' => ['required', 'string', 'max:200'], 'address.line2' => ['nullable', 'string', 'max:200'], 'address.city' => ['required', 'string', 'max:100'],
            'address.state' => ['required', 'string', 'max:100'], 'address.pincode' => ['required', 'regex:/^[1-9]\d{5}$/'], 'coupon' => ['nullable', 'string', 'max:32']],
            ['address.phone.regex' => 'Enter a 10-digit Indian mobile number.', 'address.pincode.regex' => 'Enter a 6-digit PIN code.']);
        $a = $d['address'];
        $address = ['name' => $a['name'], 'phone' => $a['phone'], 'line1' => $a['line1'], 'line2' => $a['line2'] ?? null, 'city' => $a['city'], 'state' => $a['state'], 'pincode' => $a['pincode']];
        try {
            return response()->json($this->payload($store->buy($request->user(), $d['product'], (int) $d['quantity'], $address, $d['key'], $d['coupon'] ?? null), $request));
        } catch (RuntimeException $e) {
            return $this->unavailable($e);
        }
    }

    /** Preview a coupon before paying. The order applies it again (and locks it) at checkout. */
    public function checkCoupon(Request $request, Coupons $coupons): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:32'], 'variant' => ['required_without:product', 'nullable', 'string', 'size:26'],
            'product' => ['required_without:variant', 'nullable', 'string', 'size:26'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:10']]);
        if (! empty($d['variant'])) {
            $v = $this->variant($d['variant']);
            $o = Offering::with('family')->find($v->offering_id);
            if (! $o || ! Checkout::sellable($o, $v)) {
                throw ValidationException::withMessages(['variant' => 'This option is not available.']);
            }
            [$scope, $amount] = [$o->family->code, (int) $v->price_minor];
        } else {
            $p = DB::table('products')->where('ref', $d['product'])->where('active', true)->first();
            if (! $p) {
                throw ValidationException::withMessages(['product' => 'This item is not available.']);
            }
            [$scope, $amount] = ['product', (int) $p->price_minor * (int) ($d['quantity'] ?? 1)];
        }
        $q = $coupons->quote($request->user(), $d['code'], $scope, $amount);
        $discount = $scope === 'product' ? min($q['discount'], $amount - 100) : $q['discount'];

        return response()->json(['data' => ['code' => $q['coupon']->code, 'description' => Coupons::describe($q['coupon']),
            'list_minor' => $amount, 'discount_minor' => $discount, 'total_minor' => $amount - $discount]]);
    }

    private function mine(Request $request, string $ref): object
    {
        $o = DB::table('orders')->where('ref', $ref)->where('user_id', $request->user()->id)->first();
        abort_unless($o, 404);

        return $o;
    }

    public function orders(Request $request): JsonResponse
    {
        $orders = DB::table('orders')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(100)->get();
        $preloaded = self::preloadOrders($orders);

        return response()->json(['data' => $orders->map(fn ($o) => self::order($o, $preloaded))]);
    }

    public function show(Request $request, string $ref): JsonResponse
    {
        return response()->json(['data' => self::order($this->mine($request, $ref))]);
    }

    /** Same checks as the website: signature, then the captured amount is confirmed with Razorpay. */
    /** Payment details for an order that is still waiting for payment (e.g. one started by the assistant). */
    public function pay(Request $request, string $ref): JsonResponse
    {
        $o = DB::table('orders')->where('ref', $ref)->where('user_id', $request->user()->id)->first();
        if (! $o) {
            return AuthController::error('not_found', 'Order not found.', 404);
        }
        if ($o->status !== 'pending_payment') {
            return response()->json(['order' => self::order($o), 'razorpay' => null]);
        }
        try {
            return response()->json($this->payload($this->checkout->checkoutPayload($o), $request));
        } catch (RuntimeException $e) {
            return $this->unavailable($e);
        }
    }

    public function verify(Request $request, string $ref): JsonResponse
    {
        $o = $this->mine($request, $ref);
        $d = $request->validate(['razorpay_payment_id' => ['required', 'string', 'max:60'], 'razorpay_order_id' => ['required', 'string', 'max:60'], 'razorpay_signature' => ['required', 'string', 'max:128']]);
        $p = DB::table('payments')->where('order_id', $o->id)->where('provider_order_id', $d['razorpay_order_id'])->first();
        if (! $p || ! $this->rzp->verifyCheckoutSignature($d['razorpay_order_id'], $d['razorpay_payment_id'], $d['razorpay_signature'])) {
            return AuthController::error('payment_unverified', 'We could not verify this payment. If money was deducted, it will be confirmed automatically or refunded.', 422);
        }
        try {
            $cap = collect($this->rzp->orderPayments($d['razorpay_order_id']))->firstWhere('id', $d['razorpay_payment_id']);
            if ($cap && $cap['status'] === 'captured') {
                $this->checkout->applyCapture($d['razorpay_order_id'], $cap['id'], (int) $cap['amount'], $cap['method'] ?? null);
            } else {
                DB::table('payments')->where('id', $p->id)->where('status', '!=', 'captured')->update(['status' => 'authorized', 'provider_payment_id' => $d['razorpay_payment_id'], 'updated_at' => now()]);
            }
        } catch (RuntimeException $e) {
            report($e);
            DB::table('payments')->where('id', $p->id)->where('status', '!=', 'captured')->update(['status' => 'ambiguous', 'provider_payment_id' => $d['razorpay_payment_id'], 'updated_at' => now()]);
        }

        return response()->json(['data' => self::order(DB::table('orders')->find($o->id))]);
    }

    /** POST orders/{ref}/balance {use_wallet}: payment details for the balance of an advance booking. */
    public function balance(Request $request, string $ref): JsonResponse
    {
        $o = $this->mine($request, $ref);
        $d = $request->validate(['use_wallet' => ['nullable', 'boolean']]);
        if (PaymentPlan::balanceDue($o) <= 0) {
            return AuthController::error('nothing_due', 'Nothing is due on this order.', 422);
        }
        try {
            return response()->json($this->payload($this->checkout->startBalance($request->user(), $o, (bool) ($d['use_wallet'] ?? false)), $request), 201);
        } catch (RuntimeException $e) {
            return $this->unavailable($e);
        }
    }

    public function cancel(Request $request, string $ref): JsonResponse
    {
        $o = $this->mine($request, $ref);
        if (Checkout::paymentInProgress($o)) {
            return AuthController::error('payment_in_progress', 'Your payment is being confirmed; please wait a few minutes.', 409);
        }
        $this->checkout->cancel($o);

        return response()->json(['data' => self::order(DB::table('orders')->find($o->id))]);
    }

    // ---------- public ----------
    public static function productToApi(object $p): array
    {
        return ['ref' => $p->ref, 'slug' => $p->slug, 'name' => $p->name, 'category' => $p->category, 'summary' => $p->summary, 'description' => $p->description,
            'weight' => $p->weight, 'origin' => $p->origin, 'certification' => $p->certification, 'price_minor' => (int) $p->price_minor,
            'in_stock' => $p->stock > 0, 'max_per_order' => min((int) $p->max_per_order, max(1, (int) $p->stock)), 'image_url' => $p->image_path ? url('/'.ltrim($p->image_path, '/')) : null,
            'thumb_url' => self::thumbUrl($p->image_path)];
    }

    /** Square 400 px copy next to the photo (images/store/x-thumb.jpg) when it exists, else the photo. */
    private static function thumbUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        $thumb = preg_replace('/(\.\w+)$/', '-thumb$1', ltrim($path, '/'));

        return url('/'.(is_file(public_path($thumb)) ? $thumb : ltrim($path, '/')));
    }

    public function products(Request $request): JsonResponse
    {
        return response()->json(['data' => DB::table('products')->where('active', true)->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->orderBy('sort')->orderBy('name')->get()->map(fn ($p) => self::productToApi($p))]);
    }

    public function productShow(string $slug): JsonResponse
    {
        $p = DB::table('products')->where('slug', $slug)->where('active', true)->first();

        // The full product page: benefits, how to wear, cautions, specifications and FAQs.
        return $p ? response()->json(['data' => self::productToApi($p) + ['guide' => ProductGuide::for($p)]]) : AuthController::error('not_found', 'Item not found.', 404);
    }

    public function practitioners(Request $request): JsonResponse
    {
        $tier = Practitioners::TIER_OFFERINGS[(string) $request->query('offering')] ?? null;

        return response()->json(['data' => $tier ? Practitioners::forTier($tier)->map(fn ($p) => Practitioners::toApi($p)) : []]);
    }
}
