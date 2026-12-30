<?php

namespace App\Domain\Payments;

use App\Domain\Ledger\Ledger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Scheduled every 10 minutes (routes/console.php):
 *  1. Payments not yet captured and older than 5 minutes are checked with Razorpay; captures are applied
 *     (covers missed webhooks / closed browsers). That includes payments marked failed while their order is
 *     still unpaid, because the customer may retry on the same Razorpay order. Older than 24 h with nothing
 *     captured → cancelled. One payment that cannot be processed is reported and skipped; the run goes on.
 *  2. Unpaid orders older than 24 h that never got a Razorpay order are cancelled (slot, stock, coupon and
 *     wallet hold released).
 *  3. Ledger invariants are verified; any problem becomes a critical finding (raised once while unresolved).
 */
class Reconciler
{
    public function __construct(private Checkout $checkout, private Razorpay $rzp, private Ledger $ledger) {}

    /**
     * Records a finding for finance, once: a repeat of an unresolved finding (same check, subject and detail)
     * only touches its updated_at.
     */
    public static function finding(string $check, string $severity, ?string $subject, string $detail): void
    {
        $detail = mb_substr($detail, 0, 2000);
        $open = DB::table('reconciliation_findings')->where('check', $check)->where('subject', $subject)->where('detail', $detail)->whereNull('resolved_at')->value('id');
        if ($open) {
            DB::table('reconciliation_findings')->where('id', $open)->update(['updated_at' => now()]);

            return;
        }
        DB::table('reconciliation_findings')->insert(['check' => $check, 'severity' => $severity, 'subject' => $subject, 'detail' => $detail, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function run(): array
    {
        $summary = ['checked' => 0, 'applied' => 0, 'cancelled' => 0, 'errors' => 0, 'ledger_problems' => 0];
        if ($this->rzp->configured()) {
            $pending = DB::table('payments')
                ->where(fn ($q) => $q->whereIn('status', ['created', 'authorized', 'ambiguous'])
                    ->orWhere(fn ($f) => $f->where('status', 'failed')->whereIn('order_id', DB::table('orders')->where('status', 'pending_payment')->select('id'))))
                ->where('created_at', '<', now()->subMinutes(5))->orderBy('last_checked_at')->orderBy('id')->limit(200)->get();
            foreach ($pending as $p) {
                $summary['checked']++;
                try {
                    $this->reconcile($p, $summary);
                } catch (Throwable $e) {
                    // Never stop the batch (or the ledger check) because of one payment.
                    report($e);
                    $summary['errors']++;
                    rescue(fn () => self::finding('reconcile_error', 'critical', 'payment:'.$p->ref, 'Could not reconcile Razorpay order '.$p->provider_order_id.': '.mb_substr($e->getMessage(), 0, 300)), null, true);
                }
                rescue(fn () => DB::table('payments')->where('id', $p->id)->update(['last_checked_at' => now()]), null, true);
            }
        }
        $this->expireOrdersWithoutPayment($summary);
        try {
            foreach ($this->ledger->verify() as $problem) {
                $summary['ledger_problems']++;
                self::finding('ledger_invariant', 'critical', null, $problem);
            }
        } catch (Throwable $e) {
            report($e);
            $summary['errors']++;
        }

        return $summary;
    }

    private function reconcile(object $p, array &$summary): void
    {
        try {
            $items = $this->rzp->orderPayments($p->provider_order_id);
        } catch (Throwable $e) {
            report($e);

            return;
        }
        $captured = collect($items)->firstWhere('status', 'captured');
        if ($captured) {
            if ($this->checkout->applyCapture($p->provider_order_id, $captured['id'], (int) $captured['amount'], $captured['method'] ?? null) === 'applied') {
                $summary['applied']++;
            }
        } elseif ($p->created_at < now()->subDay()) {
            DB::table('payments')->where('id', $p->id)->where('status', '!=', 'captured')->update(['status' => 'failed', 'error' => 'Expired without capture', 'updated_at' => now()]);
            if ($order = DB::table('orders')->find($p->order_id)) {
                $this->checkout->cancel($order, 'expired');
            }
            $summary['cancelled']++;
        }
    }

    /** Unpaid orders whose Razorpay order was never created (the gateway was down) do not hang on for ever. */
    private function expireOrdersWithoutPayment(array &$summary): void
    {
        $orders = DB::table('orders')->where('status', 'pending_payment')->where('created_at', '<', now()->subDay())
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payments')->whereColumn('payments.order_id', 'orders.id'))
            ->orderBy('id')->limit(200)->get();
        foreach ($orders as $o) {
            try {
                $this->checkout->cancel($o, 'expired');
                $summary['cancelled']++;
            } catch (Throwable $e) {
                report($e);
                $summary['errors']++;
            }
        }
    }
}
