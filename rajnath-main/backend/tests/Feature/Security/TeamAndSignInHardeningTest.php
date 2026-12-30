<?php

namespace Tests\Feature\Security;

use App\Domain\Blog\Blog;
use App\Domain\Identity\StaffInvitations;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** Team, invitation, sign-in, step-up, analytics and audit hardening (audit area D). */
class TeamAndSignInHardeningTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->syncRbac();
    }

    public function test_invitations_never_take_over_an_existing_account(): void
    {
        $owner = $this->makeStaff(['owner'], ['email' => 'boss@staff.test']);
        $admin = $this->makeStaff(['administrator']);

        $this->asStaff($admin)->post(route('admin.team.invite'), ['name' => 'X', 'email' => 'boss@staff.test', 'roles' => ['support']])
            ->assertSessionHasErrors(['email' => 'This email already has an account; use Manage.']);
        $this->assertSame(0, DB::table('staff_invitations')->count());

        // even an invitation created directly cannot overwrite the account's password or 2FA
        [, $token] = app(StaffInvitations::class)->create('boss@staff.test', 'X', ['support'], $owner);
        try {
            app(StaffInvitations::class)->accept($token, 'Taken-Over-2026!', 'NEWSECRETNEWSECRETNEWSECRET23456');
            $this->fail('An existing account was accepted.');
        } catch (ValidationException) {
        }
        $owner->refresh();
        $this->assertTrue(Hash::check('Correct-Horse-9!', $owner->password));
        $this->assertSame(['owner'], $owner->getRoleNames()->all());
    }

    public function test_add_staff_now_refuses_an_existing_customer_email(): void
    {
        $customer = new User(['name' => 'Asha', 'email' => 'asha@example.com']);
        $customer->save();
        $this->asStaff($this->makeStaff(['owner']))->post(route('admin.team.store'), ['name' => 'Asha', 'email' => 'asha@example.com', 'password' => 'Start-Here-2026!', 'roles' => ['support']])
            ->assertSessionHasErrors('email');
        $customer->refresh();
        $this->assertSame(User::KIND_CUSTOMER, $customer->kind);
        $this->assertNull($customer->password);
        $this->assertFalse($customer->roles()->exists());
    }

    public function test_roles_can_only_be_granted_within_the_actors_own_permissions(): void
    {
        $admin = $this->makeStaff(['administrator']);
        $colleague = $this->makeStaff(['support']);

        $this->asStaff($admin)->put(route('admin.team.roles', $admin), ['roles' => ['administrator', 'finance']])->assertSessionHasErrors('roles');
        $this->asStaff($admin)->put(route('admin.team.roles', $colleague), ['roles' => ['support', 'finance']])->assertForbidden();
        $this->asStaff($admin)->post(route('admin.team.invite'), ['name' => 'F', 'email' => 'f@staff.test', 'roles' => ['finance']])->assertForbidden();
        $this->asStaff($admin)->post(route('admin.team.store'), ['name' => 'F', 'email' => 'f@staff.test', 'password' => 'Start-Here-2026!', 'roles' => ['finance']])->assertForbidden();
        $this->assertSame(['administrator'], $admin->fresh()->getRoleNames()->all());
        $this->assertSame(['support'], $colleague->fresh()->getRoleNames()->all());

        $this->asStaff($admin)->put(route('admin.team.roles', $colleague), ['roles' => ['support', 'content_author']])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['support', 'content_author'], $colleague->fresh()->getRoleNames()->all());
    }

    public function test_saving_roles_keeps_roles_the_screen_does_not_manage(): void
    {
        $admin = $this->makeStaff(['administrator']);
        $astro = $this->makeStaff(['practitioner']);
        $fin = $this->makeStaff(['finance']);

        $this->asStaff($admin)->put(route('admin.team.roles', $astro), ['roles' => ['support']])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['practitioner', 'support'], $astro->fresh()->getRoleNames()->all());
        $this->asStaff($admin)->put(route('admin.team.roles', $fin), ['roles' => []])->assertSessionHasNoErrors();
        $this->assertSame(['finance'], $fin->fresh()->getRoleNames()->all());
    }

    public function test_resets_are_limited_force_a_new_password_revoke_access_and_notify(): void
    {
        $admin = $this->makeStaff(['administrator']);
        $fin = $this->makeStaff(['finance']);
        $support = $this->makeStaff(['support']);
        $support->createToken('device');
        DB::table('sessions')->insert(['id' => 'support-session', 'user_id' => $support->id, 'payload' => '', 'last_activity' => time()]);

        $this->asStaff($admin)->put(route('admin.team.password', $fin), ['password' => 'Take-Over-2026!'])->assertForbidden();
        $this->asStaff($admin)->put(route('admin.team.password', $support), ['disable_mfa' => 1])->assertForbidden();
        $this->assertTrue($support->fresh()->hasMfa());

        $this->asStaff($admin)->put(route('admin.team.password', $support), ['password' => 'Second-Try-2026!'])->assertSessionHasNoErrors();
        $support->refresh();
        $this->assertTrue(Hash::check('Second-Try-2026!', $support->password));
        $this->assertTrue($support->password_must_change);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $support->id)->count());
        $this->assertSame(0, $support->tokens()->count());
        $this->assertDatabaseHas('user_notifications', ['user_id' => $support->id, 'title' => 'Your team account was changed']);

        $this->asStaff($this->makeStaff(['owner']))->put(route('admin.team.password', $fin), ['disable_mfa' => 1])->assertSessionHasNoErrors();
        $this->assertFalse($fin->fresh()->hasMfa());
    }

    public function test_must_change_password_only_opens_my_account(): void
    {
        $u = $this->makeStaff(['administrator']);
        $u->forceFill(['password_must_change' => true])->save();
        $this->asStaff($u)->get(route('admin.team.index'))->assertRedirect(route('admin.account.show'));
        $this->asStaff($u)->get(route('admin.account.show'))->assertOk();
        $this->asStaff($u)->put(route('admin.account.password'), ['current_password' => 'Correct-Horse-9!', 'password' => 'My-Own-Secret-42!', 'password_confirmation' => 'My-Own-Secret-42!'])->assertSessionHasNoErrors();
        $this->asStaff($u->fresh())->get(route('admin.team.index'))->assertOk();
    }

    public function test_password_change_signs_out_other_sessions_and_tokens(): void
    {
        $u = $this->makeStaff(['support']);
        $u->createToken('device');
        DB::table('sessions')->insert(['id' => 'thief-session', 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
        $this->asStaff($u)->put(route('admin.account.password'), ['current_password' => 'Correct-Horse-9!', 'password' => 'My-Own-Secret-42!', 'password_confirmation' => 'My-Own-Secret-42!'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sessions', ['id' => 'thief-session']);
        $this->assertSame(0, $u->tokens()->count());
    }

    public function test_code_attempts_are_counted_per_person_across_new_sign_ins(): void
    {
        $this->makeStaff(['support'], ['email' => 'm@staff.test']);
        $statuses = [];
        for ($i = 0; $i < 7; $i++) {
            if ($i % 3 === 0) {
                $this->post('/staff/logout');
                $this->post('/staff/login', ['email' => 'm@staff.test', 'password' => 'Correct-Horse-9!'])->assertRedirect('/staff/mfa');
            }
            $statuses[] = $this->post('/staff/mfa', ['code' => '000000'])->status();
        }
        $this->assertSame(429, end($statuses));
    }

    public function test_step_up_needs_two_factor_and_sends_others_to_turn_it_on(): void
    {
        $owner = $this->makeStaff(['owner'], ['email' => 'nomfa@staff.test']);
        $owner->forceFill(['mfa_secret' => null, 'mfa_confirmed_at' => null])->save();

        // a password-only sign-in is not a step-up
        $this->post('/staff/login', ['email' => 'nomfa@staff.test', 'password' => 'Correct-Horse-9!'])->assertRedirect(route('admin.dashboard'));
        $this->put(route('admin.team.status', $this->makeStaff(['support'])), ['status' => 'suspended'])->assertRedirect(route('admin.account.show'));
        $this->post('/staff/step-up', ['password' => 'Correct-Horse-9!'])->assertRedirect(route('admin.account.show'));
        $this->get('/staff/step-up')->assertRedirect(route('admin.account.show'));
        $this->assertSame(0, (int) session('step_up_at'));
        $this->get(route('admin.account.show'))->assertOk()->assertSee('Turn on two-factor sign-in');
    }

    public function test_analytics_shows_names_only_with_customer_access(): void
    {
        $u = new User(['name' => 'Asha Verma', 'email' => 'asha@example.com']);
        $u->save();
        DB::table('analytics_events')->insert(['occurred_at' => now()->subHour(), 'type' => 'pageview', 'channel' => 'web', 'session' => 'session-0001', 'visitor' => 'visitor-1', 'user_id' => $u->id, 'path' => '/faq']);

        $publisher = $this->makeStaff(['content_publisher']);
        $this->asStaff($publisher)->get(route('admin.analytics.visits'))->assertOk()->assertDontSee('Asha Verma')->assertSee('Signed-in customer');
        $this->asStaff($publisher)->get(route('admin.analytics.visit', 'session-0001'))->assertOk()->assertDontSee('Asha Verma')->assertSee('Signed-in customer');
        $this->asStaff($publisher)->get(route('admin.analytics.tools'))->assertOk()->assertDontSee('Asha Verma');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'analytics.visit_viewed']);

        $admin = $this->makeStaff(['administrator']);
        $this->asStaff($admin)->get(route('admin.analytics.visit', 'session-0001'))->assertOk()->assertSee('Asha Verma');
        $this->assertDatabaseHas('audit_logs', ['action' => 'analytics.visit_viewed']);
    }

    public function test_audit_verification_detects_removed_newest_rows_and_user_agent_edits(): void
    {
        $audit = app(AuditLogger::class);
        foreach (range(1, 4) as $i) {
            $audit->record('x', null, ['n' => $i], actorLabel: 'test');
        }
        $this->assertTrue($audit->verify()['ok']);

        $lastId = DB::table('audit_logs')->max('id');
        DB::table('audit_logs')->where('id', $lastId)->update(['user_agent' => 'edited']);
        $this->assertSame($lastId, $audit->verify()['broken_at']);
        DB::table('audit_logs')->where('id', $lastId)->delete();
        $r = $audit->verify();
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['tail_missing']);
        $this->asStaff($this->makeStaff(['owner']))->get(route('admin.audit.verify'))->assertOk()->assertSee('The newest records were removed');
    }

    public function test_authors_cannot_change_a_live_article(): void
    {
        $ref = (string) Str::ulid();
        DB::table('posts')->insert(['ref' => $ref, 'slug' => 'live-post', 'category' => array_key_first(Blog::CATEGORIES), 'title' => 'Live', 'excerpt' => 'E', 'body' => 'Body',
            'tags' => '[]', 'services' => '[]', 'reading_minutes' => 1, 'status' => 'published', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $form = ['title' => 'Changed', 'category' => array_key_first(Blog::CATEGORIES), 'excerpt' => 'E', 'body' => 'Other text'];

        $this->asStaff($this->makeStaff(['content_author']))->post(route('admin.blog.update', $ref), $form)->assertSessionHasErrors('title');
        $this->assertSame('Live', DB::table('posts')->where('ref', $ref)->value('title'));
        $this->asStaff($this->makeStaff(['content_publisher']))->post(route('admin.blog.update', $ref), $form)->assertSessionHasNoErrors();
        $this->assertSame('Changed', DB::table('posts')->where('ref', $ref)->value('title'));
    }

    public function test_ai_helper_needs_a_writing_permission_and_announcement_links_stay_on_site(): void
    {
        $this->asStaff($this->makeStaff(['finance']))->postJson(route('admin.ai.assist'), ['action' => 'write', 'field' => 'body'])->assertForbidden();
        $this->asStaff($this->makeStaff(['owner']))->put(route('admin.website.update'), ['announce_link' => '//evil.example'])->assertSessionHasErrors('announce_link');
    }
}
