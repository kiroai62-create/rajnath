<?php

namespace App\Domain\WhatsApp;

use App\Domain\Assistant\AiProviders;
use App\Models\Enquiry;
use App\Models\User;
use App\Support\Business;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WhatsApp follow-ups started by us: right after an enquiry the bot asks for the details the
 * team still needs; after a booking it reminds the customer of the missing step (birth details,
 * an unpaid booking). Sent only to customers who agreed to WhatsApp updates.
 */
class FollowUps
{
    public function __construct(private WhatsAppConfig $cfg, private WhatsAppGateway $gateway, private WhatsAppInbox $inbox) {}

    private function on(): bool
    {
        return $this->cfg->mode() !== 'off' && $this->cfg->followUpsEnabled() && $this->gateway->available();
    }

    /**
     * After a new enquiry from the website or app: thank the customer and ask for missing details.
     * Sent only to the enquiring customer's own verified mobile number (the phone field of the form is free
     * text, so a typed number never receives a message). A chat our team paused stays paused.
     */
    public function enquiry(Enquiry $e): void
    {
        try {
            if (! $this->on() || ! $e->user_id || ! WhatsAppGateway::consented((int) $e->user_id)) {
                return;
            }
            $user = User::find($e->user_id);
            if (! $user || ! $user->phone_verified_at || ! $user->phone_e164 || $user->phone_e164 !== $e->phone_e164) {
                return;
            }
            $fields = [];
            foreach (['birth_date', 'birth_time', 'birth_place', 'preferred_date'] as $f) {
                if (empty($e->{$f})) {
                    $fields[] = $f;
                }
            }
            if (! $e->message) {
                $fields[] = 'question';
            }
            $service = $e->offering?->t('en')?->title ?? 'your enquiry';
            $name = self::safeName((string) $e->name);
            $contact = $this->inbox->contact($user->phone_e164, $name);
            if ($fields) {
                DB::table('whatsapp_contacts')->where('id', $contact->id)->update([
                    'pending' => json_encode(['type' => 'enquiry', 'ref' => $e->ref, 'label' => 'the enquiry about '.$service, 'fields' => $fields]),
                    'collected' => null, 'updated_at' => now(),
                ]);
            }
            $ask = $fields ? "\n\nTo help Acharya Ji's team prepare, please reply here with your ".implode(', ', array_map(fn ($f) => WhatsAppBot::FIELD_LABELS[$f], $fields)).'.' : '';
            $this->gateway->send($user->phone_e164, 'Namaste'.($name !== '' ? ' '.$name : '')." 🙏\nWe received your enquiry about *{$service}* (ref ".substr($e->ref, -8).'). Our team will contact you within one working day.'.$ask, 'system', true, 'followup_enquiry');
        } catch (Throwable $ex) {
            report($ex);
        }
    }

    /** A name typed by the customer, safe to put in a message from our number: no links, no markup, 40 characters. */
    public static function safeName(string $name): string
    {
        $name = preg_replace('~(https?://|www\.)\S*|\S+\.[a-z]{2,}\S*~iu', '', strip_tags($name));
        $name = preg_replace('/[^\pL\pM\s.\'-]/u', '', (string) $name);

        return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $name)), 0, 40);
    }

    /**
     * A lead from Justdial, a phone call or a walk-in: greet them on WhatsApp and offer help and booking there.
     * They gave their number to us for this enquiry, so one message is sent even without an account (never after
     * they sent STOP). Returns whether the greeting was sent.
     */
    public function lead(Enquiry $e, string $sourceLabel): bool
    {
        if (! $this->on() || DB::table('whatsapp_contacts')->where('phone_e164', $e->phone_e164)->whereNotNull('opted_out_at')->exists()) {
            return false;
        }
        $service = $e->offering?->t('en')?->title;
        $contact = $this->inbox->contact($e->phone_e164, $e->name);
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update([
            'pending' => json_encode(['type' => 'enquiry', 'ref' => $e->ref, 'label' => 'the '.$sourceLabel.' enquiry'.($service ? ' about '.$service : ''), 'fields' => ['question', 'preferred_date']]),
            'collected' => json_encode(['name' => $e->name], JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
        ]);
        $brand = config('brand')['brand.name'];
        $name = FollowUps::safeName((string) $e->name) ?: 'ji';
        $fixed = "Namaste {$name} 🙏\nThank you for your enquiry".($sourceLabel === 'Justdial' ? ' on Justdial' : '').($service ? " about *{$service}*" : '').". This is {$brand}'s assistant."
            ."\nTell me what you need help with — I can explain our services and prices and book a consultation or report for you right here on WhatsApp.";
        $text = $this->aiGreeting($e, $name, $sourceLabel, $service) ?? $fixed;

        return $this->gateway->send($e->phone_e164, $text."\nAll services: ".route('services.index'), 'system', true, 'lead_'.mb_substr(strtolower($sourceLabel), 0, 10));
    }

    /**
     * First message to a new lead written by the AI for what they asked (category, city, note), in the language
     * their note is in. Null when AI is off, slow or answers badly; the fixed greeting is sent then. The AI gets only
     * the lead's own request (no other customer data) and may not invent prices or add links.
     */
    private function aiGreeting(Enquiry $e, string $name, string $sourceLabel, ?string $service): ?string
    {
        $ai = app(AiProviders::class)->withPurpose('whatsapp');
        if (! (bool) app(SettingsRepository::class)->get('leads.ai_greeting', true) || ! $ai->available()) {
            return null;
        }
        $b = app(Business::class);
        $request = mb_substr(preg_replace('/^\[[^\]]+\]\s*/', '', (string) $e->message), 0, 400);

        try {
            [, , $text] = $ai->withDeadline(microtime(true) + 20)->complete([
                ['role' => 'system', 'content' => 'You write the FIRST WhatsApp message from '.$b->name().' ('.$b->practitioner().', Vedic astrologer in Patna) to a person who just enquired on '.$sourceLabel.'. '
                    .'Warm, respectful, 2 to 4 short lines, at most 450 characters, start with "Namaste '.$name.' 🙏". Thank them for the enquiry, show you understood what they are looking for, '
                    .'and ask ONE simple question to move forward (for a kundli/consultation: date, time and place of birth and their main question). Say you can book it right here on WhatsApp. '
                    .'Write in Hinglish (Roman Hindi with simple English) unless their request is in English only or in Devanagari (then use that). '
                    .'Never mention prices, discounts, guarantees or predictions. No links, no markdown except *bold*. Reply with the message text only.'],
                ['role' => 'user', 'content' => 'Lead: name '.$name.'; looking for: '.($service ?? 'not stated').'; their request: '.($request !== '' ? $request : 'none')],
            ], 300, fn (string $t) => mb_strlen(trim($t)) >= 30 && mb_strlen(trim($t)) <= 700);
        } catch (Throwable $ex) {
            report($ex);

            return null;
        }
        $text = trim(preg_replace('~(https?://|www\.)\S+~i', '', strip_tags((string) $text)));

        return $text !== '' && preg_match('/^\s*["\']?namaste/iu', $text) ? trim($text, "\"' \n") : null;
    }

    /** Reminds customers whose booking is still unpaid 30–90 minutes after they started it (once per order). */
    public function unpaidBookings(): int
    {
        if (! $this->on()) {
            return 0;
        }
        $n = 0;
        $rows = DB::table('orders')->where('status', 'pending_payment')->where('kind', 'service')->whereNull('parent_order_id')
            ->whereBetween('created_at', [now()->subMinutes(90), now()->subMinutes(30)])->limit(50)->get();
        foreach ($rows as $o) {
            if (! Cache::add('wa.unpaid.'.$o->id, 1, now()->addDays(3))) {
                continue;
            }
            $snap = json_decode($o->snapshot, true) ?: [];
            $title = $snap['offering']['title'] ?? 'your booking';
            $plan = $snap['payment_plan'] ?? [];
            $amount = '₹'.number_format($o->payable_minor / 100, 2);
            $text = "Namaste 🙏 Your booking for *{$title}* is waiting for payment ($amount"
                .(($plan['type'] ?? '') === 'advance' ? ", just the {$plan['percent']}% advance" : '').').'
                ."\nComplete it here: ".route('checkout.show', $o->ref)."\nReply here if you have any question.";
            if ($this->gateway->sendToUser((int) $o->user_id, $text, 'followup_unpaid')) {
                $n++;
            }
        }

        return $n;
    }

    /** Reminds customers who paid for a report but have not chosen the birth details yet (after 2 hours, once). */
    public function reportDetailsMissing(): int
    {
        if (! $this->on()) {
            return 0;
        }
        $n = 0;
        $rows = DB::table('report_jobs')->where('status', 'awaiting_details')->whereBetween('created_at', [now()->subDays(3), now()->subHours(2)])->limit(50)->get();
        foreach ($rows as $j) {
            if (! Cache::add('wa.report_details.'.$j->id, 1, now()->addDays(4))) {
                continue;
            }
            $text = 'Namaste 🙏 To start your report, please choose the birth details (date, time and place of birth): '.route('account.reports.show', $j->ref)
                ."\nOr simply reply here with them and our team will add them for you.";
            if ($this->gateway->sendToUser((int) $j->user_id, $text, 'followup_report')) {
                $contact = $this->inbox->contact((string) DB::table('users')->where('id', $j->user_id)->value('phone_e164'));
                DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['pending' => json_encode(['type' => 'report', 'ref' => $j->ref, 'label' => 'report '.substr($j->ref, -8).' ('.$j->offering_slug.')',
                    'fields' => ['name', 'birth_date', 'birth_time', 'birth_place']]), 'collected' => null, 'updated_at' => now()]);
                $n++;
            }
        }

        return $n;
    }
}
