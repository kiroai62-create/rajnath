<?php

namespace App\Domain\Identity;

use App\Domain\Identity\Otp\OtpException;
use App\Domain\Identity\Otp\OtpService;
use App\Domain\Legal\LegalDocuments;
use App\Domain\Messaging\Sms\SmsManager;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Passwordless customer sign-in with an email or mobile OTP. The same flow registers new
 * customers (after terms acceptance) and serves as account recovery: a customer who loses one
 * channel signs in with the other verified channel.
 *
 * Every sign-in collects a mobile number. When an SMS provider (Twilio / Fast2SMS) is active the
 * code goes by SMS to that number; otherwise it goes by email and the mobile number is saved for
 * WhatsApp updates (with the customer's consent). Only the contact that received the code counts
 * as verified; the other one is never used to find or join an existing account.
 */
class CustomerAuth
{
    public const TERMS_VERSION = '2026-10-28';

    public const WHATSAPP_CONSENT = 'whatsapp_updates';

    public function __construct(private OtpService $otp, private AuditLogger $audit) {}

    /** Whether a sign-in code can go by SMS to this number (an SMS provider is set up for its country). */
    public static function smsAvailable(?string $e164 = '+919999999999'): bool
    {
        $driver = app(SmsManager::class)->driverFor($e164 ?: '+919999999999');

        return $driver !== null && $driver->configurationError() === null;
    }

    /** Which channel the sign-in form uses by default: "sms" when SMS works, else "email". */
    public static function defaultMethod(): string
    {
        return self::smsAvailable() ? 'sms' : 'email';
    }

    /** Normalises a mobile number to E.164 (+91 for 10-digit Indian numbers). */
    public static function normalisePhone(?string $raw, string $field = 'phone'): string
    {
        $digits = preg_replace('/[\s\-()]/', '', (string) $raw);
        if (preg_match('/^(?:\+?91|0)?([6-9]\d{9})$/', $digits, $m)) {
            return '+91'.$m[1];
        }
        if (preg_match('/^\+[1-9]\d{7,14}$/', $digits)) {
            return $digits;
        }
        throw ValidationException::withMessages([$field => 'Enter your mobile number (10 digits, or with country code like +44…).']);
    }

    public static function normaliseEmail(?string $raw, string $field = 'email'): string
    {
        $email = strtolower(trim((string) $raw));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            throw ValidationException::withMessages([$field => 'Enter a valid email address.']);
        }

        return $email;
    }

    /**
     * Starts sign-in with a mobile number (always) and an email (needed when the code goes by
     * email). Returns the challenge ref and the channel used.
     *
     * @return array{ref: string, channel: string}
     *
     * @throws OtpException|ValidationException
     */
    public function startWithPhone(?string $phone, ?string $email, bool $whatsapp, ?string $method, ?string $ip): array
    {
        $email = $email !== null && trim($email) !== '' ? self::normaliseEmail($email) : null;
        $isReviewer = $email === PlayReviewer::EMAIL;
        // The Google Play reviewer signs in by email with a fixed code; a phone number is optional for that one account.
        $phoneE164 = $isReviewer && trim((string) $phone) === '' ? null : self::normalisePhone($phone);
        $method = in_array($method, ['sms', 'email'], true) ? $method : self::defaultMethod();
        if ($method === 'sms' && ! self::smsAvailable($phoneE164)) {
            $method = 'email';
        }
        if ($isReviewer) {
            $method = 'email';
        }
        $meta = ['whatsapp' => $whatsapp];
        if ($method === 'sms') {
            $meta['email'] = $email;

            return ['ref' => $this->otp->issue('sms', $phoneE164, 'login', $ip, null, $meta), 'channel' => 'sms'];
        }
        if (! $email) {
            throw ValidationException::withMessages(['email' => 'Enter your email address. We will send the sign-in code there.']);
        }
        $meta['phone'] = $phoneE164;

        return ['ref' => $this->otp->issue('email', $email, 'login', $ip, null, $meta), 'channel' => 'email'];
    }

    public static function hasWhatsAppConsent(User $u): bool
    {
        return DB::table('consents')->where('user_id', $u->id)->where('type', self::WHATSAPP_CONSENT)->whereNull('withdrawn_at')->exists();
    }

    public static function setWhatsAppConsent(User $u, bool $granted, ?string $ip): void
    {
        $has = self::hasWhatsAppConsent($u);
        if ($granted && ! $has) {
            DB::table('consents')->insert(['user_id' => $u->id, 'type' => self::WHATSAPP_CONSENT, 'version' => '2026-12-03', 'granted_at' => now(), 'ip' => $ip]);
        } elseif (! $granted && $has) {
            DB::table('consents')->where('user_id', $u->id)->where('type', self::WHATSAPP_CONSENT)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
        }
    }

    /** @return array{channel: string, destination: string} */
    public static function parseIdentifier(string $raw): array
    {
        $raw = trim($raw);
        if (str_contains($raw, '@')) {
            $email = strtolower($raw);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                throw ValidationException::withMessages(['identifier' => 'Enter a valid email address.']);
            }

            return ['channel' => 'email', 'destination' => $email];
        }
        $digits = preg_replace('/[\s\-()]/', '', $raw);
        if (preg_match('/^(?:\+?91|0)?([6-9]\d{9})$/', $digits, $m)) {
            return ['channel' => 'sms', 'destination' => '+91'.$m[1]];
        }
        if (preg_match('/^\+[1-9]\d{7,14}$/', $digits)) {
            return ['channel' => 'sms', 'destination' => $digits];
        }
        throw ValidationException::withMessages(['identifier' => 'Enter an email address or a mobile number (10 digits, or with country code like +44…).']);
    }

    /** @throws OtpException */
    public function start(string $identifier, ?string $ip): string
    {
        ['channel' => $ch, 'destination' => $dest] = self::parseIdentifier($identifier);

        // Same behaviour whether or not an account exists (no account enumeration).
        return $this->otp->issue($ch, $dest, 'login', $ip);
    }

    /**
     * @return array{user: User, created: bool}
     *
     * @throws OtpException|ValidationException
     */
    public function complete(string $ref, string $code, bool $acceptedTerms, ?string $name, ?string $ip): array
    {
        // Pre-check before consuming the code, so a new customer who forgot to tick the terms
        // box does not burn their OTP.
        $peek = DB::table('otp_challenges')->where('ref', $ref)->first();
        if ($peek) {
            $dest = Crypt::decryptString($peek->destination);
            $exists = $this->findByContact($peek->channel, $dest);
            if (! $exists && ! $acceptedTerms) {
                throw ValidationException::withMessages(['terms' => 'Please accept the Terms and Privacy Policy to create your account.']);
            }
        }

        $c = $this->otp->verify($ref, $code, 'login');

        return DB::transaction(function () use ($c, $acceptedTerms, $name, $ip) {
            $user = $this->findByContact($c['channel'], $c['destination'], lock: true);
            $created = false;
            if ($user) {
                if ($user->kind === User::KIND_STAFF) {
                    throw ValidationException::withMessages(['code' => 'This address belongs to a staff account. Please use staff sign in.']);
                }
                if (! $user->isActive()) {
                    throw ValidationException::withMessages(['code' => 'This account is not active. Please contact support.']);
                }
            } else {
                if (! $acceptedTerms) {
                    throw ValidationException::withMessages(['terms' => 'Please accept the Terms and Privacy Policy to create your account.']);
                }
                $user = new User(['name' => $name ? mb_substr(trim($name), 0, 120) : 'Customer']);
                $user->kind = User::KIND_CUSTOMER;
                $user->signup_channel = request()->is('api/*') ? 'app' : 'web';
                $c['channel'] === 'email' ? $user->email = $c['destination'] : $user->phone_e164 = $c['destination'];
                $user->terms_accepted_at = now();
                $user->save();
                DB::table('consents')->insert(['user_id' => $user->id, 'type' => 'terms_privacy', 'version' => LegalDocuments::consentVersion(), 'granted_at' => now(), 'ip' => $ip]);
                $created = true;
            }
            if ($c['channel'] === 'email') {
                $user->email_verified_at ??= now();
            } else {
                $user->phone_verified_at ??= now();
            }
            // The other contact typed on the sign-in form is saved (unverified) only when the account
            // has none yet and nobody else uses it. It is never used to find an account.
            $meta = $c['meta'] ?? [];
            if (! empty($meta['phone']) && ! $user->phone_e164 && ! User::query()->where('phone_e164', $meta['phone'])->whereKeyNot($user->id ?? 0)->exists()) {
                $user->phone_e164 = (string) $meta['phone'];
            }
            if (! empty($meta['email']) && ! $user->email && ! User::query()->where('email', $meta['email'])->whereKeyNot($user->id ?? 0)->exists()) {
                $user->email = (string) $meta['email'];
            }
            $user->last_login_at = now();
            $user->save();
            if (array_key_exists('whatsapp', $meta)) {
                self::setWhatsAppConsent($user, (bool) $meta['whatsapp'], $ip);
            }
            $this->audit->record($created ? 'customer.registered' : 'customer.login', $user, ['channel' => $c['channel']], $user);

            return ['user' => $user, 'created' => $created];
        });
    }

    public function findByContact(string $channel, string $destination, bool $lock = false): ?User
    {
        $q = User::query()->where($channel === 'email' ? 'email' : 'phone_e164', $destination);

        return ($lock ? $q->lockForUpdate() : $q)->first();
    }
}
