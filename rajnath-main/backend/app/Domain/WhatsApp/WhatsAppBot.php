<?php

namespace App\Domain\WhatsApp;

use App\Domain\Assistant\AiProviders;
use App\Domain\Assistant\Assistant;
use App\Domain\Assistant\AssistantTools;
use App\Domain\Assistant\SiteGuide;
use App\Domain\Notify\StaffAlerts;
use App\Models\Enquiry;
use App\Models\Offering;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Answers WhatsApp messages with AI: questions about services, prices, timings, Rashifal and
 * booking get a short reply with the right website links. When the team still needs details for
 * an enquiry or booking (birth date, time, place, preferred date…), the bot asks for them, saves
 * the answers and shows them to the team. A new request typed on WhatsApp becomes an enquiry in
 * Admin › Enquiries. Messages that need a person are flagged in the WhatsApp inbox.
 *
 * Customer text is untrusted: the bot has no tools, every value it extracts is validated, and it
 * never handles payments, OTPs or account changes.
 */
class WhatsAppBot
{
    /** Fields the bot may collect, with their validation pattern. */
    public const FIELDS = [
        'name' => '/^.{2,120}$/u', 'birth_date' => '/^\d{4}-\d{2}-\d{2}$/', 'birth_time' => '/^([01]\d|2[0-3]):[0-5]\d$/',
        'birth_place' => '/^.{2,160}$/u', 'preferred_date' => '/^\d{4}-\d{2}-\d{2}$/', 'mode' => '/^(video|audio|in_person|chat)$/',
        'question' => '/^.{3,1500}$/us', 'email' => '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', 'phone' => '/^\+?[0-9][0-9 \-]{7,16}$/',
    ];

    public const FIELD_LABELS = ['name' => 'full name', 'birth_date' => 'date of birth', 'birth_time' => 'time of birth', 'birth_place' => 'place of birth (city)',
        'preferred_date' => 'preferred date for the consultation', 'mode' => 'how to consult (video, audio, in person at Patna, or chat)', 'question' => 'main question or concern', 'email' => 'email address', 'phone' => 'mobile number'];

    private const DAILY_REPLIES = 60;

    public function __construct(private WhatsAppConfig $cfg, private WhatsAppGateway $gateway, private WhatsAppInbox $inbox, private AiProviders $ai, private AuditLogger $audit) {}

    /** Handles one stored incoming message: replies (unless the bot is off or paused for this chat). */
    /** Queue path (Cloud API): works out the reply and sends it. */
    public function handle(int $messageId): void
    {
        $reply = $this->respond($messageId);
        $msg = DB::table('whatsapp_messages')->find($messageId);
        if ($reply !== null && $msg) {
            $this->gateway->sendToContact(DB::table('whatsapp_contacts')->find($msg->contact_id), $reply, 'bot', false, 'bot_reply', $this->cfg->replyDelayMs());
        }
    }

    /**
     * The reply to one stored incoming message, or null when nothing should be sent (bot off or paused for this
     * chat, daily cap reached). Never empty: when no answer is found a polite holding reply is given.
     */
    public function respond(int $messageId): ?string
    {
        $msg = DB::table('whatsapp_messages')->find($messageId);
        $contact = $msg ? DB::table('whatsapp_contacts')->find($msg->contact_id) : null;
        if (! $msg || ! $contact || $msg->direction !== 'in') {
            return null;
        }
        if (! $this->cfg->botEnabled() || $contact->bot_paused) {
            return null;
        }
        if (($contact->status ?? 'open') === 'resolved') {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['status' => 'open']);   // a new message reopens the chat
        }
        $repliesToday = DB::table('whatsapp_messages')->where('contact_id', $contact->id)->where('direction', 'out')->where('author', 'bot')->where('created_at', '>=', now()->startOfDay())->count();
        if ($repliesToday >= self::DAILY_REPLIES) {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['needs_person' => true]);

            return null;
        }
        if (preg_match('/^\s*(stop|unsubscribe|band karo|बंद)\s*$/iu', $msg->body)) {
            return $this->optOut($contact);
        }
        $reply = $this->reply($contact, $msg);
        if (trim($reply) === '') {
            // Every message gets an answer, even when the AI and the website guide had nothing to say.
            $reply = 'Namaste 🙏 Thank you for your message. Our team will reply to you shortly. Meanwhile you can see all services and book here: '.route('services.index');
            $this->flag($contact, 'No automatic answer was found.');
        }

        return $reply;
    }

    /** "STOP": no more WhatsApp updates for the linked account. */
    private function optOut(object $contact): string
    {
        if ($contact->user_id && $contact->phone_verified) {
            DB::table('consents')->where('user_id', $contact->user_id)->where('type', 'whatsapp_updates')->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
        }
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['pending' => null, 'opted_out_at' => now(), 'updated_at' => now()]);
        if ($contact->phone_e164) {
            Enquiry::where('phone_e164', $contact->phone_e164)->whereNotNull('next_follow_up_at')->update(['next_follow_up_at' => null]);
        }

        return 'You will not get WhatsApp updates from us any more. You can still message us here at any time. 🙏';
    }

    private function reply(object $contact, object $msg): string
    {
        // Only a number WhatsApp proved for this chat links it to an account (a typed number never does).
        $user = $contact->user_id && $contact->phone_verified ? User::find($contact->user_id) : null;
        $pending = $contact->pending ? (json_decode($contact->pending, true) ?: null) : null;
        $collected = $contact->collected ? (json_decode($contact->collected, true) ?: []) : [];
        if (! $this->ai->available()) {
            // No AI key: answer from the website guide and let the team know.
            $r = rescue(fn () => (new SiteGuide($user, 'whatsapp'))->answer($msg->body), ['reply' => '', 'handoff' => true], false);
            if ($r['handoff'] ?? false) {
                $this->flag($contact, 'The website guide could not answer.');
            }

            return self::plain((string) ($r['reply'] ?? ''));
        }
        $messages = array_merge(
            [['role' => 'system', 'content' => $this->systemPrompt($user, $contact, $pending, $collected)]],
            $this->inbox->history($contact->id, 12, $msg->id),
            [['role' => 'user', 'content' => mb_substr($msg->body, 0, 2000)]],
        );
        try {
            // Live tools (services and prices, Rashifal, Panchang, muhurat, festivals, calculators, policies) so every
            // question about the website gets a real answer. Booking and account tools stay off on WhatsApp.
            // A number that WhatsApp itself gave us may book: the account is found or made when they book,
            // and the payment / details links sign them in. Hidden-number chats are sent to the website.
            $canBook = $contact->phone_verified && $contact->phone_e164 && (! $user || ! $user->isStaff());
            $tools = new AssistantTools($canBook ? $user : null, 'whatsapp');
            $tools->scope = 'wa:'.$contact->id;
            if ($canBook) {
                $tools->userResolver = fn () => $this->accountFor(DB::table('whatsapp_contacts')->find($contact->id));
                $tools->linkWrapper = fn (User $u, string $url) => WhatsAppLink::to($u, $url, DB::table('whatsapp_contacts')->find($contact->id));
            }
            [, , $text] = $this->ai->withPurpose('whatsapp')->completeWithTools($messages, AssistantTools::definitions($canBook, (bool) app(SettingsRepository::class)->get('ai.web_search', true)),
                fn ($name, $args) => $tools->run($name, $args), 6, 50);
            // The payment or details link must reach the customer even if the AI forgot to write it.
            foreach (collect($tools->actions)->whereIn('type', ['pay', 'details'])->unique('url') as $a) {
                if (! str_contains($text, (string) $a['url'])) {
                    $text .= "\n\n".$a['label'].': '.$a['url'];
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->flag($contact, 'AI did not answer: '.mb_substr($e->getMessage(), 0, 120));

            return 'Namaste 🙏 Thank you for your message. Our team will reply to you shortly.';
        }

        return $this->applyActions($contact, $user, $pending, $collected, $text);
    }

    private function systemPrompt(?User $user, object $contact, ?array $pending, array $collected): string
    {
        $site = rtrim((string) config('app.url'), '/');
        $p = app(Assistant::class)->systemPrompt($user);
        $p .= "\n\nYOU ARE NOW REPLYING ON WHATSAPP to ".($contact->name ?: 'a customer').' ('.($contact->phone_e164 ?: 'number not shared yet').').'
            .($user ? ' This number belongs to the signed-up customer '.$user->name.'.' : ' This number has no account on the website yet.')
            ."\nWhatsApp rules: reply in the customer's language (Hindi, Hinglish or English); at most 120 words; plain text, *bold* only for one or two key words; no markdown links or tables — write full web addresses like $site/services/<slug>. "
            .($contact->phone_verified && $contact->phone_e164
                ? 'The customer CAN BOOK RIGHT HERE ON WHATSAPP: find the service (search_services, service_details), tell them the options and prices, for calls check free_times; '
                  .'when they clearly confirm the option (and date/time for a call), and agree to our terms ('.$site.'/terms), call book_consultation or start_order and send the link from the result exactly as given (it opens their payment page already signed in). Never invent links or prices. '
                : "Booking, payment and reports happen on the website or app: give the exact page ($site/services/<slug>, $site/account/sign-in). ")
            ."Services other than Acharya Ji's own consultation are booked with a small advance (usually 5%) and the balance is paid after the work; live consultations are paid in full. "
            .'Never ask for card, UPI PIN, OTP or passwords; never promise outcomes. If the customer is upset, asks for a person, or you cannot help, add [HANDOFF] at the very end.';
        if ($pending) {
            $missing = array_values(array_diff($pending['fields'] ?? [], array_keys($collected)));
            $p .= "\n\nOPEN TASK: our team needs details for ".($pending['label'] ?? 'the customer\'s request').'. Still missing: '
                .($missing ? implode(', ', array_map(fn ($f) => self::FIELD_LABELS[$f] ?? $f, $missing)) : 'nothing')
                .'. Already received: '.($collected ? json_encode($collected, JSON_UNESCAPED_UNICODE) : 'none').'. '
                .'Ask for the missing details politely, one or two at a time. ';
        }
        $p .= "\n\nDATA CAPTURE: whenever the customer gives any of these details, add at the very end of your reply one line exactly like [[SAVE:{\"birth_date\":\"1990-05-21\"}]] "
            .'using only these keys: '.implode(', ', array_keys(self::FIELDS)).' (dates YYYY-MM-DD, time HH:MM 24-hour, mode one of video|audio|in_person|chat). '
            .'If the customer asks for a consultation, report, puja or any service and you know their name and what they need, add once at the very end: '
            .'[[ENQUIRY:{"service":"<service slug from the list, or short text>","summary":"<one-line summary of their need>"}]]. These tags are removed before the customer sees the reply.';

        return $p;
    }

    /** The customer account of a WhatsApp number (verified by WhatsApp), made on the first booking. */
    private function accountFor(object $contact): ?User
    {
        if (! $contact->phone_verified || ! $contact->phone_e164) {
            return null;
        }
        $u = User::query()->where('phone_e164', $contact->phone_e164)->where(fn ($q) => $q->whereNotNull('phone_verified_at')->orWhere('kind', '!=', User::KIND_CUSTOMER))->first();
        if ($u) {
            return $u->isStaff() || ! $u->isActive() ? null : $u;
        }
        // WhatsApp proved this number; an account that only typed it (never verified) gives it up.
        User::query()->where('phone_e164', $contact->phone_e164)->whereNull('phone_verified_at')->where('kind', User::KIND_CUSTOMER)->update(['phone_e164' => null, 'updated_at' => now()]);
        $collected = $contact->collected ? (json_decode($contact->collected, true) ?: []) : [];
        $u = new User(['name' => mb_substr((string) ($collected['name'] ?? $contact->name ?? 'Customer'), 0, 120)]);
        $u->kind = User::KIND_CUSTOMER;
        $u->phone_e164 = $contact->phone_e164;
        $u->phone_verified_at = now();
        $u->signup_channel = 'wa';
        $u->save();
        DB::table('consents')->insert(['user_id' => $u->id, 'type' => 'whatsapp_updates', 'version' => '2026-12-03', 'granted_at' => now(), 'ip' => null]);
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['user_id' => $u->id, 'updated_at' => now()]);
        $this->audit->record('customer.registered', $u, ['channel' => 'whatsapp'], $u);

        return $u;
    }

    /** Reads the [[SAVE]] / [[ENQUIRY]] / [HANDOFF] tags, stores them and returns the clean reply. */
    private function applyActions(object $contact, ?User $user, ?array $pending, array $collected, string $text): string
    {
        $save = [];
        $enquiry = null;
        if (preg_match_all('/\[\[(SAVE|ENQUIRY):(\{.*?\})\]\]/s', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $tag) {
                $data = json_decode($tag[2], true);
                if (! is_array($data)) {
                    continue;
                }
                if ($tag[1] === 'SAVE') {
                    foreach ($data as $k => $v) {
                        if (isset(self::FIELDS[$k]) && is_string($v) && preg_match(self::FIELDS[$k], trim($v)) && self::validValue($k, trim($v))) {
                            $save[$k] = mb_substr(trim(strip_tags($v)), 0, 1500);
                        }
                    }
                } else {
                    $enquiry = $data;
                }
            }
        }
        $handoff = str_contains($text, Assistant::HANDOFF);
        $clean = self::plain(preg_replace('/\[\[(SAVE|ENQUIRY):.*?\]\]/s', '', str_replace(Assistant::HANDOFF, '', $text)));

        // A typed mobile number stays in the collected answers only (used for the enquiry). It never becomes the chat's
        // number or links an account: only WhatsApp itself can prove a number (see WhatsAppInbox::confirmFromChat).
        if ($save) {
            $collected = array_merge($collected, $save);
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['collected' => json_encode($collected, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            if (! empty($save['name']) && ! $contact->name) {
                DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['name' => $save['name']]);
            }
            if ($pending) {
                $this->completePending($contact, $pending, $collected);
            }
        }
        if ($enquiry && ! $pending) {
            $this->createEnquiry($contact, $user, $collected, $enquiry);
        }
        if ($handoff) {
            $this->flag($contact, 'The customer needs a person.');
        }

        return $clean;
    }

    /** Copies collected answers into the enquiry and tells the team when everything is in. */
    private function completePending(object $contact, array $pending, array $collected): void
    {
        if (($pending['type'] ?? '') === 'enquiry' && ($e = Enquiry::where('ref', $pending['ref'] ?? '')->first())) {
            $fill = [];
            foreach (['birth_date', 'birth_time', 'birth_place', 'preferred_date', 'mode'] as $f) {
                if (! empty($collected[$f]) && empty($e->{$f})) {
                    $fill[$f] = $collected[$f];
                }
            }
            if (! empty($collected['preferred_date']) && $collected['preferred_date'] < now('Asia/Kolkata')->format('Y-m-d')) {
                unset($fill['preferred_date']);
            }
            $e->forceFill($fill + ['whatsapp_answers' => json_encode($collected, JSON_UNESCAPED_UNICODE)])->save();
        }
        $missing = array_diff($pending['fields'] ?? [], array_keys($collected));
        if (! $missing && ($pending['type'] ?? '') === 'enquiry_new') {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['pending' => null, 'updated_at' => now()]);
            $fresh = DB::table('whatsapp_contacts')->find($contact->id);
            if (self::enquiryPhone($fresh, $collected)) {
                $this->createEnquiry($fresh, $fresh->user_id && $fresh->phone_verified ? User::find($fresh->user_id) : null, $collected, ['summary' => preg_replace('/^a new request \(|\)$/', '', (string) ($pending['label'] ?? ''))]);
            }

            return;
        }
        if (! $missing) {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['pending' => null, 'updated_at' => now()]);
            app(StaffAlerts::class)->send('bookings.view', 'WhatsApp: details received', ($contact->name ?: $contact->phone_e164 ?: 'A WhatsApp customer').' sent every detail for '.($pending['label'] ?? 'their request').' on WhatsApp.',
                route('admin.whatsapp.inbox.show', $contact->id));
        }
    }

    /** A request typed on WhatsApp becomes an enquiry (at most three a day per number). */
    private function createEnquiry(object $contact, ?User $user, array $collected, array $data): void
    {
        $phone = self::enquiryPhone($contact, $collected);
        if (! $phone) {
            // Hidden-number chat: ask for the number first; the enquiry is made once it is known.
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['pending' => json_encode(['type' => 'enquiry_new', 'ref' => '', 'label' => 'a new request ('.mb_substr((string) ($data['summary'] ?? ''), 0, 80).')', 'fields' => ['phone', 'name']]), 'updated_at' => now()]);

            return;
        }
        $typed = ! $contact->phone_e164;
        if (Enquiry::where('phone_e164', $phone)->where('created_at', '>=', now()->subDay())->count() >= 3) {
            return;
        }
        $slug = is_string($data['service'] ?? null) ? trim($data['service']) : '';
        $offering = $slug !== '' ? Offering::query()->where('slug', $slug)->where('status', 'active')->first() : null;
        $summary = mb_substr(trim(strip_tags((string) ($data['summary'] ?? ''))), 0, 1000);
        $e = Enquiry::create([
            'user_id' => $user?->id, 'offering_id' => $offering?->id, 'name' => mb_substr($collected['name'] ?? $user?->name ?? $contact->name ?? 'WhatsApp customer', 0, 120),
            'phone_e164' => $phone, 'email' => $collected['email'] ?? $user?->email, 'mode' => $collected['mode'] ?? null,
            'preferred_date' => isset($collected['preferred_date']) && $collected['preferred_date'] >= now('Asia/Kolkata')->format('Y-m-d') ? $collected['preferred_date'] : null,
            'birth_date' => $collected['birth_date'] ?? null, 'birth_time' => $collected['birth_time'] ?? null, 'birth_place' => $collected['birth_place'] ?? null,
            'message' => trim('[WhatsApp'.($typed ? ', number typed in a hidden-number chat, not verified' : '').'] '.($offering ? '' : ($slug !== '' ? 'Service: '.mb_substr($slug, 0, 120).'. ' : '')).$summary),
        ]);
        $e->forceFill(['whatsapp_answers' => json_encode($collected, JSON_UNESCAPED_UNICODE), 'source' => 'whatsapp'])->save();
        $this->audit->record('enquiry.created', $e, ['via' => 'whatsapp'], null, 'whatsapp');
        app(StaffAlerts::class)->send('bookings.view', 'New WhatsApp enquiry', ($e->name).' ('.$phone.($typed ? ', typed' : '').') on WhatsApp: '.($offering?->t('en')?->title ?? $slug).'. '.$summary, route('admin.enquiries.show', $e));
        $fields = array_values(array_diff(['name', 'birth_date', 'birth_time', 'birth_place', 'preferred_date'], array_keys($collected)));
        if ($fields) {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['pending' => json_encode(['type' => 'enquiry', 'ref' => $e->ref, 'label' => 'enquiry '.substr($e->ref, -8), 'fields' => $fields]), 'updated_at' => now()]);
        }
    }

    /** The chat's own number, or for a hidden-number chat the number the customer typed (enquiry record only). */
    private static function enquiryPhone(object $contact, array $collected): ?string
    {
        return $contact->phone_e164 ? (string) $contact->phone_e164 : WhatsAppConfig::e164((string) ($collected['phone'] ?? ''));
    }

    /** Checks beyond the pattern: real calendar dates in the supported years, and emails that fit the column. */
    public static function validValue(string $key, string $value): bool
    {
        return match ($key) {
            'birth_date', 'preferred_date' => checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
                && (int) substr($value, 0, 4) >= 1800 && (int) substr($value, 0, 4) <= 2399,
            'email' => strlen($value) <= 190 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            default => true,
        };
    }

    private function flag(object $contact, string $why): void
    {
        $was = (bool) DB::table('whatsapp_contacts')->where('id', $contact->id)->value('needs_person');
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['needs_person' => true, 'updated_at' => now()]);
        if (! $was) {
            app(StaffAlerts::class)->send('whatsapp.inbox', 'WhatsApp needs a person', ($contact->name ?: $contact->phone_e164 ?: 'A WhatsApp customer').': '.$why, route('admin.whatsapp.inbox.show', $contact->id));
        }
    }

    /** WhatsApp shows plain text: drop markdown links, headings and HTML. */
    public static function plain(string $text): string
    {
        $text = strip_tags($text);
        $text = preg_replace('/\[([^\]]+)\]\((https?:[^)\s]+)\)/', '$1: $2', $text) ?? $text;
        $text = preg_replace('/^#{1,6}\s*/m', '', $text) ?? $text;
        $text = str_replace('**', '*', $text);

        return trim(mb_substr(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text, 0, 3500));
    }
}
