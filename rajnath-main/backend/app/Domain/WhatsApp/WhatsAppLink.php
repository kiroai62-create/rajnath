<?php

namespace App\Domain\WhatsApp;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Links sent to a customer on WhatsApp that open their checkout or details form already signed in.
 * They are sent only to the account's own WhatsApp number (which proves the number like an OTP), are signed,
 * expire after 24 hours and work at most 5 times; link previews never use them up.
 */
class WhatsAppLink
{
    public const HOURS = 24;

    public const USES = 5;

    public static function to(User $u, string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (! self::allowed($path)) {
            return $url;
        }
        $nonce = Str::random(32);
        Cache::put('wa:link:'.$nonce, ['u' => $u->id, 'left' => self::USES], now()->addHours(self::HOURS));

        return URL::temporarySignedRoute('wa.continue', now()->addHours(self::HOURS), ['n' => $nonce, 'to' => $path]);
    }

    /** Only the customer's own checkout, booking and account pages. */
    public static function allowed(string $path): bool
    {
        return (bool) preg_match('#^/(checkout|account)(/[A-Za-z0-9_\-]+)*/?$#', $path);
    }
}
