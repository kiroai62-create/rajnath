<?php

namespace Tests\Feature\Phase13;

use App\Domain\Assistant\AiProviders;
use App\Domain\Reports\ReportJobs;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/**
 * The AI the owner or staff choose is the one that writes; when it fails, reaches a limit or answers badly, the next
 * AI takes over and staff are told which one wrote it. Palm photos only go to AIs that read images.
 */
class AiChoiceAndFallbackTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    /** @var list<array{host: string, model: string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->syncRbac();
        $s = app(SettingsRepository::class);
        $s->set('ai.enabled', true);
        $s->set('ai.order', 'groq,gemini,mistral');
        foreach (['groq', 'gemini', 'mistral'] as $p) {
            $s->set("ai.$p.enabled", true);
            $s->set("ai.$p.key", 'k-'.$p, secret: true);
        }
    }

    private function ok(string $content): PromiseInterface
    {
        return Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20]]);
    }

    /** @param  array<string, \Closure|PromiseInterface>  $byHost */
    private function fake(array $byHost): void
    {
        $map = ['groq' => 'api.groq.com', 'gemini' => 'generativelanguage.googleapis.com', 'mistral' => 'api.mistral.ai'];
        $fakes = [];
        foreach ($byHost as $p => $reply) {
            $fakes[$map[$p].'/*'] = function ($req) use ($p, $reply) {
                $this->calls[] = ['host' => $p, 'model' => (string) ($req->data()['model'] ?? '')];

                return $reply instanceof \Closure ? $reply($req) : $reply;
            };
        }
        Http::fake($fakes);
    }

    public function test_a_chosen_ai_without_the_rotation_tick_still_writes_first(): void
    {
        app(SettingsRepository::class)->set('ai.mistral.enabled', false);
        $this->assertSame(['groq', 'gemini'], app(AiProviders::class)->order());
        $this->assertSame(['mistral', 'groq', 'gemini'], app(AiProviders::class)->prefer('mistral')->order(), 'a provider with a key can be picked for one job');
        app(SettingsRepository::class)->set('ai.route.report', 'mistral');
        app(SettingsRepository::class)->set('ai.route.report.model', 'mistral-large-latest');
        $report = app(AiProviders::class)->withPurpose('report');
        $this->assertSame(['mistral', 'groq', 'gemini'], $report->order());
        $this->assertSame('mistral-large-latest', $report->model('mistral'));
        $this->assertArrayHasKey('mistral', app(AiProviders::class)->choices(), 'staff can pick it on the report page too');
    }

    public function test_the_general_choice_does_not_leak_into_other_jobs(): void
    {
        app(SettingsRepository::class)->set('ai.route.general', 'mistral');
        $ai = app(AiProviders::class);
        $this->assertTrue($ai->available());          // reads the general route on the shared instance
        $this->assertSame('mistral', $ai->preferred());
        $this->assertSame(['groq', 'gemini', 'mistral'], $ai->withPurpose('chat')->order(), 'chat keeps the order');
        $this->assertSame(['gemini', 'groq', 'mistral'], $ai->prefer('gemini')->withPurpose('report')->order(), 'a staff pick survives withPurpose');
    }

    public function test_an_unusable_answer_or_a_limit_hands_the_work_to_the_next_ai(): void
    {
        $this->fake([
            'gemini' => Http::response(['error' => ['message' => 'Resource exhausted: quota']], 429),
            'groq' => $this->ok('Sorry, I cannot do that.'),
            'mistral' => $this->ok('{"a":"'.str_repeat('Good text. ', 10).'"}'),
        ]);
        $ai = app(AiProviders::class)->prefer('gemini');
        [$p, $model, $text, , , , $attempts] = $ai->complete([['role' => 'user', 'content' => 'x']], 500, fn ($t) => str_starts_with($t, '{'));
        $this->assertSame('mistral', $p);
        $this->assertSame('mistral-small-latest', $model);
        $this->assertSame(['gemini', 'groq', 'mistral'], array_column($attempts, 'provider'));
        $this->assertSame([false, false, true], array_column($attempts, 'ok'));
        $line = $ai->describeAttempts($attempts);
        $this->assertStringContainsString('Written by Mistral (mistral-small-latest)', $line);
        $this->assertStringContainsString('Google Gemini', $line);
        $this->assertStringContainsString('not in the expected format', $line);
        $this->assertSame(['groq', 'mistral', 'gemini'], app(AiProviders::class)->order(), 'the key that hit its limit rests at the end');
        $this->assertSame(['groq', 'mistral', 'gemini'], app(AiProviders::class)->prefer('gemini')->order(), 'even when chosen, until it is ready again');
    }

    public function test_photos_go_only_to_models_that_read_images(): void
    {
        app(SettingsRepository::class)->set('ai.mistral.enabled', false);
        app(SettingsRepository::class)->set('ai.mistral.key', '', secret: true);
        app(SettingsRepository::class)->set('ai.groq.vision_model', '');
        $this->fake(['groq' => $this->ok('{"overview":"x"}'), 'gemini' => $this->ok('{"overview":"x"}')]);
        $ai = app(AiProviders::class);
        $this->assertSame('meta-llama/llama-4-scout-17b-16e-instruct', $ai->visionModel('groq'), 'Groq uses its Llama 4 vision model for photos');
        $this->assertSame('gemini-3.8-flash', $ai->visionModel('gemini'));
        $this->assertSame('', $ai->visionModel('cerebras'));
        $messages = [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Read'], ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,AA==']]]]];
        [$p, $model] = $ai->complete($messages, 300);
        $this->assertSame(['groq', 'meta-llama/llama-4-scout-17b-16e-instruct'], [$p, $model]);
        $this->assertSame('meta-llama/llama-4-scout-17b-16e-instruct', $this->calls[0]['model']);
        $this->assertArrayNotHasKey('cerebras', $ai->choices(images: true));
    }

    private function reportJob(): object
    {
        $u = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => 'paid', 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(8), 'paid_at' => now(),
            'snapshot' => json_encode(['offering' => ['slug' => 'career-report', 'title' => 'Career Report', 'family' => 'report'], 'variant' => ['name' => 'PDF']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('report_jobs')->insert(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $orderId, 'offering_slug' => 'career-report', 'status' => 'in_preparation',
            'chart' => json_encode(['charts' => []]), 'subjects' => json_encode([['name' => 'Ravi', 'birth_date' => '1990-05-14', 'birth_time' => '10:30', 'place' => ['label' => 'Patna, Bihar, India']]]),
            'language' => 'en', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('report_jobs')->where('order_id', $orderId)->first();
    }

    public function test_staff_pick_an_ai_for_a_report_and_are_told_who_wrote_it(): void
    {
        $j = $this->reportJob();
        $keys = array_keys(ReportJobs::sections('career-report', false));
        $json = json_encode(array_fill_keys($keys, str_repeat('Saturn in the tenth house brings steady growth. ', 80)));
        $this->fake([
            'gemini' => Http::response(['error' => ['message' => 'Rate limit reached']], 429),
            'mistral' => $this->ok($json),
            'groq' => $this->ok($json),
        ]);
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->post(route('admin.ops.report.ai', $j->ref), ['provider' => 'gemini', 'model' => 'gemini-2.5-pro'])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('gemini-2.5-pro', $this->calls[0]['model'], 'the chosen model is used');
        $this->assertSame('gemini', $this->calls[0]['host']);
        $this->assertSame('groq', $this->calls[1]['host'], 'then the next AI in the order');
        $row = DB::table('report_jobs')->find($j->id);
        $this->assertNotNull($row->ai_drafted_at);
        $this->assertStringStartsWith('Groq · openai/gpt-oss-120b', $row->ai_provider);
        $this->assertNull($row->ai_error);
        $this->assertNotEmpty(json_decode($row->sections, true)[$keys[0]]);

        // The choice is remembered on the page, so the next press uses the same AI.
        $this->asStaff($owner)->get(route('admin.ops.report', $j->ref))->assertOk()
            ->assertSee('<option value="gemini" selected', false)->assertSee('value="gemini-2.5-pro"', false)->assertSee('Default for reports');
        $this->asStaff($owner)->post(route('admin.ops.report.ai', $j->ref), ['provider' => 'nope'])->assertSessionHasErrors('provider');
    }

    public function test_palm_draft_uses_the_chosen_vision_ai_and_skips_one_that_cannot_see(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('palm/l.jpg', 'jpegbytes');
        Storage::disk('local')->put('palm/r.jpg', 'jpegbytes');
        $u = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => 'paid', 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(8), 'paid_at' => now(),
            'snapshot' => json_encode(['offering' => ['slug' => 'palmistry', 'title' => 'Palmistry', 'family' => 'report'], 'variant' => ['name' => 'PDF']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('palm_readings')->insert(['ref' => $ref = (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $orderId, 'status' => 'submitted', 'left_photo' => 'palm/l.jpg', 'right_photo' => 'palm/r.jpg',
            'report_language' => 'en', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $good = json_encode(['overview' => str_repeat('Your palm shows a long, clear life line. ', 5), 'life_line' => 'Clear and deep.', 'head_line' => 'Straight.']);
        $this->fake(['gemini' => $this->ok('I cannot see any image.'), 'mistral' => $this->ok($good), 'groq' => $this->ok($good)]);
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->post(route('admin.palm.ai', $ref), ['provider' => 'gemini'])->assertSessionHasNoErrors();
        $this->assertSame(['gemini', 'groq'], array_column($this->calls, 'host'));
        $this->assertSame('meta-llama/llama-4-scout-17b-16e-instruct', $this->calls[1]['model']);
        $r = DB::table('palm_readings')->where('ref', $ref)->first();
        $this->assertSame('in_review', $r->status);
        $this->assertStringStartsWith('Groq · meta-llama/llama-4-scout', $r->ai_provider);
        $this->asStaff($owner)->get(route('admin.palm.show', $ref))->assertOk()->assertSee('<option value="gemini" selected', false);
    }

    public function test_admin_ai_page_main_ai_routing_and_test_all(): void
    {
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->get(route('admin.assistant.edit'))->assertOk()
            ->assertSee('Which AI for which job')->assertSee('Fallback order')->assertSee('Test all now')->assertSee('data-panel="providers"', false);
        $form = ['enabled' => '1', 'order' => ['groq', 'gemini', 'mistral'], 'daily_user' => 20, 'primary' => 'mistral', 'route' => ['palm' => 'gemini', 'report' => 'cerebras'],
            'groq_enabled' => '1', 'gemini_enabled' => '1', 'mistral_enabled' => '0', 'gemini_vision_model' => 'gemini-2.5-flash'];
        Http::preventStrayRequests();   // saving starts the AI Rashifal job: it must not reach the internet
        $this->fake(['groq' => $this->ok('OK'), 'gemini' => Http::response(['error' => ['message' => 'API key not valid']], 400), 'mistral' => $this->ok('OK')]);
        $this->asStaff($owner)->put(route('admin.assistant.save'), $form)->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, 'Main AI now: Mistral') && str_contains($m, 'Cerebras has no key'));
        $s = app(SettingsRepository::class);
        $this->assertSame('mistral,groq,gemini', $s->get('ai.order'));
        $this->assertTrue((bool) $s->get('ai.mistral.enabled'), 'the main AI joins the rotation');
        $this->assertSame('gemini-2.5-flash', app(AiProviders::class)->visionModel('gemini'));
        $this->assertSame('mistral', app(AiProviders::class)->withPurpose('report')->order()[0], 'a job given to an AI without a key uses the order');

        app(AiProviders::class)->resetCooldowns();
        $this->asStaff($owner)->post(route('admin.assistant.test-all'))->assertSessionHas('status', '2 of 3 providers answered. The results are in the table below.');
        $tests = AiProviders::lastTests();
        $this->assertTrue($tests['groq']['ok']);
        $this->assertFalse($tests['gemini']['ok']);
        $this->assertStringContainsString('API key not valid', $tests['gemini']['message']);
        $this->asStaff($owner)->get(route('admin.assistant.edit'))->assertOk()->assertSee('API key not valid');
    }
}
