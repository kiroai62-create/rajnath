<?php

namespace Tests\Feature\Ops;

use App\Domain\Identity\StaffInvitations;
use App\Domain\WhatsApp\WhatsAppConfig;
use App\Jobs\DeliverNotification;
use App\Jobs\ScanSitePages;
use App\Models\Offering;
use App\Models\User;
use App\Support\Business;
use App\Support\Net\SafeHost;
use App\Support\Pdf\Pdf;
use App\Support\Settings\SettingsRepository;
use App\Support\Uploads\SafeImage;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/**
 * Smaller hardening from audits I and J: links built by queue workers, notification channels recorded one by one,
 * photo size within memory, secrets never cached in clear text, pinned provider addresses, seeders that respect
 * owner edits, tool PDF contact details, and invitations that never turn a customer account into staff.
 */
class AuditIJHardeningTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    public function test_scanning_the_site_leaves_links_and_language_of_the_worker_untouched(): void
    {
        Queue::fake();
        config(['app.url' => 'https://www.arj.example']);
        $locale = app()->getLocale();
        (new ScanSitePages(['hi'], 2))->handle();
        $this->assertStringStartsWith('https://www.arj.example/', route('services.index'));
        $this->assertStringStartsWith('https://www.arj.example/', url('/account'));
        $this->assertSame($locale, app()->getLocale());
    }

    public function test_each_notification_channel_is_recorded_as_soon_as_it_was_tried(): void
    {
        Mail::fake();
        $u = User::factory()->create(['email' => 'asha@example.com']);
        $id = DB::table('user_notifications')->insertGetId(['user_id' => $u->id, 'kind' => 'report', 'title' => 'Ready', 'body' => 'Your report is ready.', 'created_at' => now(), 'updated_at' => now()]);
        $this->mock(WhatsAppConfig::class, fn (MockInterface $m) => $m->shouldReceive('mode')->andThrow(new RuntimeException('worker killed here')));
        try {
            app()->call([new DeliverNotification($id), 'handle']);
            $this->fail('The simulated crash did not happen.');
        } catch (RuntimeException) {
        }
        $channels = json_decode((string) DB::table('user_notifications')->find($id)->channels, true);
        $this->assertSame('sent', $channels['email'], 'the email was recorded before the crash');
        $this->assertArrayHasKey('push', $channels);
        $this->assertSame(120, (new DeliverNotification($id))->timeout);
    }

    public function test_photos_that_would_not_fit_in_memory_are_refused_before_decoding(): void
    {
        $old = ini_get('memory_limit');
        ini_set('memory_limit', '256M');
        try {
            $max = SafeImage::maxPixels();
            $this->assertLessThan(40_000_000, $max, '256 MB cannot hold a 40-megapixel bitmap next to everything else');
            $this->assertGreaterThan(4_000_000, $max);
        } finally {
            ini_set('memory_limit', (string) $old);
        }
    }

    public function test_the_shared_settings_cache_never_holds_secrets_in_clear_text(): void
    {
        $s = app(SettingsRepository::class);
        $s->set('ai.groq.key', 'gsk_super_secret_value_123', secret: true);
        $s->set('site.name_hint', 'plain');
        $this->assertSame('gsk_super_secret_value_123', $s->get('ai.groq.key'));
        $this->assertSame('plain', $s->get('site.name_hint'));
        $cached = serialize(Cache::get('arj.settings.v2'));
        $this->assertStringNotContainsString('gsk_super_secret_value_123', $cached);
        $this->assertStringContainsString('plain', $cached);
    }

    public function test_custom_ai_addresses_are_pinned_to_the_approved_ip(): void
    {
        $this->assertSame([null, '93.184.216.34'], SafeHost::vet('ai.example.com', fn () => ['93.184.216.34']));
        [$err, $ip] = SafeHost::vet('rebind.example.com', fn () => ['169.254.169.254']);
        $this->assertNotNull($err);
        $this->assertNull($ip);
    }

    public function test_deploy_seeding_never_brings_back_variants_the_owner_renamed_or_removed(): void
    {
        $this->seed(CatalogueSeeder::class);
        $o = Offering::where('slug', 'team-astrologer-consultation')->firstOrFail();
        $this->assertNotEmpty(app(SettingsRepository::class)->get(CatalogueSeeder::SEEDED_VARIANTS)[(string) $o->id] ?? null);
        $count = $o->variants()->count();
        $o->variants()->where('name', 'Chat — 30 min')->update(['name' => 'Chat with an astrologer']);
        $o->variants()->where('name', 'Audio — 1 hour')->delete();

        $this->seed(CatalogueSeeder::class);
        $this->assertSame($count - 1, $o->variants()->count(), 'nothing is added back');
        $this->assertFalse($o->variants()->where('name', 'Chat — 30 min')->exists());

        // A database seeded before the flag existed gets missing variants switched off, never live without a price.
        $seeded = app(SettingsRepository::class)->get(CatalogueSeeder::SEEDED_VARIANTS);
        unset($seeded[(string) $o->id]);
        app(SettingsRepository::class)->set(CatalogueSeeder::SEEDED_VARIANTS, $seeded);
        $this->seed(CatalogueSeeder::class);
        $back = $o->variants()->where('name', 'Chat — 30 min')->first();
        $this->assertNotNull($back);
        $this->assertFalse((bool) $back->active);
    }

    public function test_tool_pdf_prints_contact_details_once_and_only_when_asked(): void
    {
        $this->syncRbac();
        $this->mock(Pdf::class, fn (MockInterface $m) => $m->shouldReceive('render')->andReturnUsing(fn (string $html) => '%PDF-1.4 '.$html));
        $phone = e((string) app(Business::class)->phone());
        $this->assertNotSame('', $phone);
        $owner = $this->makeStaff(['owner']);
        $template = fn (string $contact) => $this->asStaff($owner)->put(route('admin.pdf-templates.update', 'numerology'), ['enabled' => '1', 'accent' => '#7a1f2b', 'paper' => 'A4', 'show_cta' => '0', 'show_contact' => $contact])->assertRedirect();
        $res = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'])
            ->post(route('tools.compute', 'numerology'), ['name' => 'Ravi Kumar', 'birth_date' => '1990-05-14'])->assertOk();
        $this->assertIsString($res->viewData('pdfUrl'));

        $template('0');
        $this->assertSame(0, substr_count($this->get($res->viewData('pdfUrl'))->assertOk()->getContent(), $phone), 'hidden means hidden');
        $template('1');
        $this->assertSame(1, substr_count($this->get($res->viewData('pdfUrl'))->assertOk()->getContent(), $phone), 'printed once, in the footer');
    }

    public function test_invitations_never_turn_a_customer_account_into_staff(): void
    {
        $this->syncRbac();
        $customer = new User(['name' => 'Asha', 'email' => 'asha@example.com']);
        $customer->save();
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->post(route('admin.team.invite'), ['name' => 'Asha', 'email' => 'asha@example.com', 'roles' => ['support']])->assertSessionHasErrors('email');

        [, $token] = app(StaffInvitations::class)->create('asha@example.com', 'Asha', ['support'], $owner);
        try {
            app(StaffInvitations::class)->accept($token, 'Start-Here-2026!', 'NEWSECRETNEWSECRETNEWSECRET23456');
            $this->fail('A customer account was adopted.');
        } catch (ValidationException) {
        }
        $customer->refresh();
        $this->assertSame(User::KIND_CUSTOMER, $customer->kind);
        $this->assertNull($customer->password);
        $this->assertFalse($customer->roles()->exists());

        $this->assertSame(1, Artisan::call('arj:bootstrap-owner', ['email' => 'asha@example.com', 'name' => 'Asha', '--force-additional' => true]));
        $this->assertSame(1, DB::table('staff_invitations')->count(), 'no owner link for an existing account');
    }

    public function test_new_email_invitation_still_creates_a_fresh_staff_account(): void
    {
        $this->syncRbac();
        $owner = $this->makeStaff(['owner']);
        [, $token] = app(StaffInvitations::class)->create('new.person@staff.test', 'New Person', ['support'], $owner);
        $u = app(StaffInvitations::class)->accept($token, 'Start-Here-2026!', 'NEWSECRETNEWSECRETNEWSECRET23456');
        $this->assertSame(User::KIND_STAFF, $u->kind);
        $this->assertSame(['support'], $u->getRoleNames()->all());
        $this->assertSame('New Person', $u->name);
        $this->assertNotEmpty(Str::of($u->email)->toString());
    }
}
