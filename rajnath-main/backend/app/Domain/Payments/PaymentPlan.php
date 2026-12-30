<?php

namespace App\Domain\Payments;

use App\Domain\Booking\Slots;
use App\Models\Offering;
use App\Models\OfferingVariant;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

/**
 * How much of a service is paid at booking.
 *
 *  - Live consultations booked on the calendar (Acharya Ji or a team astrologer), and any service the
 *    owner lists as "full payment", are paid 100 % before anything is scheduled.
 *  - Every other service is booked with a small advance (5 % by default). The rest (the balance)
 *    is paid when the work is done: for reports, the customer sees a preview and pays the balance
 *    to download the complete PDF.
 *
 * Products (gems) and wallet top-ups are always paid in full. Settings: Admin › Payments setup.
 */
class PaymentPlan
{
    public const DEFAULT_PERCENT = 5;

    public const DEFAULT_FULL_UPFRONT = 'consultation-with-acharya-ji';

    public function __construct(private SettingsRepository $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('payments.advance_enabled', (bool) config('services.payments.advance_default', true));
    }

    public function percent(): int
    {
        return max(1, min(100, (int) $this->settings->get('payments.advance_percent', self::DEFAULT_PERCENT)));
    }

    /** @return list<string> offering slugs always paid 100 % upfront */
    public function fullUpfrontSlugs(): array
    {
        $raw = (string) $this->settings->get('payments.full_upfront_slugs', self::DEFAULT_FULL_UPFRONT);

        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []))));
    }

    /**
     * The plan for one service order: ['type' => 'full'] or ['type' => 'advance', 'percent' => 5].
     */
    public function forOffering(Offering|string $offering, ?OfferingVariant $variant = null): array
    {
        $slug = is_string($offering) ? $offering : $offering->slug;
        if (! $this->enabled() || $this->percent() >= 100 || in_array($slug, $this->fullUpfrontSlugs(), true)) {
            return ['type' => 'full'];
        }
        // Live consultations (a calendar time with Acharya Ji or a team astrologer) are always paid in full:
        // the work is the call itself, so there is nothing to hold back until a balance is paid.
        if ($variant ? Slots::bookable($variant) : (! is_string($offering) && $offering->relationLoaded('variants') && $offering->variants->where('active', true)->isNotEmpty()
            && $offering->variants->where('active', true)->every(fn ($v) => Slots::bookable($v)))) {
            return ['type' => 'full'];
        }

        return ['type' => 'advance', 'percent' => $this->percent()];
    }

    /** Advance amount (paise) of a full price: at least ₹1, never more than the price. */
    public static function advanceOf(int $fullMinor, int $percent): int
    {
        return min($fullMinor, max(100, (int) round($fullMinor * $percent / 100)));
    }

    /** Balance still to pay on a paid service order (0 when fully paid or not an advance order). */
    public static function balanceDue(object $order): int
    {
        if (! in_array($order->status ?? '', ['paid', 'partially_refunded'], true)) {
            return 0;
        }

        return max(0, (int) ($order->balance_due_minor ?? 0));
    }

    /** The pending balance order of an advance order, if the customer already started paying it. */
    public static function pendingBalanceOrder(object $parent): ?object
    {
        return DB::table('orders')->where('parent_order_id', $parent->id)->where('status', 'pending_payment')->orderByDesc('id')->first();
    }

    /** Whether the complete deliverable of this order may be downloaded (nothing left to pay). */
    public static function unlocked(?object $order): bool
    {
        if ($order === null) {
            return true;
        }
        // A refunded or cancelled order unlocks nothing (balanceDue() is 0 for those, which is only for display).
        if (in_array($order->status ?? '', ['refunded', 'cancelled', 'failed', 'pending_payment'], true)) {
            return false;
        }

        return self::balanceDue($order) === 0;
    }

    /** Whether the deliverable row (report_jobs / palm_readings) of an order may be fully shown and downloaded. */
    public static function deliverableUnlocked(object $row): bool
    {
        return self::unlocked(isset($row->order_id) ? DB::table('orders')->find($row->order_id) : null);
    }

    /**
     * Preview of an approved report while a balance is due: the first section is cut to a short
     * excerpt and the rest is withheld (never sent to the browser or app).
     *
     * @param  array<string, string>  $sections
     * @return array<string, string>
     */
    public static function previewSections(array $sections, int $chars = 420): array
    {
        $out = [];
        $first = true;
        foreach ($sections as $k => $text) {
            if ($first && trim((string) $text) !== '') {
                $t = trim((string) $text);
                $out[$k] = mb_strlen($t) > $chars ? rtrim(mb_substr($t, 0, $chars)).'…' : $t;
                $first = false;
            } else {
                $out[$k] = '';
            }
        }

        return $out;
    }

    /** Short customer-facing description, e.g. "5% advance paid · ₹4,750 due after the work". */
    public static function describe(object $order): ?string
    {
        $snap = json_decode($order->snapshot ?? '{}', true) ?: [];
        $plan = $snap['payment_plan'] ?? null;
        if (! $plan || ($plan['type'] ?? '') === 'full') {
            return null;
        }
        if ($plan['type'] === 'balance') {
            return 'Balance payment';
        }
        $due = self::balanceDue($order);

        return $plan['percent'].'% advance'.($due > 0 ? ' · ₹'.number_format($due / 100, 2).' balance due after the work' : ' · fully paid');
    }
}
