<?php

namespace App\Domain\Payments;

use App\Domain\Ledger\InsufficientFunds;
use App\Domain\Ledger\Ledger;
use App\Domain\Notify\Notifier;
use App\Domain\Palmistry\PalmReadings;
use App\Domain\Practitioners\Payouts;
use App\Domain\Puja\PujaBookings;
use App\Domain\Reports\ReportJobs;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Maker/checker refunds: a staff member with refunds.request creates the request; a different
 * person with refunds.approve approves it. Approved refunds go back to the original payment
 * (Razorpay) or to the customer's wallet. Total refunded can never exceed what was paid.
 */
class Refunds
{
    public function __construct(private Ledger $ledger, private Razorpay $rzp, private AuditLogger $audit) {}

    /**
     * The cap check and the insert run under a lock on the order row, so two requests made at the
     * same moment cannot together exceed what was paid.
     */
    public function request(object $order, int $amount, string $destination, string $reason, User $by): object
    {
        $r = DB::transaction(function () use ($order, $amount, $destination, $reason, $by) {
            $order = DB::table('orders')->where('id', $order->id)->lockForUpdate()->first();
            if (! in_array($order->status, ['paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessages(['amount' => 'Only paid orders can be refunded.']);
            }
            if ($order->kind === 'recharge' && $destination === 'wallet') {
                throw ValidationException::withMessages(['destination' => 'Recharges can only be refunded to the original payment method.']);
            }
            $max = (int) $order->subtotal_minor - $this->committed($order->id);
            if ($amount <= 0 || $amount > $max) {
                throw ValidationException::withMessages(['amount' => 'Amount must be between ₹0.01 and the refundable balance ('.Money::format(max(0, $max)).').']);
            }
            if ($destination === 'source' && $amount > (int) $order->payable_minor - $this->sourceRefunded($order)) {
                throw ValidationException::withMessages(['destination' => 'Card/UPI refund cannot exceed the amount paid online; refund the rest to wallet.']);
            }
            $id = DB::table('refunds')->insertGetId([
                'ref' => (string) Str::ulid(), 'order_id' => $order->id,
                'payment_id' => DB::table('payments')->where('order_id', $order->id)->where('status', 'captured')->value('id'),
                'amount_minor' => $amount, 'destination' => $destination, 'reason' => $reason, 'status' => 'requested',
                'requested_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('refunds')->find($id);
        });
        $this->audit->record('refund.requested', null, ['refund' => $r->ref, 'order' => $order->ref, 'amount' => $amount, 'destination' => $destination], $by);

        return $r;
    }

    /** Sum of the refunds on an order that are not rejected or failed (with $requested false: only those already approved). */
    private function committed(int $orderId, bool $requested = true): int
    {
        return (int) DB::table('refunds')->where('order_id', $orderId)
            ->whereIn('status', $requested ? ['requested', 'approved', 'processing', 'processed'] : ['approved', 'processing', 'processed'])->sum('amount_minor');
    }

    private function sourceRefunded(object $order): int
    {
        return (int) DB::table('refunds')->where('order_id', $order->id)->where('destination', 'source')->whereIn('status', ['requested', 'approved', 'processing', 'processed'])->sum('amount_minor');
    }

    /**
     * Refund to wallet under a published policy (e.g. customer cancels ≥ 24 h before a booking).
     * No maker/checker because no staff discretion is involved; recorded and audited as 'system'.
     */
    public function policyRefundToWallet(object $order, int $amount, string $reason): ?object
    {
        if ($amount <= 0 || ! in_array($order->status, ['paid', 'partially_refunded'], true)) {
            return null;
        }
        $id = DB::table('refunds')->insertGetId([
            'ref' => (string) Str::ulid(), 'order_id' => $order->id, 'payment_id' => null, 'amount_minor' => $amount, 'destination' => 'wallet',
            'reason' => $reason, 'status' => 'approved', 'requested_by' => $order->user_id, 'decided_by' => null, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $r = DB::table('refunds')->find($id);
        $this->execute($r);
        $this->audit->record('refund.policy', null, ['refund' => $r->ref, 'order' => $order->ref, 'amount' => $amount], null, 'system');

        return DB::table('refunds')->find($id);
    }

    /**
     * Approves or rejects a requested refund. Under a lock on the order, an approval is refused if
     * it would take the approved refunds above what the customer paid.
     */
    public function decide(string $ref, bool $approve, User $by): object
    {
        $orderId = DB::table('refunds')->where('ref', $ref)->value('order_id');
        $r = DB::transaction(function () use ($ref, $approve, $by, $orderId) {
            $order = $orderId ? DB::table('orders')->where('id', $orderId)->lockForUpdate()->first() : null;
            $r = DB::table('refunds')->where('ref', $ref)->lockForUpdate()->first();
            if (! $r || ! $order || $r->status !== 'requested') {
                throw ValidationException::withMessages(['refund' => 'This refund is not awaiting a decision.']);
            }
            if ((int) $r->requested_by === $by->id) {
                throw ValidationException::withMessages(['refund' => 'A different person must approve a refund you requested.']);
            }
            if ($approve && $this->committed($order->id, false) + (int) $r->amount_minor > (int) $order->subtotal_minor) {
                throw ValidationException::withMessages(['refund' => 'Approving this would refund more than the customer paid. Reject it and request a smaller amount.']);
            }
            DB::table('refunds')->where('id', $r->id)->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'updated_at' => now()]);

            return DB::table('refunds')->find($r->id);
        });
        $this->audit->record($approve ? 'refund.approved' : 'refund.rejected', null, ['refund' => $r->ref], $by);
        if ($approve) {
            $this->execute($r);
        }

        return DB::table('refunds')->find($r->id);
    }

    /**
     * Ledger lines that take $amount back out of the sale: revenue, plus the GST share when the
     * order carried GST (reversed against the output tax liability; a credit note is issued).
     */
    private function saleLines(object $order, string $direction, int $amount): array
    {
        if ($order->kind === 'recharge') {
            return [[$this->ledger->account("customer_wallet:{$order->user_id}", 'liability', $order->user_id), $direction, $amount]];
        }
        $gst = Invoices::taxShare($order, $amount);
        $lines = [];
        if ($amount - $gst > 0) {
            $lines[] = [$this->ledger->account('revenue', 'revenue'), $direction, $amount - $gst];
        }
        if ($gst > 0) {
            $lines[] = [$this->ledger->account('gst_output', 'liability'), $direction, $gst];
        }

        return $lines;
    }

    public function execute(object $r): void
    {
        $order = DB::table('orders')->find($r->order_id);
        $amount = (int) $r->amount_minor;
        if ($r->destination === 'wallet') {
            $this->ledger->post('refund_to_wallet', 'refund:'.$r->ref, [...$this->saleLines($order, 'debit', $amount), [$this->ledger->wallet($order->user_id), 'credit', $amount]], 'Refund to wallet', 'refund', $r->id);
            $this->finish($r, $order, null);

            return;
        }
        $payment = DB::table('payments')->find($r->payment_id);
        $hold = $this->ledger->account('refunds_payable', 'liability');
        // 1) Hold: move the amount out of revenue (or the recharge wallet) before calling the gateway,
        //    so a wallet cannot be spent while its refund is in flight.
        try {
            $this->ledger->post('refund_hold', 'refund-hold:'.$r->ref, [...$this->saleLines($order, 'debit', $amount), [$hold, 'credit', $amount]], 'Refund hold', 'refund', $r->id);
        } catch (InsufficientFunds) {
            DB::table('refunds')->where('id', $r->id)->update(['status' => 'failed', 'error' => 'Wallet balance already spent; cannot refund this recharge to source.', 'updated_at' => now()]);

            return;
        }
        DB::table('refunds')->where('id', $r->id)->update(['status' => 'processing', 'updated_at' => now()]);
        try {
            $res = $this->rzp->refund($payment->provider_payment_id, (int) $r->amount_minor, $r->ref);
        } catch (Throwable $e) {
            // 2a) Gateway refused: release the hold back.
            $this->ledger->post('refund_release', 'refund-release:'.$r->ref, [[$hold, 'debit', $amount], ...$this->saleLines($order, 'credit', $amount)], 'Refund failed — hold released', 'refund', $r->id);
            DB::table('refunds')->where('id', $r->id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300), 'updated_at' => now()]);
            $this->audit->record('refund.failed', null, ['refund' => $r->ref]);

            return;
        }
        // 2b) Gateway accepted: money leaves gateway clearing.
        $this->ledger->post('refund_to_source', 'refund:'.$r->ref, [[$hold, 'debit', (int) $r->amount_minor], [$this->ledger->account('gateway_clearing', 'asset'), 'credit', (int) $r->amount_minor]], 'Refund to original payment', 'refund', $r->id);
        $this->finish($r, $order, $res['id']);
    }

    /** A fully refunded gem order that has not left yet is not shipped. */
    private function cancelUndispatched(object $order): bool
    {
        $s = DB::table('shipments')->where('order_id', $order->id)->where('status', 'awaiting_dispatch')->lockForUpdate()->first();
        if (! $s) {
            return false;
        }
        $events = json_decode($s->events ?? '[]', true);
        $events[] = ['status' => 'cancelled', 'at' => now()->toIso8601ZuluString(), 'by' => 'refund'];
        DB::table('shipments')->where('id', $s->id)->update(['status' => 'cancelled', 'events' => json_encode($events), 'updated_at' => now()]);

        return true;
    }

    /** Marks the refund processed and adds it to the order's refunded total, re-read under a row lock. */
    private function finish(object $r, object $order, ?string $providerId): void
    {
        $cancelled = false;
        $order = DB::transaction(function () use ($r, $order, $providerId, &$cancelled) {
            $order = DB::table('orders')->where('id', $order->id)->lockForUpdate()->first();
            DB::table('refunds')->where('id', $r->id)->update(['status' => 'processed', 'provider_refund_id' => $providerId, 'updated_at' => now()]);
            $total = (int) $order->refunded_minor + (int) $r->amount_minor;
            $status = $total >= (int) $order->subtotal_minor ? 'refunded' : 'partially_refunded';
            DB::table('orders')->where('id', $order->id)->update(['refunded_minor' => $total, 'status' => $status, 'updated_at' => now()]);
            $order = DB::table('orders')->find($order->id);
            app(Invoices::class)->issueCreditNote($order, DB::table('refunds')->find($r->id));
            $cancelled = $status === 'refunded' && $this->cancelUndispatched($order);

            return $order;
        });
        if ($cancelled) {
            $this->audit->record('store.shipment_updated', null, ['order_id' => $order->id, 'status' => 'cancelled', 'source' => 'refund'], null, 'system');
        }
        app(Payouts::class)->onRefund($order);
        if ($order->status === 'refunded') {
            // Fully refunded: the report, palm reading or puja behind it is no longer owed (completed work is kept).
            foreach ([ReportJobs::class, PalmReadings::class, PujaBookings::class] as $work) {
                rescue(fn () => app($work)->cancelForOrder((int) $order->id), null, true);
            }
        }
        app(Notifier::class)->send((int) $order->user_id, 'order', 'Refund processed',
            'A refund of ₹'.number_format($r->amount_minor / 100, 2).' was processed '.($r->destination === 'wallet' ? 'to your wallet.' : 'to your original payment method. Banks usually take 5–7 working days.'),
            $order->ref, route('account.receipt', $order->ref));
        $this->audit->record('refund.processed', null, ['refund' => $r->ref, 'provider_refund' => $providerId], null, 'system');
    }
}
