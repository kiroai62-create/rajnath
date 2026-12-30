<?php

namespace App\Domain\WhatsApp;

use App\Domain\Notify\StaffAlerts;
use App\Models\Enquiry;
use App\Support\Audit\AuditLogger;
use App\Support\Business;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Automatic WhatsApp follow-ups for leads (Justdial, phone calls, walk-ins, imports): after the greeting, up to three
 * reminders are sent at the times set in Admin › Enquiries & leads › Lead automation, only between the allowed hours
 * (India time). They stop as soon as the person replies (the WhatsApp assistant then talks to them), sends STOP, books,
 * or the team moves the lead to Booked, Lost, Closed or Spam. After the last reminder without a reply the lead is put
 * on the "Call these leads" list and the team is alerted.
 */
class LeadFollowUps
{
    /** Sources whose leads get the automatic follow-ups (website and app enquiries have their own flow). */
    public const SOURCES = ['justdial', 'phone', 'walk_in', 'other'];

    public const DEFAULT_STEPS = [
        ['hours' => 3, 'text' => 'Namaste {name} 🙏 Did you get the information you needed about {service}? Just reply here with your question, or tell us a convenient day and time and we will book your consultation with {practitioner}.'],
        ['hours' => 24, 'text' => 'Namaste {name}, consultation slots with {practitioner} fill up quickly. Reply with your date, time and place of birth and your question, and we will prepare everything for you. You can also see all services and book here: {link}'],
        ['hours' => 72, 'text' => 'Namaste {name} 🙏 This is our last reminder about your enquiry. Whenever you are ready, simply reply here or call us on {phone}. {link}'],
    ];

    public function __construct(private SettingsRepository $settings, private WhatsAppConfig $cfg, private WhatsAppGateway $gateway, private WhatsAppInbox $inbox, private AuditLogger $audit) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('leads.follow_up.enabled', true);
    }

    /** @return list<array{hours: int, text: string}> the owner's reminders (empty text = that step is skipped) */
    public function steps(): array
    {
        $saved = $this->settings->get('leads.follow_up.steps');
        $steps = is_array($saved) && $saved !== [] ? $saved : self::DEFAULT_STEPS;

        return array_values(array_filter(array_map(fn ($s) => ['hours' => max(1, min(720, (int) ($s['hours'] ?? 24))), 'text' => trim((string) ($s['text'] ?? ''))], $steps), fn ($s) => $s['text'] !== ''));
    }

    /** @return array{0: int, 1: int} first and last hour (India time) in which messages may be sent */
    public function hours(): array
    {
        $from = max(0, min(23, (int) $this->settings->get('leads.follow_up.from_hour', 9)));
        $to = max($from + 1, min(24, (int) $this->settings->get('leads.follow_up.to_hour', 21)));

        return [$from, $to];
    }

    /** The next moment at or after $at inside the allowed hours. */
    public function allowedTime(CarbonImmutable $at): CarbonImmutable
    {
        [$from, $to] = $this->hours();
        $ist = $at->setTimezone('Asia/Kolkata');
        if ($ist->hour < $from) {
            $ist = $ist->setTime($from, 0);
        } elseif ($ist->hour >= $to) {
            $ist = $ist->addDay()->setTime($from, 0);
        }

        return $ist->utc();
    }

    public function appliesTo(Enquiry $e): bool
    {
        return in_array($e->source, self::SOURCES, true);
    }

    /** Called after a new lead was saved and greeted: plans the first reminder. */
    public function start(Enquiry $e, bool $greeted): void
    {
        $steps = $this->steps();
        $e->forceFill([
            'follow_up_step' => 0,
            'last_contacted_at' => $greeted ? now() : $e->last_contacted_at,
            'status' => $greeted && $e->status === 'new' ? 'contacted' : $e->status,
            'next_follow_up_at' => $this->enabled() && $this->appliesTo($e) && $steps !== [] ? $this->allowedTime(CarbonImmutable::now()->addHours($steps[0]['hours'])) : null,
        ])->save();
    }

    /** Text of one reminder for this lead, with {name}, {service}, {practitioner}, {brand}, {phone} and {link} filled in. */
    public function render(string $text, Enquiry $e): string
    {
        $b = app(Business::class);
        $name = FollowUps::safeName((string) $e->name);

        return strtr($text, [
            '{name}' => $name !== '' && $name !== 'Customer' ? $name : 'ji',
            '{service}' => $e->offering?->t('en')?->title ?? 'your enquiry',
            '{practitioner}' => $b->practitioner(), '{brand}' => $b->name(),
            '{phone}' => (string) $b->phone(),
            '{link}' => route('services.index', ['utm_source' => 'whatsapp', 'utm_medium' => 'lead', 'utm_campaign' => 'follow-up']),
        ]);
    }

    /**
     * Sends the reminders that are due (scheduler, every 10 minutes). Each lead is claimed with a conditional update,
     * so two runs never send the same reminder twice.
     *
     * @return array{sent: int, stopped: int, to_call: int}
     */
    public function run(int $limit = 50): array
    {
        $out = ['sent' => 0, 'stopped' => 0, 'to_call' => 0];
        if (! $this->enabled()) {
            return $out;
        }
        $due = Enquiry::with('offering.translations')->whereNotNull('next_follow_up_at')->where('next_follow_up_at', '<=', now())
            ->whereIn('status', Enquiry::OPEN)->where('automation_paused', false)->orderBy('next_follow_up_at')->limit($limit)->get();
        foreach ($due as $e) {
            try {
                $this->one($e, $out);
            } catch (Throwable $ex) {
                report($ex);
            }
        }

        return $out;
    }

    /** @param  array{sent: int, stopped: int, to_call: int}  $out */
    private function one(Enquiry $e, array &$out): void
    {
        $contact = DB::table('whatsapp_contacts')->where('phone_e164', $e->phone_e164)->first();
        $inbound = $contact?->last_inbound_at ? CarbonImmutable::parse($contact->last_inbound_at) : null;
        $wroteBack = $inbound && $inbound->greaterThan($e->created_at);
        if ($e->replied_at || $wroteBack || ($contact && ($contact->opted_out_at || $contact->bot_paused))) {
            // Replied, said STOP, or the team took the chat over: no more automatic reminders.
            $e->forceFill(['next_follow_up_at' => null] + ($wroteBack && ! $e->replied_at ? ['replied_at' => $inbound, 'status' => 'interested'] : []))->save();
            $out['stopped']++;

            return;
        }
        $at = $this->allowedTime(CarbonImmutable::now());
        if ($at->isFuture()) {
            $e->forceFill(['next_follow_up_at' => $at])->save();

            return;
        }
        $steps = $this->steps();
        $step = (int) $e->follow_up_step;
        if (! isset($steps[$step])) {
            $this->toCall($e, 'All reminders were sent without a reply.');
            $out['to_call']++;

            return;
        }
        if (! $this->gateway->available()) {
            $e->forceFill(['next_follow_up_at' => now()->addHour()])->save();   // WhatsApp is down: try again later

            return;
        }
        // Claim this step: another run that loaded the same row updates nothing and sends nothing.
        $claimed = Enquiry::whereKey($e->id)->where('follow_up_step', $step)->whereNotNull('next_follow_up_at')
            ->update(['follow_up_step' => $step + 1, 'next_follow_up_at' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }
        $sent = $this->gateway->send($e->phone_e164, $this->render($steps[$step]['text'], $e), 'system', true, 'lead_follow_up');
        $next = $steps[$step + 1] ?? null;
        $e->refresh();
        $e->forceFill([
            'last_contacted_at' => $sent ? now() : $e->last_contacted_at,
            'status' => $sent && $e->status === 'new' ? 'contacted' : $e->status,
            'next_follow_up_at' => $next ? $this->allowedTime(CarbonImmutable::now()->addHours($next['hours'])) : null,
        ])->save();
        $this->audit->record('lead.follow_up_sent', $e, ['step' => $step + 1, 'sent' => $sent], null, 'system');
        if ($sent) {
            $out['sent']++;
        }
        if (! $next) {
            $this->toCall($e, $sent ? 'The last WhatsApp reminder was sent; no reply yet.' : 'The WhatsApp reminder could not be sent.');
            $out['to_call']++;
        }
    }

    /** Puts the lead on the "Call these leads" list and tells the team once. */
    public function toCall(Enquiry $e, string $why): void
    {
        $first = ! $e->needs_call;
        $e->forceFill(['needs_call' => true, 'next_follow_up_at' => null])->save();
        if ($first) {
            app(StaffAlerts::class)->send('bookings.view', 'Please call this lead', $e->name.' ('.$e->phone_e164.', '.$e->sourceLabel().'): '.$why, route('admin.enquiries.show', $e));
        }
    }

    /**
     * The person wrote to us on WhatsApp: the reminders stop and the assistant takes over. Their open leads move to
     * "Interested". Called with a number WhatsApp itself reported (never a typed one).
     */
    public function onInbound(string $e164, ?object $contact = null): void
    {
        $open = Enquiry::where('phone_e164', $e164)->whereIn('status', Enquiry::OPEN)->where('created_at', '>=', now()->subDays(60))->get();
        foreach ($open as $e) {
            $e->forceFill(['replied_at' => $e->replied_at ?? now(), 'next_follow_up_at' => null, 'status' => 'interested', 'needs_call' => false])->save();
        }
    }

    /** The person paid for a booking: their open leads become "Booked" and point at the order. */
    public function onOrderPaid(object $order): void
    {
        $phone = DB::table('users')->where('id', $order->user_id)->whereNotNull('phone_verified_at')->value('phone_e164');
        Enquiry::whereIn('status', Enquiry::OPEN)->where('created_at', '>=', now()->subDays(90))
            ->where(fn ($q) => $q->where('user_id', $order->user_id)->when($phone, fn ($q) => $q->orWhere('phone_e164', $phone)))
            ->update(['status' => 'booked', 'order_id' => $order->id, 'next_follow_up_at' => null, 'needs_call' => false, 'updated_at' => now()]);
    }

    /**
     * Figures for the leads page (last $days days, by source when given).
     *
     * @return array{leads: int, replied: int, booked: int, to_call: int, due: int}
     */
    public static function stats(int $days = 30, ?string $source = null): array
    {
        $q = fn () => Enquiry::where('created_at', '>=', now()->subDays($days))->when($source, fn ($q) => $q->where('source', $source));

        return ['leads' => $q()->count(), 'replied' => $q()->whereNotNull('replied_at')->count(), 'booked' => $q()->where('status', 'booked')->count(),
            'to_call' => Enquiry::where('needs_call', true)->whereIn('status', Enquiry::OPEN)->when($source, fn ($q) => $q->where('source', $source))->count(),
            'due' => Enquiry::whereNotNull('next_follow_up_at')->whereIn('status', Enquiry::OPEN)->where('automation_paused', false)->when($source, fn ($q) => $q->where('source', $source))->count()];
    }
}
