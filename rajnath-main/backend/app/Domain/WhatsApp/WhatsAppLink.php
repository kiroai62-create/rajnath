<?php

namespace App\Domain\WhatsApp;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Links sent to a customer on WhatsApp that open their checkout or details form already signed in.
 * They are issued only into a chat whose number WhatsApp itself proved and only for the account with that same
 * mobile number (which proves the number like an OTP), are signed, expire after 24 hours and work at most 5 times;
 * link previews never use them up.
 */
class WhatsAppLink
{
    public const HOURS = 24;

    public const USES = 5;

    /**
     * A signed-in link for $u, sent into the chat $contact. Any other case (unproven number, number of a different
     * account, staff) gets the plain URL, which asks the customer to sign in.
     */
    public static function to(User $u, string $url, object $contact): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (! self::allowed($path) || ! self::mayIssue($u, $contact)) {
            return $url;
        }
        $nonce = Str::random(32);
        $expires = now()->addHours(self::HOURS);
        Cache::put('wa:link:'.$nonce, ['u' => $u->id, 'p' => (string) $u->phone_e164], $expires);
        Cache::put('wa:link:'.$nonce.':left', self::USES, $expires);

        return URL::temporarySignedRoute('wa.continue', $expires, ['n' => $nonce, 'to' => $path]);
    }

    /** The chat's number is verified by WhatsApp and is the account's own mobile number. */
    public static function mayIssue(User $u, object $contact): bool
    {
        $phone = (string) ($contact->phone_e164 ?? '');

        return ! empty($contact->phone_verified) && $phone !== '' && $phone === (string) $u->phone_e164
            && ($contact->user_id === null || (int) $contact->user_id === $u->id)
            && $u->kind === User::KIND_CUSTOMER && ! $u->isStaff() && $u->isActive();
    }

    /** At sign-in: the number is still the account's and still verified on WhatsApp. */
    public static function stillValid(User $u, string $phone): bool
    {
        return $phone !== '' && $phone === (string) $u->phone_e164
            && DB::table('whatsapp_contacts')->where('phone_e164', $phone)->where('phone_verified', true)->exists();
    }

    /** Only the customer's own checkout, booking and account pages. */
    public static function allowed(string $path): bool
    {
        return (bool) preg_match('#^/(checkout|account)(/[A-Za-z0-9_\-]+)*/?$#', $path);
    }
}
