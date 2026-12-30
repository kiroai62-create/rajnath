<?php

namespace App\Domain\Identity\Otp;

use App\Domain\Identity\PlayReviewer;
use App\Domain\Messaging\DeliveryLog;
use App\Domain\Messaging\ProviderConfig;
use App\Domain\Messaging\Sms\SmsManager;
use App\Mail\OtpMail;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Issues and verifies one-time codes sent by email or SMS.
 *
 * Rules: 6 digits, valid 10 minutes, 5 wrong attempts per challenge (a resend keeps the count),
 * resend after 30 s, at most 5 sends per code, 5 new codes per destination per hour, 30 per IP
 * per hour, and a cap on wrong codes per destination across all its challenges (config/otp.php).
 * SMS codes also have site-wide, international and per-prefix budgets. Only an HMAC of the code
 * is stored. Verification is atomic (row lock), so a code works exactly once.
 * The Google Play reviewer login (PlayReviewer) gets its fixed code instead, with no email sent.
 */
class OtpService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 30;

    public const MAX_SENDS = 5;

    public const PER_DESTINATION_HOUR = 5;

    public const PER_IP_HOUR = 30;

    public function __construct(private SmsManager $sms, private DeliveryLog $log, private PlayReviewer $reviewer) {}

    public static function destinationHash(string $channel, string $destination): string
    {
        return hash_hmac('sha256', $channel.'|'.strtolower($destination), (string) config('app.key'));
    }

    private static function codeHash(string $ref, string $code): string
    {
        return hash_hmac('sha256', $ref.'|'.$code, (string) config('app.key'));
    }

    /** @throws OtpException */
    public function issue(string $channel, string $destination, string $purpose, ?string $ip, ?int $userId = null, ?array $meta = null): string
    {
        $dh = self::destinationHash($channel, $destination);
        $hourAgo = now()->subHour();
        $review = $this->reviewer->matches($channel, $destination, $purpose);
        if (! $review && DB::table('otp_challenges')->where('destination_hash', $dh)->where('created_at', '>', $hourAgo)->count() >= self::PER_DESTINATION_HOUR) {
            throw new OtpException('Too many codes requested for this address. Please try again in an hour.', 'rate_limited');
        }
        if ($ip && DB::table('otp_challenges')->where('ip', $ip)->where('created_at', '>', $hourAgo)->count() >= self::PER_IP_HOUR) {
            throw new OtpException('Too many codes requested from this network. Please try again later.', 'rate_limited');
        }
        if (! $review && $channel === 'sms') {
            self::spendSmsBudget($destination);
        }
        $ref = (string) Str::ulid();
        $code = $review ? (string) $this->reviewer->code() : $this->newCode();
        DB::table('otp_challenges')->insert([
            'ref' => $ref, 'channel' => $channel, 'purpose' => $purpose, 'destination_hash' => $dh,
            'destination' => Crypt::encryptString($destination), 'user_id' => $userId,
            'code_hash' => self::codeHash($ref, $code), 'attempts' => 0, 'sends' => 1,
            'last_sent_at' => now(), 'expires_at' => now()->addMinutes(self::TTL_MINUTES), 'ip' => $ip,
            // Extra sign-in details (the second contact, WhatsApp consent), encrypted like the destination.
            'meta' => $meta ? Crypt::encryptString((string) json_encode($meta)) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! $review) {
            $this->deliver($channel, $destination, $code, $purpose);
        }

        return $ref;
    }

    /** Re-sends a fresh code for an existing challenge. @throws OtpException */
    public function resend(string $ref): void
    {
        [$channel, $destination, $purpose, $code] = DB::transaction(function () use ($ref) {
            $c = DB::table('otp_challenges')->where('ref', $ref)->lockForUpdate()->first();
            if (! $c || $c->consumed_at || now()->greaterThan($c->expires_at)) {
                throw new OtpException('This code has expired. Please start again.', 'expired');
            }
            if ($c->sends >= self::MAX_SENDS) {
                throw new OtpException('Too many resends. Please start again later.', 'rate_limited');
            }
            if (now()->diffInSeconds($c->last_sent_at, true) < self::RESEND_SECONDS) {
                throw new OtpException('Please wait a few seconds before asking for a new code.', 'too_soon');
            }
            $destination = Crypt::decryptString($c->destination);
            $review = $this->reviewer->matches($c->channel, $destination, $c->purpose);
            if (! $review && $c->channel === 'sms') {
                self::spendSmsBudget($destination);
            }
            $code = $review ? (string) $this->reviewer->code() : $this->newCode();
            // The wrong-attempt count is kept: a new code does not give a new guessing budget.
            DB::table('otp_challenges')->where('id', $c->id)->update([
                'code_hash' => self::codeHash($ref, $code), 'sends' => $c->sends + 1,
                'last_sent_at' => now(), 'expires_at' => now()->addMinutes(self::TTL_MINUTES), 'updated_at' => now(),
            ]);

            return [$c->channel, $destination, $c->purpose, $code];
        });
        if (! $this->reviewer->matches($channel, $destination, $purpose)) {
            $this->deliver($channel, $destination, $code, $purpose);
        }
    }

    /**
     * Verifies and consumes the code. Returns the challenge (channel, destination, purpose, user_id).
     *
     * $beforeConsume runs only after the code proved correct, with the challenge; when it returns
     * an exception, that is thrown and the code is NOT consumed (for example "accept the terms
     * first"), so nothing about the account is revealed before the right code is entered.
     *
     * @param  (Closure(array{channel: string, destination: string, purpose: string, user_id: ?int, meta: array<string, mixed>}): ?Throwable)|null  $beforeConsume
     * @return array{channel: string, destination: string, purpose: string, user_id: ?int, meta: array<string, mixed>}
     *
     * @throws OtpException
     */
    public function verify(string $ref, string $code, string $expectedPurpose, ?Closure $beforeConsume = null): array
    {
        $code = preg_replace('/\D/', '', $code);

        // The transaction returns an outcome instead of throwing inside it, so a failed-attempt
        // increment is committed (throwing inside would roll the counter back).
        $out = DB::transaction(function () use ($ref, $code, $expectedPurpose, $beforeConsume) {
            $c = DB::table('otp_challenges')->where('ref', $ref)->lockForUpdate()->first();
            if (! $c || $c->purpose !== $expectedPurpose || $c->consumed_at || now()->greaterThan($c->expires_at)) {
                return ['error' => new OtpException('This code has expired or was already used. Please request a new one.', 'expired')];
            }
            if ($c->attempts >= self::MAX_ATTEMPTS) {
                return ['error' => new OtpException('Too many wrong attempts. Please request a new code.', 'locked')];
            }
            if (self::destinationLocked($c->destination_hash)) {
                return ['error' => new OtpException('Too many wrong codes were entered for this address. Please try again later.', 'locked')];
            }
            if (strlen($code) !== 6 || ! hash_equals($c->code_hash, self::codeHash($ref, $code))) {
                DB::table('otp_challenges')->where('id', $c->id)->increment('attempts');
                self::recordDestinationFailure($c->destination_hash);
                if ($c->destination_hash === self::destinationHash('email', PlayReviewer::EMAIL)) {
                    $this->reviewer->recordFailure();
                }
                $left = self::MAX_ATTEMPTS - $c->attempts - 1;

                return ['error' => new OtpException($left > 0 ? "That code is not correct. $left attempt(s) left." : 'Too many wrong attempts. Please request a new code.', 'invalid')];
            }
            $challenge = ['channel' => $c->channel, 'destination' => Crypt::decryptString($c->destination), 'purpose' => $c->purpose, 'user_id' => $c->user_id,
                'meta' => self::decodeMeta($c->meta ?? null)];
            if ($beforeConsume && ($stop = $beforeConsume($challenge))) {
                return ['error' => $stop];
            }
            DB::table('otp_challenges')->where('id', $c->id)->update(['consumed_at' => now(), 'updated_at' => now()]);

            return ['ok' => $challenge];
        });
        if (isset($out['error'])) {
            throw $out['error'];
        }

        return $out['ok'];
    }

    /** @return array<string, mixed> */
    public static function decodeMeta(?string $encrypted): array
    {
        if (! $encrypted) {
            return [];
        }
        try {
            $m = json_decode(Crypt::decryptString($encrypted), true);
        } catch (Throwable) {
            return [];
        }

        return is_array($m) ? $m : [];
    }

    /** Masked destination for display ("Code sent to 98******03"). */
    public function maskedDestination(string $ref): ?string
    {
        $c = DB::table('otp_challenges')->where('ref', $ref)->first();
        if (! $c) {
            return null;
        }
        $d = Crypt::decryptString($c->destination);
        if ($c->channel === 'email') {
            [$u, $dom] = explode('@', $d, 2) + [1 => ''];

            return mb_substr($u, 0, 2).str_repeat('•', max(2, mb_strlen($u) - 2)).'@'.$dom;
        }

        return substr($d, 0, 3).' '.str_repeat('•', max(0, strlen($d) - 5)).substr($d, -2);
    }

    public function secondsUntilResend(string $ref): int
    {
        $c = DB::table('otp_challenges')->where('ref', $ref)->first();

        return $c ? max(0, self::RESEND_SECONDS - (int) now()->diffInSeconds($c->last_sent_at, true)) : 0;
    }

    /** Whether wrong codes for this destination (across all its challenges) reached the hourly or daily cap. */
    public static function destinationLocked(string $destinationHash): bool
    {
        return (int) Cache::get('otp-fail:h:'.$destinationHash, 0) >= (int) config('otp.failed_per_destination_hour', 10)
            || (int) Cache::get('otp-fail:d:'.$destinationHash, 0) >= (int) config('otp.failed_per_destination_day', 20);
    }

    private static function recordDestinationFailure(string $destinationHash): void
    {
        Cache::add('otp-fail:h:'.$destinationHash, 0, now()->addHour());
        Cache::add('otp-fail:d:'.$destinationHash, 0, now()->addDay());
        $hour = (int) Cache::increment('otp-fail:h:'.$destinationHash);
        Cache::increment('otp-fail:d:'.$destinationHash);
        if ($hour === (int) config('otp.failed_per_destination_hour', 10)) {
            Log::warning('OTP: sign-in paused for a destination after repeated wrong codes.', ['destination_hash' => substr($destinationHash, 0, 12)]);
        }
    }

    /** Whether SMS codes may go to this number's country (config otp.sms_countries). */
    public static function smsCountryAllowed(string $e164): bool
    {
        $allowed = array_filter(array_map(fn ($c) => trim($c, " +\t"), explode(',', (string) config('otp.sms_countries', '*'))));
        if ($allowed === [] || in_array('*', $allowed, true)) {
            return true;
        }
        $digits = ltrim($e164, '+');
        foreach ($allowed as $code) {
            if ($code !== '' && str_starts_with($digits, $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts one SMS against the site-wide, international and per-prefix budgets, or refuses it.
     *
     * @throws OtpException
     */
    private static function spendSmsBudget(string $e164): void
    {
        if (! self::smsCountryAllowed($e164)) {
            throw new OtpException('We cannot send SMS codes to this country. Please get the code by email instead.', 'sms_unavailable');
        }
        $digits = ltrim($e164, '+');
        $buckets = [['otp-sms:h', now()->addHour(), (int) config('otp.sms_per_hour', 300)], ['otp-sms:d', now()->addDay(), (int) config('otp.sms_per_day', 2000)]];
        if (! str_starts_with($digits, '91')) {
            $buckets[] = ['otp-sms:intl:h', now()->addHour(), (int) config('otp.sms_international_per_hour', 40)];
            $buckets[] = ['otp-sms:cc:'.substr($digits, 0, 3).':h', now()->addHour(), (int) config('otp.sms_per_country_hour', 15)];
        }
        foreach ($buckets as [$key, , $limit]) {
            if ((int) Cache::get($key, 0) >= $limit) {
                Log::warning('OTP: SMS budget reached.', ['bucket' => $key]);

                throw new OtpException('We cannot send more SMS codes right now. Please get the code by email instead, or try again later.', 'rate_limited');
            }
        }
        foreach ($buckets as [$key, $ttl]) {
            Cache::add($key, 0, $ttl);
            Cache::increment($key);
        }
    }

    /** Old challenges (encrypted contact, IP, sign-in details) are deleted after 7 days. Scheduled daily. */
    public static function purgeOld(): int
    {
        return DB::table('otp_challenges')->where('created_at', '<', now()->subDays(7))->delete();
    }

    private function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** @throws OtpException */
    private function deliver(string $channel, string $destination, string $code, string $purpose): void
    {
        if ($channel === 'sms') {
            $r = $this->sms->sendOtp($destination, $code, self::TTL_MINUTES, $purpose);
            if (! $r->accepted) {
                report(new \RuntimeException('OTP SMS failed: '.$r->error));
                throw new OtpException('We could not send the SMS right now. Please try again shortly'.(app(ProviderConfig::class)->mailConfigured() ? ', or sign in with email instead.' : '.'), 'delivery_failed');
            }

            return;
        }
        $started = hrtime(true);
        try {
            Mail::to($destination)->send(new OtpMail($code, self::TTL_MINUTES));
            $this->log->record('email', (string) config('mail.default'), $purpose, $destination, true, null, null, $started);
        } catch (Throwable $e) {
            $this->log->record('email', (string) config('mail.default'), $purpose, $destination, false, null, mb_substr($e->getMessage(), 0, 200), $started);
            report($e);
            throw new OtpException('We could not send the email right now. Please try again shortly.', 'delivery_failed');
        }
    }
}
