<?php

namespace Tests\Feature\Ops;

use App\Domain\Assistant\AiProviders;
use App\Domain\Notify\StaffAlerts;
use App\Domain\Palmistry\PalmDrafter;
use App\Domain\Reports\ReportDrafter;
use App\Domain\Reports\ReportJobs;
use App\Jobs\DraftPalmWithAi;
use App\Jobs\DraftReportWithAi;
use App\Jobs\WriteAiRashifal;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/**
 * Background AI drafts of reports and palm readings: their own "ai" queue, one at a time per report, a busy marker
 * only the owning run clears, a recorded failure when the worker kills a job, a deadline well before the timeout,
 * partial drafts flagged, and never an overwrite of text staff saved while the AI was writing.
 */
class AiDraftSafetyTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->syncRbac();
        $s = app(SettingsRepository::class);
        $s->set('ai.enabled', true);
        $s->set('ai.order', 'groq');
        $s->set('ai.groq.enabled', true);
        $s->set('ai.groq.key', 'k-groq', secret: true);
    }

    private function ok(string $content): PromiseInterface
    {
        return Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20]]);
    }

    private function reportJob(array $extra = []): object
    {
        $u = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => 'paid', 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(8), 'paid_at' => now(),
            'snapshot' => json_encode(['offering' => ['slug' => 'career-report', 'title' => 'Career Report', 'family' => 'report'], 'variant' => ['name' => 'PDF']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('report_jobs')->insert($extra + ['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $orderId, 'offering_slug' => 'career-report', 'status' => 'in_preparation',
            'chart' => json_encode(['charts' => []]), 'subjects' => json_encode([['name' => 'Ravi', 'birth_date' => '1990-05-14', 'birth_time' => '10:30', 'place' => ['label' => 'Patna, Bihar, India']]]),
            'language' => 'en', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('report_jobs')->where('order_id', $orderId)->first();
    }

    private function palmReading(): object
    {
        $u = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => 'paid', 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(8), 'paid_at' => now(),
            'snapshot' => json_encode(['offering' => ['slug' => 'palmistry', 'title' => 'Palmistry', 'family' => 'report'], 'variant' => ['name' => 'PDF']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('palm_readings')->insert(['ref' => $ref = (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $orderId, 'status' => 'submitted', 'left_photo' => 'palm/l.jpg', 'right_photo' => 'palm/r.jpg',
            'report_language' => 'en', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('palm_readings')->where('ref', $ref)->first();
    }

    /** @return array<string, string> every section of a career report, long enough to skip the retry pass */
    private function fullText(): array
    {
        return array_fill_keys(array_keys(ReportJobs::sections('career-report', false)), str_repeat('Saturn in the tenth house brings steady growth. ', 60));
    }

    public function test_drafts_go_to_the_ai_queue_once_per_report_with_a_token_owned_busy_marker(): void
    {
        Queue::fake();
        $j = $this->reportJob();
        $this->assertTrue(ReportDrafter::queue((int) $j->id));
        $this->assertFalse(ReportDrafter::queue((int) $j->id), 'a second press while one is queued does nothing');
        Queue::assertPushedOn('ai', DraftReportWithAi::class);
        Queue::assertPushed(DraftReportWithAi::class, 1);
        $busy = Cache::get(ReportDrafter::busyKey((int) $j->id));
        $this->assertNotEmpty($busy['token']);
        $this->assertInstanceOf(ShouldBeUnique::class, new DraftReportWithAi(1));

        ReportDrafter::release((int) $j->id, 'someone-else');
        $this->assertNotNull(Cache::get(ReportDrafter::busyKey((int) $j->id)), 'another run never clears this marker');
        ReportDrafter::release((int) $j->id, $busy['token']);
        $this->assertNull(Cache::get(ReportDrafter::busyKey((int) $j->id)));

        $r = $this->palmReading();
        $this->assertTrue(PalmDrafter::queue((int) $r->id));
        $this->assertFalse(PalmDrafter::queue((int) $r->id));
        Queue::assertPushedOn('ai', DraftPalmWithAi::class);
        $this->assertSame('ai', (new WriteAiRashifal)->queue);
    }

    public function test_a_killed_draft_job_records_the_error_clears_its_marker_and_alerts_staff(): void
    {
        Queue::fake();
        $alerts = Mockery::spy(StaffAlerts::class);
        $this->app->instance(StaffAlerts::class, $alerts);
        $j = $this->reportJob();
        ReportDrafter::queue((int) $j->id);
        $job = Queue::pushed(DraftReportWithAi::class)->first();
        $job->failed(new RuntimeException('Job has timed out.'));

        $this->assertStringContainsString('stopped before it finished', (string) DB::table('report_jobs')->find($j->id)->ai_error);
        $this->assertNull(Cache::get(ReportDrafter::busyKey((int) $j->id)));
        $alerts->shouldHaveReceived('send')->withArgs(fn ($perm, $subject) => $perm === 'reports.fulfil' && $subject === 'Report to prepare')->once();

        $r = $this->palmReading();
        PalmDrafter::queue((int) $r->id);
        Queue::pushed(DraftPalmWithAi::class)->first()->failed(new RuntimeException('Job has timed out.'));
        $this->assertStringContainsString('stopped before it finished', (string) DB::table('palm_readings')->find($r->id)->ai_error);
        $this->assertNull(Cache::get(PalmDrafter::busyKey((int) $r->id)));
    }

    public function test_the_ai_draft_never_replaces_text_staff_saved_while_it_was_writing(): void
    {
        Queue::fake();
        $j = $this->reportJob();
        ReportDrafter::queue((int) $j->id);
        $job = Queue::pushed(DraftReportWithAi::class)->first();
        $this->assertSame(0, $job->seenVersion);

        // Staff type and save the tenth-house section before the queued draft runs.
        $staff = $this->makeStaff(['owner']);
        app(ReportJobs::class)->save(DB::table('report_jobs')->find($j->id), ['tenth' => 'My own careful reading of the tenth house.'], false, $staff);

        Http::fake(['api.groq.com/*' => $this->ok(json_encode($this->fullText()))]);
        $job->handle(app(ReportDrafter::class));

        $row = DB::table('report_jobs')->find($j->id);
        $sections = json_decode($row->sections, true);
        $this->assertSame('My own careful reading of the tenth house.', $sections['tenth'], 'staff text is kept');
        $this->assertStringContainsString('Saturn in the tenth house', $sections['strengths'], 'empty sections are filled');
        $this->assertStringContainsString('Saturn in the tenth house', json_decode($row->ai_suggestion, true)['tenth'], 'the AI text is kept as a suggestion');
        $this->assertStringContainsString('saved by staff while the AI was writing', $row->ai_error);
        $this->assertNull(Cache::get(ReportDrafter::busyKey((int) $j->id)));
        $this->asStaff($staff)->get(route('admin.ops.report', $j->ref))->assertOk()->assertSee('AI suggestion for this section');
    }

    public function test_a_draft_without_staff_changes_is_saved_and_raises_the_version(): void
    {
        $j = $this->reportJob();
        Http::fake(['api.groq.com/*' => $this->ok(json_encode($this->fullText()))]);
        app(ReportDrafter::class)->draft($j, null, null, null, 0);
        $row = DB::table('report_jobs')->find($j->id);
        $this->assertNull($row->ai_error);
        $this->assertNull($row->ai_suggestion);
        $this->assertSame(1, (int) $row->content_version);
        $this->assertStringContainsString('Saturn', json_decode($row->sections, true)['tenth']);
    }

    public function test_a_partial_draft_names_the_missing_sections_and_cannot_be_approved_by_accident(): void
    {
        $alerts = Mockery::spy(StaffAlerts::class);
        $this->app->instance(StaffAlerts::class, $alerts);
        $j = $this->reportJob();
        $text = $this->fullText();
        // Only the first part (tenth, strengths) is ever written; every other part fails.
        Http::fake(['api.groq.com/*' => function ($req) use ($text) {
            $system = (string) ($req->data()['messages'][0]['content'] ?? '');

            return str_contains($system, 'keys are exactly: tenth, strengths.')
                ? $this->ok(json_encode(['tenth' => $text['tenth'], 'strengths' => $text['strengths']]))
                : Http::response(['error' => ['message' => 'Bad request']], 400);
        }]);
        $this->assertTrue(app(ReportDrafter::class)->draftAndNotify((int) $j->id));

        $row = DB::table('report_jobs')->find($j->id);
        $this->assertNotNull($row->ai_drafted_at);
        $this->assertStringStartsWith('Partly written: not written: Suitable fields, Strong and weak periods, Remedies', $row->ai_error);
        $alerts->shouldHaveReceived('send')->withArgs(fn ($perm, $subject, $body) => $subject === 'AI draft partly written' && str_contains($body, 'Not written: Suitable fields'))->once();

        $staff = $this->makeStaff(['owner']);
        $sections = json_decode($row->sections, true);
        $this->asStaff($staff)->get(route('admin.ops.report', $j->ref))->assertOk()->assertSee('Check before approving')->assertSee('Send with empty sections');
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'sections' => $sections])
            ->assertSessionHasErrors(['sections' => 'These sections are still empty: Suitable fields, Strong and weak periods, Remedies. Write them (or rewrite them with AI), or tick “Send with empty sections”.']);
        $this->assertSame('in_preparation', DB::table('report_jobs')->find($j->id)->status);
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'allow_empty' => '1', 'sections' => $sections])->assertSessionHasNoErrors();
        $this->assertSame('completed', DB::table('report_jobs')->find($j->id)->status);
    }

    public function test_the_draft_stops_at_its_deadline_without_calling_any_ai(): void
    {
        Http::fake(['*' => $this->ok('{}')]);
        $j = $this->reportJob();
        try {
            app(ReportDrafter::class)->draft($j, null, null, microtime(true) + 30);
            $this->fail('A draft started with no time left.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Out of time', $e->getMessage());
        }
        Http::assertNothingSent();

        try {
            app(AiProviders::class)->withDeadline(microtime(true) + 5)->complete([['role' => 'user', 'content' => 'Hello']]);
            $this->fail('A request was started after the deadline.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('out of time', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertLessThan(DraftReportWithAi::TIMEOUT, DraftReportWithAi::TIMEOUT - DraftReportWithAi::MARGIN);
    }

    public function test_palm_auto_draft_follows_the_reports_switch_and_skips_readings_staff_started(): void
    {
        $this->assertTrue(app(PalmDrafter::class)->available());
        app(SettingsRepository::class)->set('ai.reports.enabled', false);
        $this->assertFalse(app(PalmDrafter::class)->available(), 'unticking "first draft of every report and palm reading" stops palm drafts too');
        app(SettingsRepository::class)->set('ai.reports.enabled', true);

        Http::fake(['*' => $this->ok('{}')]);
        $r = $this->palmReading();
        DB::table('palm_readings')->where('id', $r->id)->update(['report' => json_encode(['overview' => 'Written by hand.'])]);
        app(PalmDrafter::class)->draftAndNotify((int) $r->id);
        Http::assertNothingSent();
        $this->assertSame('Written by hand.', json_decode(DB::table('palm_readings')->find($r->id)->report, true)['overview']);
    }

    public function test_reloading_a_report_or_palm_page_is_audited_once_per_ten_minutes(): void
    {
        $staff = $this->makeStaff(['owner']);
        $j = $this->reportJob();
        $r = $this->palmReading();
        foreach ([1, 2, 3] as $_) {
            $this->asStaff($staff)->get(route('admin.ops.report', $j->ref))->assertOk();
            $this->asStaff($staff)->get(route('admin.palm.show', $r->ref))->assertOk();
        }
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'report.viewed')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'palm.viewed')->count());
    }

    public function test_the_page_and_the_drafter_use_the_same_period_start_for_old_reports(): void
    {
        $j = $this->reportJob(['period_days' => 365, 'period_from' => null, 'updated_at' => '2026-03-10 20:00:00', 'created_at' => '2026-01-01 05:00:00']);
        $this->assertSame('2026-03-11', ReportDrafter::periodStart($j)->toDateString(), '20:00 UTC is the next day in India');
        $this->asStaff($this->makeStaff(['owner']))->get(route('admin.ops.report', $j->ref))->assertOk()->assertSee('from 11 Mar 2026');
    }

    public function test_the_editor_is_locked_while_the_ai_writes(): void
    {
        Queue::fake();
        $j = $this->reportJob();
        ReportDrafter::queue((int) $j->id, null, null, 'Groq');
        $this->asStaff($this->makeStaff(['owner']))->get(route('admin.ops.report', $j->ref))->assertOk()
            ->assertSee('Editing is paused until it has finished')->assertSee('x-data="autoRefresh"', false);
    }
}
