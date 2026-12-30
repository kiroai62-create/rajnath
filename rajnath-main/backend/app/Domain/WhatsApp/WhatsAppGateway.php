<?php

namespace App\Domain\WhatsApp;

use App\Domain\Messaging\DeliveryLog;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends a WhatsApp message through whichever connection is active (Cloud API or WhatsApp Web)
 * and records it in the inbox and the delivery log. Never throws: returns false on failure.
 */
class WhatsAppGateway
{
    public function __construct(private WhatsAppConfig $cfg, private WhatsAppInbox $inbox, private DeliveryLog $log) {}

    public function available(): bool
    {
        return $this->cfg->available();
    }

    /**
     * @param  string  $author  bot | staff:<id> | system
     * @param  bool  $businessInitiated  true for notices we start (outside the customer's 24-hour window on the Cloud API a template is used)
     */
    public function send(string $e164, string $text, string $author = 'system', bool $businessInitiated = false, string $purpose = 'whatsapp', int $delayMs = 0): bool
    {
        if (! WhatsAppConfig::e164($e164)) {
            return false;
        }

        return $this->sendToContact($this->inbox->contact($e164), $text, $author, $businessInitiated, $purpose, $delayMs);
    }

    /** Sends to a chat (by number, or by its hidden-number chat id on WhatsApp Web). */
    public function sendToContact(object $contact, string $text, string $author = 'system', bool $businessInitiated = false, string $purpose = 'whatsapp', int $delayMs = 0): bool
    {
        $mode = $this->cfg->mode();
        $e164 = $contact->phone_e164 ? (string) $contact->phone_e164 : null;
        if ($mode === 'off' || ! $this->cfg->available() || (! $e164 && ! ($mode === 'web' && $contact->wa_jid))) {
            return false;
        }
        $text = trim($text);
        $started = hrtime(true);
        try {
            if ($mode === 'cloud') {
                if ($delayMs > 0) {
                    usleep(min($delayMs, 10000) * 1000);   // the Cloud API has no typing indicator; just wait
                }
                $api = app(CloudApi::class);
                $inWindow = $contact->last_inbound_at && now()->diffInHours($contact->last_inbound_at, true) < 23;
                $template = (string) $this->cfg->get('whatsapp.cloud.template');
                $id = $businessInitiated && ! $inWindow && $template !== ''
                    ? $api->sendTemplate($e164, $template, (string) $this->cfg->get('whatsapp.cloud.template_language', 'en'), $text)
                    : $api->sendText($e164, $text);
            } else {
                // The hidden-number chat id is used only when WhatsApp proved it belongs to this number (or there is no
                // number): an unproven chat never receives messages meant for the number.
                $jid = $contact->wa_jid && (! empty($contact->phone_verified) || ! $e164) ? (string) $contact->wa_jid : null;
                $id = app(WebSidecar::class)->sendText($e164, $text, $delayMs, $jid);
            }
            $this->inbox->recordOutbound($mode, $contact, $id ?: null, $text, $author);
            $this->log->record('whatsapp', $mode, $purpose, $e164 ?? (string) $contact->wa_jid, true, $id ?: null, null, $started);

            return true;
        } catch (Throwable $e) {
            report($e);
            $this->inbox->recordOutbound($mode, $contact, null, $text, $author, 'failed', $e->getMessage());
            $this->log->record('whatsapp', $mode, $purpose, $e164 ?? (string) $contact->wa_jid, false, null, mb_substr($e->getMessage(), 0, 200), $started);

            return false;
        }
    }

    /** Sends to a customer account only when they agreed to WhatsApp updates and have a mobile number. */
    public function sendToUser(int $userId, string $text, string $purpose = 'notice'): bool
    {
        $u = DB::table('users')->where('id', $userId)->first(['id', 'phone_e164', 'status']);
        if (! $u || ! $u->phone_e164 || ($u->status ?? '') === 'anonymized' || ! self::consented($userId)) {
            return false;
        }

        return $this->send($u->phone_e164, $text, 'system', true, $purpose);
    }

    public static function consented(int $userId): bool
    {
        return DB::table('consents')->where('user_id', $userId)->where('type', 'whatsapp_updates')->whereNull('withdrawn_at')->exists();
    }
}
