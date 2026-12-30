<?php

namespace Tests\Feature\Messaging;

use App\Domain\WhatsApp\WhatsAppConfig;
use App\Http\Controllers\Admin\HealthController;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** Broadcast channels and idempotency, LiveKit SSRF guard, calling token caches, WhatsApp Cloud set-up, inbox audit, queue health, settings views. */
class CommsAdminHardeningTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    private User $owner;

    private SettingsRepository $s;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->syncRbac();
        Mail::fake();
        $this->owner = $this->makeStaff(['owner']);
        $this->s = app(SettingsRepository::class);
    }

    private function customer(string $email, string $status = User::STATUS_ACTIVE): User
    {
        $u = new User(['name' => 'C '.$email, 'email' => $email]);
        $u->kind = User::KIND_CUSTOMER;
        $u->status = $status;
        $u->save();

        return $u;
    }

    private function broadcast(array $over = [])
    {
        return $this->asStaff($this->owner)->post(route('admin.broadcast.send'), $over + ['title' => 'Diwali', 'body' => 'Book now', 'kind' => 'general', 'confirm' => '1',
            'channels' => ['email'], 'nonce' => str_repeat('n', 32)]);
    }

    public function test_broadcast_with_no_channel_ticked_is_refused_instead_of_sent_everywhere(): void
    {
        $this->customer('a@x.test');
        $this->broadcast(['channels' => null])->assertSessionHasErrors('channels');
        $this->broadcast(['channels' => []])->assertSessionHasErrors('channels');
        $this->assertSame(0, DB::table('user_notifications')->count());

        $this->broadcast(['channels' => ['email']])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('user_notifications')->count());
    }

    public function test_broadcast_submitted_twice_with_the_same_form_is_sent_once(): void
    {
        $this->customer('a@x.test');
        $this->customer('b@x.test');
        $this->broadcast()->assertSessionHasNoErrors();
        $this->broadcast()->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, 'already sent'));
        $this->assertSame(2, DB::table('user_notifications')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'broadcast.sent')->count());

        $this->broadcast(['nonce' => str_repeat('m', 32)])->assertSessionHasNoErrors();
        $this->assertSame(4, DB::table('user_notifications')->count(), 'a new form is a new broadcast');
        $this->broadcast(['nonce' => null])->assertSessionHasErrors('nonce');
    }

    public function test_broadcast_rejects_protocol_relative_links_and_suspended_single_customers(): void
    {
        $this->customer('s@x.test', User::STATUS_SUSPENDED);
        $this->broadcast(['link' => '//evil.example/x'])->assertSessionHasErrors('link');
        $this->broadcast(['link' => '/\\evil.example'])->assertSessionHasErrors('link');
        $this->broadcast(['audience' => 'one', 'customer' => 's@x.test'])->assertSessionHasErrors('customer');
        $this->assertSame(0, DB::table('user_notifications')->count());
        $this->asStaff($this->owner)->put(route('admin.app.update'), ['announce_link' => '//evil.example'])->assertSessionHasErrors('announce_link');
    }

    private function saveCalling(array $over)
    {
        return $this->asStaff($this->owner)->put(route('admin.calling.update'), $over + ['default' => 'manual']);
    }

    public function test_livekit_private_hosts_are_refused_and_the_test_does_not_follow_redirects_or_leak_errors(): void
    {
        foreach (['wss://127.0.0.1', 'wss://10.0.0.5:7880', 'wss://169.254.169.254'] as $url) {
            $this->saveCalling(['livekit_url' => $url])->assertSessionHasErrors('livekit_url');
        }

        $this->s->set('calling.livekit.url', 'wss://192.168.1.9', group: 'calling');
        $this->s->set('calling.livekit.key', 'APIkey', group: 'calling');
        $this->s->set('calling.livekit.secret', str_repeat('s', 32), secret: true, group: 'calling');
        Http::fake(['*' => Http::sequence()->push('', 302, ['Location' => 'http://10.0.0.1/'])->pushFailedConnection('cURL error 7: Failed to connect to 10.1.2.3 port 6379')]);
        $this->asStaff($this->owner)->post(route('admin.calling.test'), ['provider' => 'livekit'])->assertSessionHasErrors('provider');
        Http::assertNothingSent();

        $this->saveCalling(['livekit_url' => 'wss://8.8.8.8', 'livekit_key' => 'APIkey'])->assertSessionHasNoErrors();
        $this->asStaff($this->owner)->post(route('admin.calling.test'), ['provider' => 'livekit'])->assertSessionHasErrors(['provider' => 'LiveKit answered 302. Check the URL, API key and secret.']);
        Http::assertSentCount(1);

        $this->asStaff($this->owner)->post(route('admin.calling.test'), ['provider' => 'livekit'])->assertSessionHasErrors(['provider' => 'Could not reach the LiveKit server. Check the URL.']);
    }

    public function test_changed_zoom_secret_is_used_at_once_and_changed_google_client_drops_the_old_connection(): void
    {
        Http::fake(['zoom.us/oauth/token' => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('zid:good-secret'))
            ? Http::response(['access_token' => 'T']) : Http::response(['reason' => 'Invalid client'], 401)]);
        $this->saveCalling(['zoom_account_id' => 'acc', 'zoom_client_id' => 'zid', 'zoom_client_secret' => 'good-secret'])->assertSessionHasNoErrors();
        $this->asStaff($this->owner)->post(route('admin.calling.test'), ['provider' => 'zoom'])->assertSessionHasNoErrors();
        $this->saveCalling(['zoom_account_id' => 'acc', 'zoom_client_id' => 'zid', 'zoom_client_secret' => 'wrong-secret'])->assertSessionHasNoErrors();
        $this->asStaff($this->owner)->post(route('admin.calling.test'), ['provider' => 'zoom'])->assertSessionHasErrors('provider');

        $this->s->set('calling.google.refresh_token', 'R', secret: true, group: 'calling');
        $this->saveCalling(['google_client_id' => 'one.apps.googleusercontent.com', 'google_client_secret' => 'gs'])->assertSessionHasNoErrors();
        $this->assertSame('', $this->s->get('calling.google.refresh_token'));
        $this->s->set('calling.google.refresh_token', 'R2', secret: true, group: 'calling');
        $this->saveCalling(['google_client_id' => 'one.apps.googleusercontent.com'])->assertSessionHasNoErrors();
        $this->assertSame('R2', $this->s->get('calling.google.refresh_token'), 'unchanged client keeps the connection');
    }

    public function test_whatsapp_cloud_mode_needs_token_and_app_secret(): void
    {
        $save = fn (array $d) => $this->asStaff($this->owner)->put(route('admin.whatsapp.save'), $d + ['mode' => 'cloud', 'phone_number_id' => '1234567890']);
        $save(['token' => 'EAAG-token'])->assertSessionHasErrors('app_secret')->assertSessionMissing('_old_input.token');
        $save(['app_secret' => 'sec'])->assertSessionHasErrors('token');
        $this->assertSame('off', app(WhatsAppConfig::class)->mode());

        $save(['token' => 'EAAG-token', 'app_secret' => 'sec'])->assertSessionHasNoErrors();
        $this->assertTrue(app(WhatsAppConfig::class)->available());
        $save([])->assertSessionHasNoErrors();

        $this->assertNull(app(WhatsAppConfig::class)->inboundWarning());

        // An install that never saved the App secret keeps sending (only incoming messages need it) and is warned.
        DB::table('settings')->where('key', 'whatsapp.cloud.app_secret')->delete();
        Cache::flush();
        $this->assertTrue(app(WhatsAppConfig::class)->available(), 'outbound messages still work without the App secret');
        $this->assertFalse(app(WhatsAppConfig::class)->cloudInboundReady());
        $this->assertStringContainsString('App secret', (string) app(WhatsAppConfig::class)->inboundWarning());
    }

    public function test_inbox_reloads_audit_once_and_a_failed_reply_keeps_needs_person(): void
    {
        $id = DB::table('whatsapp_contacts')->insertGetId(['phone_e164' => '+919876543210', 'needs_person' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1, 2, 3] as $i) {
            $this->asStaff($this->owner)->get(route('admin.whatsapp.inbox.show', $id))->assertOk();
        }
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'whatsapp.conversation_viewed')->count());

        $this->asStaff($this->owner)->post(route('admin.whatsapp.inbox.reply', $id), ['text' => 'Hello'])->assertSessionHasErrors('text');
        $this->assertTrue((bool) DB::table('whatsapp_contacts')->where('id', $id)->value('needs_person'));
    }

    public function test_queue_health_uses_the_configured_connection_and_a_worker_heartbeat(): void
    {
        config(['queue.default' => 'database']);
        $check = fn () => collect($this->asStaff($this->owner)->get(route('admin.health'))->assertOk()->viewData('checks'))->firstWhere('name', 'Queue');

        $this->assertSame('warn', $check()['state'], 'first visit sends a test job');
        $this->assertSame(1, DB::table('jobs')->count());

        Cache::forever(HealthController::QUEUE_PROBE, now()->subMinutes(10)->timestamp);
        $this->assertSame('fail', $check()['state']);
        $this->assertStringContainsString('queue worker', $check()['detail']);

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);
        $this->assertNotNull(Cache::get(HealthController::QUEUE_HEARTBEAT));
        $this->assertSame('ok', $check()['state']);
    }

    public function test_settings_and_google_pages_get_no_secrets_and_staff_alerts_can_be_set(): void
    {
        $this->s->set('mail.password', 'smtp-pass', secret: true, group: 'mail');
        $this->s->set('whatsapp.cloud.app_secret', 'wa-secret', secret: true, group: 'whatsapp');
        $noSecrets = fn (array $v) => ! array_key_exists('mail.password', $v) && ! array_key_exists('whatsapp.cloud.app_secret', $v);
        $this->asStaff($this->owner)->get(route('admin.settings.edit'))->assertOk()->assertViewHas('values', $noSecrets)->assertSee('name="staff_alerts"', false);
        $this->asStaff($this->owner)->get(route('admin.google.edit'))->assertOk()->assertViewHas('v', $noSecrets);

        $payload = ['brand__name' => 'B', 'brand__practitioner_name' => 'P', 'source__repository_url' => 'https://example.com/src', 'notify__staff_email' => 'team@x.test', 'staff_alerts' => '0'];
        $this->asStaff($this->owner)->put(route('admin.settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame('team@x.test', $this->s->get('notify.staff_email'));
        $this->assertFalse($this->s->get('notify.staff_alerts'));
    }
}
