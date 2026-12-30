<?php

namespace App\Domain\WhatsApp;

use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Settings of the WhatsApp automation (Admin › WhatsApp automation). Two ways to connect:
 *  - "cloud": the official Meta WhatsApp Cloud API (business number, access token, app secret).
 *  - "web": a WhatsApp number linked by scanning a QR code, run by the sidecar service in
 *    deploy/whatsapp (WhatsApp Web protocol). Easy to start; Meta may limit unofficial use.
 * Secrets are stored encrypted; the sidecar's shared secret lives in the server .env only.
 */
class WhatsAppConfig
{
    public const MODES = ['off' => 'Off', 'cloud' => 'Meta WhatsApp Cloud API (official)', 'web' => 'WhatsApp Web — scan a QR code'];

    public const SECRET_KEYS = ['whatsapp.cloud.token', 'whatsapp.cloud.app_secret', 'whatsapp.cloud.verify_token'];

    public function __construct(private SettingsRepository $settings) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->settings->get($key, $default);
    }

    public function mode(): string
    {
        $m = (string) $this->settings->get('whatsapp.mode', 'off');

        return isset(self::MODES[$m]) ? $m : 'off';
    }

    /** Phone number ID and access token are set: messages can be sent (the App secret is only needed for incoming ones). */
    public function cloudConfigured(): bool
    {
        return (bool) ($this->settings->get('whatsapp.cloud.phone_number_id') && $this->settings->get('whatsapp.cloud.token'));
    }

    /** The App secret is set too, so incoming Cloud API messages can be verified (without it they are all rejected). */
    public function cloudInboundReady(): bool
    {
        return $this->cloudConfigured() && (bool) $this->settings->get('whatsapp.cloud.app_secret');
    }

    /** Warning for the WhatsApp settings and health pages, or null when nothing is missing. */
    public function inboundWarning(): ?string
    {
        return $this->mode() === 'cloud' && $this->cloudConfigured() && ! $this->cloudInboundReady()
            ? 'The App secret is not saved: messages are sent, but every incoming WhatsApp message is rejected (the bot cannot answer). Add it in Admin › WhatsApp automation.'
            : null;
    }

    public function sidecarConfigured(): bool
    {
        return (string) config('services.whatsapp.sidecar_secret') !== '';
    }

    /** Whether messages can be sent right now. */
    public function available(): bool
    {
        return match ($this->mode()) {
            'cloud' => $this->cloudConfigured(),
            'web' => $this->sidecarConfigured() && Cache::remember('wa.web.open', 30, fn () => (app(WebSidecar::class)->status()['state'] ?? '') === 'open'),
            default => false,
        };
    }

    public function botEnabled(): bool
    {
        return (bool) $this->settings->get('whatsapp.bot.enabled', true);
    }

    /** Random wait (ms) with "typing…" before a bot reply, between the admin's min and max seconds (default 5–8 s). */
    public function replyDelayMs(): int
    {
        $min = max(0, min(30, (int) $this->settings->get('whatsapp.delay_min', 5)));
        $max = max($min, min(30, (int) $this->settings->get('whatsapp.delay_max', 8)));

        return random_int($min * 1000, $max * 1000);
    }

    public function followUpsEnabled(): bool
    {
        return (bool) $this->settings->get('whatsapp.followups', true);
    }

    public function notificationsEnabled(): bool
    {
        return (bool) $this->settings->get('whatsapp.notify', true);
    }

    /** Token Meta sends back when the webhook is verified; created once. */
    public function verifyToken(): string
    {
        $t = (string) $this->settings->get('whatsapp.cloud.verify_token');
        if ($t === '') {
            $t = Str::random(40);
            $this->settings->set('whatsapp.cloud.verify_token', $t, secret: true, group: 'whatsapp');
        }

        return $t;
    }

    /** Normalises a WhatsApp id or phone ("919876543210", "+91 98765 43210", "9198…@s.whatsapp.net") to E.164. */
    public static function e164(string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', strtok($raw, '@:') ?: '');
        if (strlen($digits) === 10 && preg_match('/^[6-9]/', $digits)) {
            $digits = '91'.$digits;
        }

        return preg_match('/^[1-9]\d{7,14}$/', (string) $digits) ? '+'.$digits : null;
    }
}
