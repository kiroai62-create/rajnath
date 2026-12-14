<?php

namespace App\Domain\Payments;

use App\Domain\Notify\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * Bookings started but not paid get a reminder after 2 hours and again after 5 hours (app, email and WhatsApp),
 * never more and never after a day. Nothing is sent when the customer cancelled the order themselves or paid
 * for the same service since. A time slot that was released while waiting gets a "book again" link.
 */
class PaymentReminders
{
    /** Hours after the booking was started => reminder number. */
    public const STAGES = [1 => 2, 2 => 5];

    public function run(): int
    {
        $sent = 0;
        foreach (self::STAGES as $stage => $hours) {
            $rows = DB::table('orders')->where('kind', 'service')->whereNull('parent_order_id')->where('payment_reminders', '<', $stage)
                ->where(fn ($w) => $w->where('status', 'pending_payment')->orWhere(fn ($c) => $c->where('status', 'cancelled')->where('cancel_reason', 'expired')))
                ->where('created_at', '<=', now()->subHours($hours))->where('created_at', '>=', now()->subDay())
                ->orderBy('id')->limit(200)->get();
            foreach ($rows as $o) {
                if (! DB::table('orders')->where('id', $o->id)->where('payment_reminders', '<', $stage)->update(['payment_reminders' => $stage])) {
                    continue;   // another worker took it
                }
                $snap = json_decode($o->snapshot, true) ?: [];
                $slug = $snap['offering']['slug'] ?? null;
                $paidSince = DB::table('orders')->where('user_id', $o->user_id)->where('kind', 'service')->whereIn('status', ['paid', 'partially_refunded'])
                    ->where('created_at', '>', $o->created_at)->where('snapshot', 'like', '%"slug":"'.addcslashes((string) $slug, '%_\\"').'"%')->exists();
                if ($paidSince) {
                    continue;
                }
                $this->remind($o, $snap, $stage);
                $sent++;
            }
        }

        return $sent;
    }

    private function remind(object $o, array $snap, int $stage): void
    {
        $title = $snap['offering']['title'] ?? 'your booking';
        $plan = $snap['payment_plan'] ?? [];
        $amount = '₹'.number_format($o->payable_minor / 100, 2).(($plan['type'] ?? '') === 'advance' ? ' (just the '.$plan['percent'].'% advance)' : '');
        $pending = $o->status === 'pending_payment';
        $link = $pending ? route('checkout.show', $o->ref) : (isset($snap['offering']['slug']) ? route('services.show', $snap['offering']['slug']) : route('services.index'));
        $body = ($stage === 1 ? 'You started booking ' : 'A gentle reminder: your booking for ').$title.($stage === 1 ? ' but did not finish the payment.' : ' is still not complete.')
            .($pending ? ' Complete it by paying '.$amount.'.' : ' The time you chose was released; please choose a time again — it takes a minute.')
            .' If you need help, just reply on WhatsApp or call us.';
        app(Notifier::class)->send((int) $o->user_id, 'order', $stage === 1 ? 'Complete your booking' : 'Your booking is waiting', $body, $o->ref, $link);
    }
}
