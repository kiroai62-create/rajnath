<?php

namespace Tests\Feature\Accounts;

use App\Domain\Identity\CustomerAuth;
use App\Domain\Identity\Otp\OtpException;
use App\Domain\Identity\Otp\OtpService;
use App\Domain\Messaging\Sms\SmsManager;
use App\Domain\Messaging\Sms\SmsResult;
use App\Mail\OtpMail;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Audit E-01/F-H1 (unverified contact takeover), F-M1/E-12 (no account enumeration), F-M2 (guess budget),
 * F-M3 (SMS budgets), E-08 (remember-me), F-M4 (push tokens) and F-L7 (contact change signs out).
 */
class SignInHardeningTest extends TestCase
{
    use RefreshDatabase;

    private ?string $smsCode = null;

    private int $smsSent = 0;

    private function enableSms(): void
    {
        $s = app(SettingsRepository::class);
        $s->set('sms.driver', 'fast2sms');
        $s->set('sms.fast2sms.route', 'otp');
        $s->set('sms.fast2sms.api_key', 'k', secret: true);
        Http::fake(function ($req) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $this->smsCode = $q['variables_values'] ?? null;
            $this->smsSent++;

            return Http::response(['return' => true, 'request_id' => 'r']);
        });
    }

    private function emailCode(): string
    {
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    private function signOut(): void
    {
        auth()->logout();
        session()->flush();
        $this->app['auth']->forgetGuards();
    }

    public function test_contact_typed_on_someone_elses_sign_in_never_leads_into_that_account(): void
    {
        Mail::fake();
        $this->enableSms();
        // The attacker signs in by SMS with their own phone and types the victim's email as the "other" contact.
        $this->post('/account/sign-in', ['phone' => '9835258203', 'email' => 'victim@example.com', 'method' => 'sms'])->assertRedirect('/account/verify');
        $this->post('/account/verify', ['code' => $this->smsCode, 'terms' => '1'])->assertRedirect();
        $attacker = User::where('phone_e164', '+919835258203')->firstOrFail();
        $this->assertSame('victim@example.com', $attacker->email);
        $this->assertNull($attacker->email_verified_at);
        $this->assertNull(app(CustomerAuth::class)->findByContact('email', 'victim@example.com'));
        $this->signOut();

        // The victim later signs up with an email code: a new account of their own, and the attacker loses the copy.
        $this->post('/account/sign-in', ['phone' => '9123456780', 'email' => 'victim@example.com', 'method' => 'email'])->assertRedirect('/account/verify');
        $this->post('/account/verify', ['code' => $this->emailCode(), 'name' => 'Victim', 'terms' => '1'])->assertRedirect();
        $victim = User::where('email', 'victim@example.com')->firstOrFail();
        $this->assertNotSame($attacker->id, $victim->id);
        $this->assertAuthenticatedAs($victim);
        $this->assertNotNull($victim->email_verified_at);
        $this->assertNull($attacker->fresh()->email);
    }

    public function test_mirror_case_unverified_phone_and_the_app_sign_in(): void
    {
        Mail::fake();
        // Without SMS the code goes by email and the typed phone is only saved for updates.
        $this->postJson('/api/v1/auth/otp/start', ['phone' => '9835258203', 'email' => 'attacker@example.com', 'method' => 'email'])->assertCreated();
        $challenge = DB::table('otp_challenges')->latest('id')->value('ref');
        $this->postJson('/api/v1/auth/otp/verify', ['challenge' => $challenge, 'code' => $this->emailCode(), 'device_name' => 'A', 'platform' => 'android', 'accept_terms' => true])->assertCreated();
        $attacker = User::where('email', 'attacker@example.com')->firstOrFail();
        $this->assertSame('+919835258203', $attacker->phone_e164);

        $this->enableSms();
        $this->postJson('/api/v1/auth/otp/start', ['phone' => '9835258203', 'method' => 'sms'])->assertCreated()->assertJsonPath('channel', 'sms');
        $challenge = DB::table('otp_challenges')->latest('id')->value('ref');
        $this->postJson('/api/v1/auth/otp/verify', ['challenge' => $challenge, 'code' => $this->smsCode, 'device_name' => 'B', 'platform' => 'android', 'accept_terms' => true])
            ->assertCreated()->assertJsonPath('created', true);
        $this->assertNull($attacker->fresh()->phone_e164);
        $this->assertNotNull(User::where('phone_e164', '+919835258203')->value('phone_verified_at'));
    }

    public function test_delete_account_page_ignores_unverified_contacts(): void
    {
        $u = new User(['name' => 'A', 'email' => 'a@example.com', 'phone_e164' => '+919835258203']);
        $u->email_verified_at = now();
        $u->save();
        $this->enableSms();
        $this->post('/delete-account', ['identifier' => '9835258203']);
        $this->assertNotNull($this->smsCode);
        $this->post('/delete-account/confirm', ['code' => (string) $this->smsCode, 'confirm' => 'DELETE'])
            ->assertSessionHas('status', fn ($m) => str_contains((string) $m, 'There is no customer account'));
        $this->assertSame('active', $u->fresh()->status);
        $this->assertSame('a@example.com', $u->fresh()->email);
    }

    public function test_start_never_reveals_whether_an_account_exists_and_terms_are_checked_after_the_code(): void
    {
        Mail::fake();
        $old = new User(['name' => 'Old', 'email' => 'old@example.com']);
        $old->email_verified_at = now();
        $old->save();
        $this->postJson('/api/v1/auth/otp/start', ['identifier' => 'old@example.com'])->assertCreated()->assertJsonPath('is_new_account', true);
        Mail::fake();
        $this->postJson('/api/v1/auth/otp/start', ['identifier' => 'new@example.com'])->assertCreated()->assertJsonPath('is_new_account', true);
        $ref = DB::table('otp_challenges')->latest('id')->value('ref');
        $code = $this->emailCode();
        $verify = fn (array $extra) => $this->postJson('/api/v1/auth/otp/verify', ['challenge' => $ref, 'device_name' => 'P', 'platform' => 'android'] + $extra);

        // A wrong code says "wrong code" whether or not the address has an account.
        $verify(['code' => $code === '000000' ? '111111' : '000000'])->assertStatus(422)->assertJsonPath('error.code', 'invalid');
        // The right code without the terms asks for the terms and does not use the code up.
        $verify(['code' => $code])->assertStatus(422)->assertJsonValidationErrors('terms');
        $verify(['code' => $code, 'accept_terms' => true])->assertCreated();
    }

    public function test_resend_keeps_the_wrong_code_count_and_wrong_codes_lock_the_destination(): void
    {
        Mail::fake();
        $otp = app(OtpService::class);
        $ref = $otp->issue('email', 'guess@example.com', 'login', '1.1.1.1');
        $wrong = fn () => rescue(fn () => $otp->verify($ref, '000000', 'login'), null, false);
        for ($i = 0; $i < 4; $i++) {
            $wrong();
        }
        $this->travel(31)->seconds();
        $otp->resend($ref);
        $this->assertSame(4, (int) DB::table('otp_challenges')->where('ref', $ref)->value('attempts'));
        $wrong();
        try {
            $otp->verify($ref, $this->emailCode(), 'login');
            $this->fail('a resend gave a new guessing budget');
        } catch (OtpException $e) {
            $this->assertSame('locked', $e->reason);
        }

        // Across challenges: 10 wrong codes an hour for one address pause sign-in to it.
        for ($c = 0; $c < 2; $c++) {
            $r = $otp->issue('email', 'guess@example.com', 'login', '2.2.2.'.$c);
            for ($i = 0; $i < 5; $i++) {
                rescue(fn () => $otp->verify($r, '000000', 'login'), null, false);
            }
        }
        Mail::fake();
        $fresh = $otp->issue('email', 'guess@example.com', 'login', '3.3.3.3');
        try {
            $otp->verify($fresh, $this->emailCode(), 'login');
            $this->fail('destination not locked');
        } catch (OtpException $e) {
            $this->assertSame('locked', $e->reason);
        }
    }

    public function test_sms_codes_have_country_and_site_wide_budgets(): void
    {
        $this->mock(SmsManager::class, function ($m) {
            $m->shouldReceive('sendOtp')->andReturnUsing(function () {
                $this->smsSent++;

                return new SmsResult(true, 'test', 'm1');
            });
        });
        config(['otp.sms_per_country_hour' => 2]);
        $otp = app(OtpService::class);
        $otp->issue('sms', '+447700900001', 'login', '1.1.1.1');
        $otp->issue('sms', '+447700900002', 'login', '1.1.1.2');
        try {
            $otp->issue('sms', '+447700900003', 'login', '1.1.1.3');
            $this->fail('per-country budget not applied');
        } catch (OtpException $e) {
            $this->assertSame('rate_limited', $e->reason);
        }
        $this->assertSame(2, $this->smsSent);
        $otp->issue('sms', '+919835258203', 'login', '1.1.1.4');   // India has only the site-wide budget

        config(['otp.sms_per_hour' => 3]);
        try {
            $otp->issue('sms', '+919123456780', 'login', '1.1.1.5');
            $this->fail('site-wide budget not applied');
        } catch (OtpException $e) {
            $this->assertSame('rate_limited', $e->reason);
        }
        $this->assertSame(3, $this->smsSent);
    }

    public function test_countries_outside_the_sms_allow_list_get_the_code_by_email(): void
    {
        Mail::fake();
        $this->enableSms();
        $this->assertTrue(CustomerAuth::smsAvailable('+919835258203'));
        config(['otp.sms_countries' => '44,1']);
        $this->assertFalse(CustomerAuth::smsAvailable('+919835258203'));
        $r = app(CustomerAuth::class)->startWithPhone('9835258203', 'in@example.com', false, 'sms', '9.9.9.9');
        $this->assertSame('email', $r['channel']);
        $this->assertSame(0, $this->smsSent);
    }

    public function test_sign_out_everywhere_ends_remember_me_logins(): void
    {
        $u = new User(['name' => 'R', 'email' => 'r@example.com']);
        $u->email_verified_at = now();
        $u->save();
        $u->setRememberToken('old-remember-token');
        $u->save();
        $this->actingAs($u)->post('/account/devices/sign-out-others')->assertRedirect();
        $fresh = $u->fresh();
        $this->assertNotSame('old-remember-token', $fresh->getRememberToken());
        $this->assertNull(auth()->guard('web')->getProvider()->retrieveByToken($u->id, 'old-remember-token'));
        $this->assertAuthenticatedAs($u);

        // The app's "sign out other devices" also ends browser remember-me logins.
        $before = $fresh->getRememberToken();
        $token = $u->createToken('Phone', ['customer'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/me/sign-out-others')->assertOk();
        $this->assertNotSame($before, $u->fresh()->getRememberToken());
    }

    public function test_push_tokens_go_with_the_sign_in_that_registered_them(): void
    {
        $u = new User(['name' => 'P', 'email' => 'p@example.com']);
        $u->email_verified_at = now();
        $u->save();
        $phones = [];
        foreach (['one', 'two', 'three'] as $name) {
            $plain = $u->createToken($name, ['customer'])->plainTextToken;
            $this->app['auth']->forgetGuards();
            $this->withToken($plain)->postJson('/api/v1/push-tokens', ['token' => str_repeat($name, 10).'-fcm-token'])->assertNoContent();
            $phones[$name] = $plain;
        }
        $this->assertSame(3, DB::table('push_tokens')->whereNotNull('access_token_id')->count());

        // Logout removes that phone's push token only.
        $this->app['auth']->forgetGuards();
        $this->withToken($phones['one'])->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertSame(2, DB::table('push_tokens')->where('user_id', $u->id)->count());

        // Signing out the others from phone "two" leaves only its own push token.
        $this->app['auth']->forgetGuards();
        $this->withToken($phones['two'])->postJson('/api/v1/me/sign-out-others')->assertOk();
        $this->assertSame([str_repeat('two', 10).'-fcm-token'], DB::table('push_tokens')->where('user_id', $u->id)->pluck('token')->all());

        // Suspension deletes the sign-ins; their push tokens go with them.
        $u->tokens()->delete();
        $this->assertSame(0, DB::table('push_tokens')->where('user_id', $u->id)->count());
    }

    public function test_device_revoke_removes_its_push_token_and_contact_change_signs_out_other_devices(): void
    {
        Mail::fake();
        $u = new User(['name' => 'C', 'email' => 'c@example.com']);
        $u->email_verified_at = now();
        $u->save();
        $other = $u->createToken('Old phone', ['customer']);
        $this->withToken($other->plainTextToken)->postJson('/api/v1/push-tokens', ['token' => str_repeat('x', 30)])->assertNoContent();
        $this->app['auth']->forgetGuards();
        $mine = $u->createToken('New phone', ['customer'])->plainTextToken;
        $this->withToken($mine)->deleteJson('/api/v1/me/devices/'.$other->accessToken->id)->assertNoContent();
        $this->assertSame(0, DB::table('push_tokens')->count());

        $third = $u->createToken('Tablet', ['customer']);
        $this->app['auth']->forgetGuards();
        $this->withToken($mine)->postJson('/api/v1/me/contact', ['contact' => 'c2@example.com'])->assertOk();
        $challenge = DB::table('otp_challenges')->latest('id')->value('ref');
        $this->withToken($mine)->postJson('/api/v1/me/contact/confirm', ['challenge' => $challenge, 'code' => $this->emailCode()])->assertOk();
        $this->assertSame('c2@example.com', $u->fresh()->email);
        $this->assertNull(DB::table('personal_access_tokens')->find($third->accessToken->id));
        $this->assertSame(1, $u->tokens()->count());
    }
}
