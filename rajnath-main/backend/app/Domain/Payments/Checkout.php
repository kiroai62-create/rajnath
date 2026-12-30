<?php

namespace App\Domain\Payments;

use App\Domain\Booking\Slots;
use App\Domain\Ledger\InsufficientFunds;
use App\Domain\Ledger\Ledger;
use App\Domain\Legal\LegalDocuments;
use App\Domain\Notify\Notifier;
use App\Domain\Notify\StaffAlerts;
use App\Domain\Palmistry\PalmReadings;
use App\Domain\Puja\PujaBookings;
use App\Domain\Reports\ReportJobs;
use App\Domain\Store\Store;
use App\Domain\WhatsApp\LeadFollowUps;
use App\Models\Offering;
use App\Models\OfferingVariant;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Services other than consultations with Acharya Ji are booked with an advance (PaymentPlan, 5 %
 * by default); the balance is a second "service" order linked by parent_order_id and is paid when
 * the work is done. Acharya Ji's consultations, products and wallet top-ups are paid in full.
 *
 * Order lifecycle:
 *   pending_payment ──capture──▶ paid ──refund──▶ partially_refunded / refunded
 *          └──cancel/fail──▶ cancelled / failed
 * Captures are applied exactly once, whether they arrive via the browser callback, the webhook
 * or reconciliation polling (idempotency key = provider payment id). Amount mismatches are
 * never accepted.
 *
 * Wallet money used for an order is reserved when the order is created (customer_wallet → wallet_hold,
 * ledger key wallet-hold:{ref}), so it cannot be spent twice while the card part is being paid. Payment
 * takes it from the hold; cancelling or expiry gives it back (wallet-release:{ref}).
 */
class Checkout
{
    public function __construct(private Razorpay $rzp, private Ledger $ledger, private AuditLogger $audit, private Coupons $coupons, private Invoices $invoices) {}

    public function startServiceOrder(User $user, OfferingVariant $variant, bool $useWallet, string $idempotencyKey, array $extra = [], ?string $couponCode = null): array
    {
        $o = Offering::with(['translations', 'family'])->findOrFail($variant->offering_id);
        // Offering::public() also leaves out retired families (online puja and chadhava are requested, not bought).
        if (! self::sellable($o, $variant)) {
            self::discardDetails($extra);
            throw ValidationException::withMessages(['variant' => 'This option cannot be bought online yet.']);
        }
        if (Slots::bookable($variant) && ! isset($extra['booking_ref'])) {
            throw ValidationException::withMessages(['variant' => 'Choose a consultation time first.']);
        }
        $snapshot = [
            'offering' => ['ref' => $o->ref, 'slug' => $o->slug, 'title' => $o->t('en')?->title, 'family' => $o->family->code],
            'variant' => ['ref' => $variant->ref, 'name' => $variant->name, 'mode' => $variant->mode, 'duration_min' => $variant->duration_min, 'participants' => $variant->participants, 'urgent' => $variant->urgent],
            'price_minor' => $variant->price_minor, 'currency' => 'INR', 'terms_version' => LegalDocuments::consentVersion(),
            'disclaimer' => $o->t('en')?->disclaimer,
        ] + $extra;
        $amount = (int) $variant->price_minor;
        if (ReportJobs::printed($o->slug) && ($fee = ReportJobs::deliveryFee()) > 0) {
            // Printed and posted: the delivery charge is part of the order total and shown on the checkout.
            $snapshot['delivery_minor'] = $fee;
            $amount += $fee;
        }
        $snapshot['payment_plan'] = app(PaymentPlan::class)->forOffering($o, $variant);

        try {
            $r = $this->start($user, 'service', $amount, $snapshot, $useWallet, $idempotencyKey, $couponCode);
        } catch (\Throwable $e) {
            self::discardDetails($extra);
            throw $e;
        }
        if ((json_decode($r['order']->snapshot, true)['details'] ?? null) != ($extra['details'] ?? null)) {
            self::discardDetails($extra);   // a repeated submit returned the earlier order, which keeps its own photos
        }

        return $r;
    }

    /** Whether this offering and option can be bought online now (public, active, priced). */
    public static function sellable(Offering $o, OfferingVariant $variant): bool
    {
        return $variant->active && $variant->price_minor !== null && $variant->price_minor > 0
            && Offering::public()->whereKey($o->id)->exists();
    }

    /** Deletes palm photos stored for an order that was not created (or a repeated submit). */
    private static function discardDetails(array $extra): void
    {
        $palm = $extra['details']['palm'] ?? null;
        if ($palm) {
            rescue(fn () => Storage::disk(ServiceDetails::DISK)->delete(array_filter([$palm['left_photo'] ?? null, $palm['right_photo'] ?? null])), null, true);
        }
    }

    /**
     * Cheap checks before details (palm photos) are stored: the existing order of a repeated submit, or the
     * "too many unpaid orders" refusal.
     *
     * @throws ValidationException
     */
    public function precheck(User $user, string $key): ?object
    {
        $existing = DB::table('orders')->where('idempotency_key', 'u'.$user->id.':'.$key)->first();
        if ($existing) {
            return $existing;
        }
        $this->assertFewUnpaid($user);

        return null;
    }

    /** @throws ValidationException */
    private function assertFewUnpaid(User $user): void
    {
        if (DB::table('orders')->where('user_id', $user->id)->where('status', 'pending_payment')->where('created_at', '>', now()->subHour())->count() >= 6) {
            throw ValidationException::withMessages(['variant' => 'You have several unpaid orders. Please pay or cancel one of them first.']);
        }
    }

    public function startProductOrder(User $user, array $snapshot, string $idempotencyKey, ?string $couponCode = null): array
    {
        return $this->start($user, 'product', (int) $snapshot['price_minor'], $snapshot, false, $idempotencyKey, $couponCode);
    }

    /** Smallest and largest wallet top-up the customer may type in (paise). */
    public const RECHARGE_MIN = 10000;

    public const RECHARGE_MAX = 10000000;

    /**
     * A wallet top-up: an active package by id, or an amount the customer typed in rupees (no bonus).
     *
     * @throws ValidationException when neither is valid
     */
    public static function rechargeChoice(mixed $packageId, mixed $rupees): object
    {
        if ($packageId !== null && $packageId !== '') {
            $pkg = DB::table('recharge_packages')->where('id', (int) $packageId)->where('active', true)->first();
            if ($pkg) {
                return $pkg;
            }
        }
        $minor = is_numeric($rupees) ? (int) round(((float) $rupees) * 100) : 0;
        if ($minor < self::RECHARGE_MIN || $minor > self::RECHARGE_MAX) {
            throw ValidationException::withMessages(['amount' => 'Choose an amount, or enter between ₹'.(self::RECHARGE_MIN / 100).' and ₹'.number_format(self::RECHARGE_MAX / 100).'.']);
        }

        return (object) ['id' => null, 'amount_minor' => $minor, 'bonus_minor' => 0];
    }

    public function startRecharge(User $user, object $package, string $idempotencyKey): array
    {
        return $this->start($user, 'recharge', (int) $package->amount_minor, ['package_id' => $package->id, 'amount_minor' => (int) $package->amount_minor, 'bonus_minor' => (int) $package->bonus_minor], false, $idempotencyKey);
    }

    private function start(User $user, string $kind, int $amount, array $snapshot, bool $useWallet, string $key, ?string $couponCode = null): array
    {
        $key = 'u'.$user->id.':'.$key;
        $existing = DB::table('orders')->where('idempotency_key', $key)->first();
        if ($existing) {
            return $this->checkoutPayload($existing);
        }
        $this->assertFewUnpaid($user);

        $couponCode = $kind === 'recharge' ? null : (Coupons::normalise($couponCode) ?: null);
        $order = DB::transaction(function () use ($user, $kind, $amount, $snapshot, $useWallet, $key, $couponCode) {
            $list = $amount;
            $coupon = null;
            $discount = 0;
            if ($couponCode !== null) {
                $scope = $kind === 'product' ? 'product' : ($snapshot['offering']['family'] ?? 'service');
                ['coupon' => $coupon, 'discount' => $discount] = $this->coupons->quote($user, $couponCode, $scope, $amount, lock: true);
                if ($kind === 'product') {
                    $discount = min($discount, $amount - 100);   // gem orders always go through the gateway (delivery address checks)
                }
                $amount -= $discount;
                $snapshot['coupon'] = ['code' => $coupon->code, 'discount_minor' => $discount, 'description' => Coupons::describe($coupon)];
            }
            $balanceDue = 0;
            if ($kind === 'service' && ($snapshot['payment_plan']['type'] ?? '') === 'advance') {
                // Advance booking: this order is the advance; the rest is paid after the work.
                $full = $amount;
                $advance = PaymentPlan::advanceOf($full, (int) $snapshot['payment_plan']['percent']);
                $snapshot['payment_plan'] += ['full_minor' => $full, 'advance_minor' => $advance, 'balance_minor' => $full - $advance];
                $balanceDue = $full - $advance;
                $amount = $advance;
                $list = $advance;   // the invoice for this order shows the advance; the coupon is already inside the full price
                $discount = 0;
            }
            $walletApplied = 0;
            $wallet = null;
            if ($useWallet && $kind === 'service') {
                // Read the balance under the wallet's row lock, then reserve it in the same transaction.
                $wallet = $this->ledger->wallet($user->id);
                $balance = (int) DB::table('ledger_accounts')->where('id', $wallet->id)->lockForUpdate()->value('balance_minor');
                $walletApplied = max(0, min($amount, $balance));
            }
            $ref = (string) Str::ulid();
            $id = DB::table('orders')->insertGetId([
                'ref' => $ref, 'user_id' => $user->id, 'kind' => $kind, 'status' => 'pending_payment',
                'subtotal_minor' => $amount, 'list_minor' => $list, 'discount_minor' => $discount, 'coupon_id' => $coupon?->id,
                'wallet_applied_minor' => $walletApplied, 'payable_minor' => $amount - $walletApplied,
                'balance_due_minor' => $balanceDue, 'parent_order_id' => $snapshot['balance_of_id'] ?? null,
                'currency' => 'INR', 'snapshot' => json_encode($snapshot), 'idempotency_key' => $key, 'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($coupon) {
                DB::table('coupon_redemptions')->insert(['coupon_id' => $coupon->id, 'order_id' => $id, 'user_id' => $user->id, 'discount_minor' => (int) ($snapshot['coupon']['discount_minor'] ?? $discount), 'created_at' => now()]);
            }
            if ($walletApplied > 0) {
                $this->ledger->post('wallet_hold', 'wallet-hold:'.$ref, [[$wallet, 'debit', $walletApplied], [$this->ledger->hold($user->id), 'credit', $walletApplied]],
                    'Reserved for order '.$ref, 'order', $id);
            }
            $order = DB::table('orders')->find($id);
            if ((int) $order->payable_minor === 0) {
                // Fully paid from the wallet: paid in the same transaction that reserved the money.
                $this->markPaid($order, null);
            }

            return $order;
        });

        if ((int) $order->payable_minor === 0) {
            return ['order' => DB::table('orders')->find($order->id), 'razorpay' => null];
        }
        try {
            $this->ensureGatewayOrder($order, throw: true);
        } catch (\RuntimeException $e) {
            // The order exists but cannot be paid now: cancel it so its slot, stock, coupon and wallet hold are released.
            $this->cancel($order, 'gateway');
            throw $e;
        }
        $this->audit->record('order.created', null, ['order' => $order->ref, 'kind' => $kind, 'amount' => $amount], $user);

        return $this->checkoutPayload($order);
    }

    /**
     * Starts (or resumes) the balance payment of an advance order. Returns the checkout payload
     * of the balance order.
     *
     * @throws ValidationException when nothing is due
     */
    public function startBalance(User $user, object $parent, bool $useWallet = false): array
    {
        abort_unless((int) $parent->user_id === (int) $user->id, 404);

        // The parent order is locked so two clicks cannot both open (or pay from the wallet) a balance order;
        // the second waits and then finds the first one.
        return DB::transaction(function () use ($user, $parent, $useWallet) {
            $parent = DB::table('orders')->where('id', $parent->id)->lockForUpdate()->first();
            $due = PaymentPlan::balanceDue($parent);
            if ($due <= 0) {
                throw ValidationException::withMessages(['order' => 'Nothing is due on this order.']);
            }
            if ($pending = PaymentPlan::pendingBalanceOrder($parent)) {
                return $this->checkoutPayload($pending);
            }
            $attempt = DB::table('orders')->where('parent_order_id', $parent->id)->count();

            return $this->startBalanceOrder($user, $parent, $due, $useWallet, 'balance:'.$parent->ref.':'.$due.':'.$attempt);
        });
    }

    private function startBalanceOrder(User $user, object $parent, int $due, bool $useWallet, string $key): array
    {
        $snap = json_decode($parent->snapshot, true);
        $balanceSnap = array_intersect_key($snap, array_flip(['offering', 'variant', 'currency', 'terms_version', 'booking_ref']));
        $balanceSnap['payment_plan'] = ['type' => 'balance', 'full_minor' => $snap['payment_plan']['full_minor'] ?? null, 'balance_minor' => $due];
        $balanceSnap['balance_of'] = $parent->ref;
        $balanceSnap['balance_of_id'] = $parent->id;
        $balanceSnap['price_minor'] = $due;
        unset($balanceSnap['booking_ref']);   // the balance never re-books a slot
        $balanceSnap['balance_booking_ref'] = $snap['booking_ref'] ?? null;

        return $this->start($user, 'service', $due, $balanceSnap, $useWallet, $key);
    }

    /**
     * Every detail of a paid booking for the confirmation (email, app and WhatsApp): service, option, date and time,
     * mode, amount paid, balance, order number and what happens next.
     */
    public static function bookingDetails(object $order, array $snap): string
    {
        $m = fn (int $v) => '₹'.number_format($v / 100, 2);
        $lines = ['Service: '.($snap['offering']['title'] ?? 'Service'), 'Option: '.($snap['variant']['name'] ?? '')];
        $b = isset($snap['booking_ref']) ? DB::table('bookings')->where('ref', $snap['booking_ref'])->first() : null;
        if ($b) {
            $lines[] = 'Date and time: '.Slots::when($b);
            $lines[] = 'Mode: '.(OfferingVariant::MODES[$b->mode] ?? ucfirst((string) $b->mode));
            if (! empty($snap['variant']['duration_min'])) {
                $lines[] = 'Duration: '.$snap['variant']['duration_min'].' minutes';
            }
            if ($b->practitioner_id && ($name = DB::table('practitioners')->where('id', $b->practitioner_id)->value('display_name'))) {
                $lines[] = 'Astrologer: '.$name;
            }
        }
        $plan = $snap['payment_plan'] ?? ['type' => 'full'];
        $lines[] = 'Paid: '.$m((int) $order->subtotal_minor).((int) $order->wallet_applied_minor > 0 ? ' (wallet '.$m((int) $order->wallet_applied_minor).')' : '');
        if (($plan['type'] ?? '') === 'advance') {
            $lines[] = 'Full price: '.$m((int) ($plan['full_minor'] ?? 0)).' · balance '.$m((int) ($plan['balance_minor'] ?? 0)).' after the work is ready';
        }
        if (! empty($snap['coupon']['code'])) {
            $lines[] = 'Coupon: '.$snap['coupon']['code'];
        }
        $lines[] = 'Order: '.$order->ref;

        return implode("\n", array_filter($lines, fn ($l) => trim((string) $l) !== '' && ! str_ends_with((string) $l, ': ')));
    }

    public static function label(string $kind, array $snap): string
    {
        $suffix = match ($snap['payment_plan']['type'] ?? null) {
            'advance' => ' ('.$snap['payment_plan']['percent'].'% advance)',
            'balance' => ' (balance payment)',
            default => '',
        };

        return match ($kind) {
            'recharge' => 'Wallet recharge',
            'product' => $snap['product']['name'].' × '.$snap['quantity'],
            default => $snap['offering']['title'].' — '.$snap['variant']['name'].$suffix,
        };
    }

    /**
     * The Razorpay order for an unpaid order. Created now when it is missing (for example when Razorpay did not
     * answer while the booking was made), so the customer can always pay from the checkout page.
     */
    public function ensureGatewayOrder(object $order, bool $throw = false): ?object
    {
        if ($order->status !== 'pending_payment' || (int) $order->payable_minor <= 0) {
            return null;
        }
        $p = DB::table('payments')->where('order_id', $order->id)->whereIn('status', ['created', 'failed'])
            ->where('amount_minor', (int) $order->payable_minor)->orderByDesc('id')->first();
        if ($p) {
            return $p;
        }
        if (DB::table('payments')->where('order_id', $order->id)->whereIn('status', ['authorized', 'ambiguous', 'mismatch', 'captured'])->exists()) {
            return null;   // a payment is already being confirmed: never open a second one (no double charge)
        }
        try {
            $rzpOrder = $this->rzp->createOrder((int) $order->payable_minor, $order->ref, ['order_ref' => $order->ref]);
        } catch (\RuntimeException $e) {
            if ($throw) {
                throw $e;
            }
            report($e);

            return null;
        }
        DB::table('payments')->insert([
            'ref' => (string) Str::ulid(), 'order_id' => $order->id, 'provider_order_id' => $rzpOrder['id'],
            'amount_minor' => $order->payable_minor, 'status' => 'created', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('payments')->where('provider_order_id', $rzpOrder['id'])->first();
    }

    public function checkoutPayload(object $order): array
    {
        $p = $order->status === 'pending_payment' ? $this->ensureGatewayOrder($order) : null;
        $key = $this->rzp->keyId();

        return ['order' => $order, 'razorpay' => $p && $key ? ['key' => $key, 'order_id' => $p->provider_order_id, 'amount' => (int) $p->amount_minor, 'currency' => 'INR'] : null];
    }

    /** Apply a captured payment once. Returns a short result string. */
    public function applyCapture(string $providerOrderId, string $providerPaymentId, int $amountMinor, ?string $method = null): string
    {
        return DB::transaction(function () use ($providerOrderId, $providerPaymentId, $amountMinor, $method) {
            $p = DB::table('payments')->where('provider_order_id', $providerOrderId)->lockForUpdate()->first();
            if (! $p) {
                return 'unknown_order';
            }
            $order = DB::table('orders')->where('id', $p->order_id)->lockForUpdate()->first();
            if ($p->status === 'captured') {
                if ($p->provider_payment_id === $providerPaymentId) {
                    return 'duplicate';
                }
                // A second payment was captured on the same Razorpay order (for example a late UPI approval): the
                // customer paid twice. Recorded once for finance to refund.
                $this->ledger->post('payment_capture_orphan', 'cap:'.$providerPaymentId, [[$this->ledger->account('gateway_clearing', 'asset'), 'debit', $amountMinor],
                    [$this->ledger->account('refunds_payable', 'liability'), 'credit', $amountMinor]], 'Second capture', 'order', $order->id);
                Reconciler::finding('second_capture', 'critical', 'order:'.$order->ref, "Payment $providerPaymentId (₹".number_format($amountMinor / 100, 2).') was captured after the order was already paid. Refund required.');

                return 'second_payment';
            }
            if ($amountMinor !== (int) $p->amount_minor) {
                // "mismatch" is not polled again by the Reconciler, so the finding is raised once; finance resolves it.
                DB::table('payments')->where('id', $p->id)->update(['status' => 'mismatch', 'error' => "Amount mismatch: got $amountMinor", 'updated_at' => now()]);
                Reconciler::finding('amount_mismatch', 'critical', 'order:'.$order->ref, "Expected {$p->amount_minor}, provider reported $amountMinor for $providerPaymentId.");

                return 'amount_mismatch';
            }
            DB::table('payments')->where('id', $p->id)->update(['status' => 'captured', 'provider_payment_id' => $providerPaymentId, 'method' => $method, 'captured_at' => now(), 'updated_at' => now()]);
            if ($order->status !== 'pending_payment') {
                // Paid after the order was cancelled: money must go back. Recorded for finance.
                DB::table('reconciliation_findings')->insert(['check' => 'capture_after_cancel', 'severity' => 'warning', 'subject' => 'order:'.$order->ref, 'detail' => "Payment $providerPaymentId captured while order was {$order->status}. Refund required.", 'created_at' => now(), 'updated_at' => now()]);
                $clearing = $this->ledger->account('gateway_clearing', 'asset');
                $this->ledger->post('payment_capture_orphan', 'cap:'.$providerPaymentId, [[$clearing, 'debit', $amountMinor], [$this->ledger->account('refunds_payable', 'liability'), 'credit', $amountMinor]], 'Capture after cancel', 'order', $order->id);

                return 'captured_after_cancel';
            }
            try {
                DB::transaction(fn () => $this->markPaid($order, $providerPaymentId));
            } catch (InsufficientFunds) {
                // Only for orders made before wallet holds existed: the wallet part was spent meanwhile. The capture is
                // kept (payment captured, money owed back) and the order is cancelled for a refund; never thrown.
                $this->cancel($order, 'wallet_short');
                $this->ledger->post('payment_capture_orphan', 'cap:'.$providerPaymentId, [[$this->ledger->account('gateway_clearing', 'asset'), 'debit', $amountMinor],
                    [$this->ledger->account('refunds_payable', 'liability'), 'credit', $amountMinor]], 'Capture with wallet shortfall', 'order', $order->id);
                Reconciler::finding('wallet_shortfall', 'critical', 'order:'.$order->ref, "Payment $providerPaymentId captured, but the wallet part (₹".number_format($order->wallet_applied_minor / 100, 2).') was no longer available. Order cancelled: refund the payment or collect the shortfall.');

                return 'wallet_shortfall';
            }

            return 'applied';
        });
    }

    private function markPaid(object $order, ?string $paymentId): void
    {
        $snap = json_decode($order->snapshot, true);
        $clearing = $this->ledger->account('gateway_clearing', 'asset');
        $wallet = $this->ledger->wallet($order->user_id);
        $lines = [];
        if ($order->kind === 'recharge') {
            $lines[] = [$clearing, 'debit', (int) $order->payable_minor];
            $lines[] = [$wallet, 'credit', (int) $order->payable_minor];
            if (($snap['bonus_minor'] ?? 0) > 0) {
                $lines[] = [$this->ledger->account('bonus_expense', 'expense'), 'debit', (int) $snap['bonus_minor']];
                $lines[] = [$wallet, 'credit', (int) $snap['bonus_minor']];
            }
        } else {
            if ($order->payable_minor > 0) {
                $lines[] = [$clearing, 'debit', (int) $order->payable_minor];
            }
            if ($order->wallet_applied_minor > 0) {
                // Reserved at order creation (older orders without a hold are taken from the wallet itself).
                $lines[] = [$this->ledger->hasTransaction('wallet-hold:'.$order->ref) ? $this->ledger->hold($order->user_id) : $wallet, 'debit', (int) $order->wallet_applied_minor];
            }
            // GST included in the price is a liability, not revenue (only when the owner has turned GST on).
            $tax = $this->invoices->enabled() ? Invoices::taxIncluded((int) $order->subtotal_minor, $this->invoices->rateFor($order->kind)) : 0;
            $lines[] = [$this->ledger->account('revenue', 'revenue'), 'credit', (int) $order->subtotal_minor - $tax];
            if ($tax > 0) {
                $lines[] = [$this->ledger->account('gst_output', 'liability'), 'credit', $tax];
            }
            DB::table('orders')->where('id', $order->id)->update(['tax_minor' => $tax]);
            $order->tax_minor = $tax;
        }
        $kind = ['recharge' => 'wallet_recharge', 'product' => 'product_sale'][$order->kind] ?? 'service_purchase';
        $memo = $snap['offering']['title'] ?? ($snap['product']['name'] ?? 'Wallet recharge');
        $lines = array_values(array_filter($lines, fn ($l) => $l[2] > 0));   // a fully discounted order moves no money
        if ($lines) {
            $this->ledger->post($kind, 'order-paid:'.$order->ref, $lines, $memo, 'order', $order->id);
        }
        DB::table('orders')->where('id', $order->id)->update(['status' => 'paid', 'paid_at' => now(), 'updated_at' => now()]);
        if (in_array($order->kind, ['service', 'product'], true)) {
            $this->invoices->issueForOrder(DB::table('orders')->find($order->id));
        }
        $this->audit->record('order.paid', null, ['order' => $order->ref, 'payment' => $paymentId], null, 'system');
        $this->fulfil(DB::table('orders')->find($order->id), $snap);
    }

    /** Starts post-payment work for the item bought. Runs inside the capture transaction. */
    private function fulfil(object $order, array $snap): void
    {
        if ($order->kind === 'product') {
            app(Store::class)->onPaid($order);

            return;
        }
        if ($order->kind !== 'service') {
            return;
        }
        if (isset($snap['balance_of'])) {
            $this->onBalancePaid($order, $snap);

            return;
        }
        $slug = $snap['offering']['slug'] ?? null;
        $family = $snap['offering']['family'] ?? null;
        if (PalmReadings::isPalmOrder($snap)) {
            app(PalmReadings::class)->onOrderPaid($order);
        } elseif (isset($snap['booking_ref'])) {
            app(Slots::class)->onOrderPaid($order);
        } elseif (in_array($family, ['puja', 'chadhava'], true)) {
            app(PujaBookings::class)->onOrderPaid($order, $snap);
        } elseif (in_array($family, ['report', 'bundle', 'written_question'], true)) {
            app(ReportJobs::class)->onOrderPaid($order, $snap);
        }
        $this->paidNotice($order, $snap);
        rescue(fn () => app(LeadFollowUps::class)->onOrderPaid($order), null, true);   // the lead became a booking
        $customer = DB::table('users')->where('id', $order->user_id)->value('name');
        app(StaffAlerts::class)->send('bookings.view', 'Paid: '.self::label($order->kind, $snap),
            ($customer ?: 'A customer').' paid ₹'.number_format($order->subtotal_minor / 100, 2).' for '.self::label($order->kind, $snap).' (order '.$order->ref.').'
            .(self::next($order) === null && $order->kind === 'service' && ! in_array($snap['details']['kind'] ?? '', ['palm', 'puja', 'report', 'question'], true) ? ' Please call the customer to fix the date.' : '')
            .(($v = ServiceDetails::visit($snap)) ? "\nVisit: ".implode(', ', array_filter([$v['address'], $v['city'], $v['preferred_date'] ? 'preferred '.$v['preferred_date'] : null, $v['phone'], $v['notes']])) : ''), route('admin.dashboard'));
    }

    /** The balance of an advance order was paid: nothing is due any more and the full deliverable unlocks. */
    private function onBalancePaid(object $order, array $snap): void
    {
        $parent = DB::table('orders')->where('id', (int) ($snap['balance_of_id'] ?? $order->parent_order_id))->lockForUpdate()->first();
        if (! $parent) {
            return;
        }
        if (! DB::table('orders')->where('id', $parent->id)->where('balance_due_minor', '>', 0)->update(['balance_due_minor' => 0, 'balance_paid_at' => now(), 'updated_at' => now()])) {
            Reconciler::finding('balance_paid_twice', 'critical', 'order:'.$parent->ref, 'Balance order '.$order->ref.' was paid after the balance was already settled. Refund ₹'.number_format($order->subtotal_minor / 100, 2).'.');

            return;
        }
        $this->audit->record('order.balance_paid', null, ['order' => $parent->ref, 'balance_order' => $order->ref], null, 'system');
        $ready = DB::table('report_jobs')->where('order_id', $parent->id)->where('status', 'completed')->exists()
            || DB::table('palm_readings')->where('order_id', $parent->id)->where('status', 'completed')->exists();
        app(Notifier::class)->send((int) $order->user_id, 'order', 'Balance received — thank you',
            'We received ₹'.number_format($order->subtotal_minor / 100, 2).' for '.($snap['offering']['title'] ?? 'your service').'. Nothing more is due.'
            .($ready ? ' Your complete report is unlocked: download it from your account.' : ''), $parent->ref, route('account.receipt', $parent->ref));
        $customer = DB::table('users')->where('id', $order->user_id)->value('name');
        app(StaffAlerts::class)->send('bookings.view', 'Balance paid: '.($snap['offering']['title'] ?? 'service'),
            ($customer ?: 'A customer').' paid the balance of ₹'.number_format($order->subtotal_minor / 100, 2).' (order '.$parent->ref.').', route('admin.dashboard'));
    }

    /** "Payment received" with the customer's next step. Slot bookings send their own confirmation. */
    private function paidNotice(object $order, array $snap): void
    {
        if (isset($snap['booking_ref'])) {
            return;
        }
        $next = self::next($order);
        $step = match ($next['type'] ?? null) {
            'palm_upload' => ' Next: upload photos of both palms.',
            'puja_details' => ' Next: add the sankalp details (names, gotra) for the puja.',
            'report_details' => ' Next: choose the birth details for your report.',
            'shipment' => ' We will email you when it is dispatched.',
            null => $order->kind !== 'service' ? '' : (isset($snap['details']) && ($snap['details']['kind'] ?? '') !== 'visit'
                ? ' Your details are with our team; we will update you at every step.'
                : ' Our team will call you within one working day to fix the date and time.'),
            default => '',
        };
        $plan = $snap['payment_plan'] ?? [];
        $balance = ($plan['type'] ?? '') === 'advance' && ($plan['balance_minor'] ?? 0) > 0
            ? ' Balance of ₹'.number_format($plan['balance_minor'] / 100, 2).' is paid after the work is ready.' : '';
        $title = $order->kind === 'service' ? 'Booking confirmed' : 'Payment received';
        app(Notifier::class)->send((int) $order->user_id, 'order', $title,
            ($order->kind === 'service' ? "Thank you, your booking is confirmed.\n".self::bookingDetails($order, $snap)."\n" : 'We received ₹'.number_format($order->subtotal_minor / 100, 2).' for '.self::label($order->kind, $snap).'.')
            .$step.($order->kind === 'service' ? '' : $balance), $order->ref, route('account.receipt', $order->ref));
    }

    /**
     * Where the work of a service order stands, for the customer's order list, the receipt, the app and the admin:
     * state (waiting|working|review|ready|scheduled|done), a short label, the customer page and the admin page.
     *
     * $preloaded: rows from preloadWork() for a list of orders (no queries per order).
     *
     * @param  array<string, array<int, object>>|null  $preloaded
     * @return array{state: string, label: string, link: ?string, admin_link: ?string}|null
     */
    public static function workStatus(object $order, ?array $preloaded = null): ?array
    {
        if ($order->kind !== 'service' || ! in_array($order->status, ['paid', 'partially_refunded'], true) || ! empty($order->parent_order_id)) {
            return null;
        }
        $find = self::finder($order, $preloaded);
        $due = PaymentPlan::balanceDue($order);
        $balance = $due > 0 ? ' · balance ₹'.number_format($due / 100, 2).' to download' : '';
        if ($j = $find('report_jobs')) {
            [$state, $label] = match ($j->status) {
                'cancelled' => ['done', 'Cancelled'],
                'awaiting_details' => ['waiting', 'Waiting for your birth details'],
                'in_preparation' => $j->ai_drafted_at ? ['review', 'Being checked by Acharya Ji'] : ['working', 'Your report is being prepared'],
                default => ['ready', ($due > 0 ? 'Report ready — preview' : 'Report ready to download').$balance],
            };

            return ['state' => $state, 'label' => $label, 'link' => route('account.reports.show', $j->ref), 'admin_link' => route('admin.ops.report', $j->ref)];
        }
        if ($p = $find('palm_readings')) {
            [$state, $label] = match ($p->status) {
                'cancelled' => ['done', 'Cancelled'],
                'awaiting_photos', 'needs_new_photos' => ['waiting', 'Waiting for your palm photos'],
                'completed' => ['ready', ($due > 0 ? 'Reading ready — preview' : 'Reading ready to download').$balance],
                default => ['working', 'Acharya Ji\'s team is reading your palms'],
            };

            return ['state' => $state, 'label' => $label, 'link' => route('account.palm.show', $p->ref), 'admin_link' => route('admin.palm.show', $p->ref)];
        }
        if ($b = $find('bookings')) {
            [$state, $label] = match ($b->status) {
                'confirmed' => ['scheduled', 'Consultation on '.Slots::when($b)],
                'completed' => ['done', 'Consultation completed'],
                'no_show' => ['done', 'Consultation missed'],
                default => ['done', ucfirst(str_replace('_', ' ', (string) $b->status))],
            };

            return ['state' => $state, 'label' => $label, 'link' => route('account.bookings'), 'admin_link' => route('admin.ops.bookings')];
        }
        if ($pb = $find('puja_bookings')) {
            [$state, $label] = match ($pb->status) {
                'awaiting_details' => ['waiting', 'Waiting for the sankalp details'],
                'scheduled' => ['scheduled', 'Puja fixed for '.Carbon::parse($pb->scheduled_at, 'UTC')->tz('Asia/Kolkata')->format('D, d M Y, g:i A').' IST'],
                'performed', 'completed' => ['done', 'Puja performed'],
                'cancelled' => ['done', 'Cancelled'],
                default => ['working', 'Our team is fixing the date'],
            };

            return ['state' => $state, 'label' => $label, 'link' => route('account.puja.show', $pb->ref), 'admin_link' => route('admin.ops.puja', $pb->ref)];
        }
        if (! empty($order->appointment_at)) {
            return ['state' => 'scheduled', 'label' => 'Fixed for '.Carbon::parse($order->appointment_at, 'UTC')->tz('Asia/Kolkata')->format('D, d M Y, g:i A').' IST',
                'link' => route('account.receipt', $order->ref), 'admin_link' => route('admin.finance.order', $order->ref)];
        }

        return ['state' => 'working', 'label' => 'Our team will call you to fix the date and time', 'link' => route('account.receipt', $order->ref), 'admin_link' => route('admin.finance.order', $order->ref)];
    }

    /**
     * The customer's next step for a paid order, used by the web receipt, the app and notices.
     *
     * @param  array<string, array<int, object>>|null  $preloaded  rows from preloadWork()
     */
    public static function next(object $order, ?array $preloaded = null): ?array
    {
        $find = self::finder($order, $preloaded);
        if ($order->kind === 'product') {
            return ['type' => 'shipment', 'ref' => $order->ref];
        }
        if ($b = $find('bookings')) {
            return ['type' => 'booking', 'ref' => $b->ref];
        }
        if (($p = $find('palm_readings')) && in_array($p->status, ['awaiting_photos', 'needs_new_photos'], true)) {
            return ['type' => 'palm_upload', 'ref' => $p->ref];
        }
        if (($p = $find('puja_bookings')) && $p->status === 'awaiting_details') {
            return ['type' => 'puja_details', 'ref' => $p->ref];
        }
        if (($j = $find('report_jobs')) && $j->status === 'awaiting_details') {
            return ['type' => 'report_details', 'ref' => $j->ref];
        }

        return null;
    }

    /** Tables holding the work of an order (one row per order). */
    private const WORK_TABLES = ['report_jobs', 'palm_readings', 'bookings', 'puja_bookings'];

    /**
     * The work rows (report, palm reading, booking, puja) of many orders in one query per table, keyed by order id,
     * for workStatus() and next() on order lists.
     *
     * @param  iterable<object>  $orders
     * @return array<string, array<int, object>>
     */
    public static function preloadWork(iterable $orders): array
    {
        $ids = collect($orders)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $out = [];
        foreach (self::WORK_TABLES as $table) {
            $out[$table] = $ids ? DB::table($table)->whereIn('order_id', $ids)->orderBy('id')->get()->groupBy('order_id')->map(fn ($rows) => $rows->first())->all() : [];
        }

        return $out;
    }

    /** @return \Closure(string): ?object */
    private static function finder(object $order, ?array $preloaded): \Closure
    {
        return $preloaded !== null
            ? fn (string $table) => $preloaded[$table][$order->id] ?? null
            : fn (string $table) => DB::table($table)->where('order_id', $order->id)->orderBy('id')->first();
    }

    public function markFailed(string $providerOrderId, ?string $paymentId, string $error): void
    {
        DB::table('payments')->where('provider_order_id', $providerOrderId)->where('status', '!=', 'captured')
            ->update(['status' => 'failed', 'provider_payment_id' => DB::raw('COALESCE(provider_payment_id, '.DB::getPdo()->quote((string) $paymentId).')'), 'error' => mb_substr($error, 0, 300), 'updated_at' => now()]);
    }

    /** Whether a payment for this order is being confirmed (authorised, or the result is not known yet). */
    public static function paymentInProgress(object $order): bool
    {
        return DB::table('payments')->where('order_id', $order->id)->whereIn('status', ['authorized', 'ambiguous'])->exists();
    }

    /** @param string $reason customer | expired (time slot released automatically) | staff | gateway | wallet_short */
    public function cancel(object $order, string $reason = 'customer'): void
    {
        $n = DB::table('orders')->where('id', $order->id)->where('status', 'pending_payment')->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 12), 'updated_at' => now()]);
        if ($n && (int) $order->wallet_applied_minor > 0 && $this->ledger->hasTransaction('wallet-hold:'.$order->ref)) {
            // The reserved wallet money goes back to the customer.
            $this->ledger->post('wallet_release', 'wallet-release:'.$order->ref, [[$this->ledger->hold($order->user_id), 'debit', (int) $order->wallet_applied_minor],
                [$this->ledger->wallet($order->user_id), 'credit', (int) $order->wallet_applied_minor]], 'Released from order '.$order->ref, 'order', $order->id);
        }
        if ($n && $order->kind === 'product') {
            app(Store::class)->release($order->id);
        }
        if ($n && $order->kind === 'service') {
            app(Slots::class)->onOrderCancelled($order);
        }
    }
}
