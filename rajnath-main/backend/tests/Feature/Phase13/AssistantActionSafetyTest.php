<?php

namespace Tests\Feature\Phase13;

use App\Domain\Assistant\AiProviders;
use App\Domain\Assistant\Assistant;
use App\Domain\Assistant\AssistantTools;
use App\Models\Offering;
use App\Models\OfferingVariant;
use App\Models\ServiceFamily;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * The assistant's actions are safe to repeat: an order is started once per confirmed choice even when another AI
 * provider retries the turn, a repeat in the same conversation reuses the unpaid order, nobody gets another
 * customer's order, retired services are never offered, and internal errors never reach the model.
 */
class AssistantActionSafetyTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $bodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $s = app(SettingsRepository::class);
        $s->set('ai.enabled', true);
        $s->set('ai.order', 'groq,mistral');
        $s->set('ai.web_search', false);
        foreach (['groq', 'mistral'] as $p) {
            $s->set("ai.$p.enabled", true);
            $s->set("ai.$p.key", 'k-'.$p, secret: true);
        }
        $s->set('payments.razorpay.key_id', 'rzp_test_'.str_repeat('A', 14));
        $s->set('payments.razorpay.key_secret', 'rzp-secret', secret: true);
        $seq = 0;
        Http::fake(['api.razorpay.com/v1/orders' => function ($req) use (&$seq) {
            return Http::response(['id' => 'order_T'.(++$seq), 'amount' => $req['amount'], 'status' => 'created']);
        }]);
    }

    private function variant(string $familyCode = 'remedy', string $slug = 'gemstone-advice'): OfferingVariant
    {
        $f = ServiceFamily::firstOrCreate(['code' => $familyCode], ['name' => ucfirst($familyCode), 'slug' => $familyCode.'-family', 'summary' => 'x', 'requires_supplier' => false, 'sort' => 1]);
        $o = Offering::create(['family_id' => $f->id, 'slug' => $slug, 'status' => 'active', 'sort' => 1]);
        $o->translations()->create(['locale' => 'en', 'title' => ucwords(str_replace('-', ' ', $slug)), 'summary' => 'Advice.']);

        return $o->variants()->create(['name' => 'Written advice', 'mode' => 'written', 'price_minor' => 50000, 'active' => true]);
    }

    private function customer(string $phone): User
    {
        $u = new User(['name' => 'Asha '.$phone, 'email' => 'a'.substr($phone, -4).'@example.com']);
        $u->phone_e164 = $phone;
        $u->phone_verified_at = now();
        $u->save();

        return $u;
    }

    private static function toolCall(string $name, array $args): array
    {
        return ['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null,
            'tool_calls' => [['id' => 'c'.random_int(1, 9999), 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)]]]]]]];
    }

    private static function text(string $t): array
    {
        return ['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $t]]]];
    }

    public function test_an_order_is_started_once_when_a_second_ai_retries_the_turn(): void
    {
        $v = $this->variant();
        $u = $this->customer('+919811100001');
        $groqStep = 0;
        Http::fake([
            // The first AI starts the order, then fails on its next step.
            'api.groq.com/*' => function () use (&$groqStep, $v) {
                return ++$groqStep === 1 ? Http::response(self::toolCall('start_order', ['option_ref' => $v->ref])) : Http::response(['error' => ['message' => 'upstream']], 500);
            },
            // The fallback AI decides again from the same "yes" and calls the tool again.
            'api.mistral.ai/*' => function (HttpRequest $r) use ($v) {
                $last = collect($r->data()['messages'])->last();

                return Http::response(($last['role'] ?? '') === 'tool' ? self::text('Tap the Pay button below.') : self::toolCall('start_order', ['option_ref' => $v->ref]));
            },
        ]);
        $r = app(Assistant::class)->chat($u, 'web', 'Yes, please start the order', null, '10.0.0.1');

        $this->assertSame(1, DB::table('orders')->where('user_id', $u->id)->count(), 'one order, not one per AI');
        $this->assertCount(1, collect($r['actions'])->where('type', 'pay'));
    }

    public function test_the_same_conversation_reuses_the_unpaid_order_and_never_anyone_elses(): void
    {
        $v = $this->variant();
        $a = $this->customer('+919811100002');
        $b = $this->customer('+919811100003');
        $tools = new AssistantTools($a, 'web');
        $tools->scope = 'conv:ONE';
        $first = $tools->run('start_order', ['option_ref' => $v->ref]);
        $this->assertArrayHasKey('order_ref', $first, json_encode($first));

        $again = new AssistantTools($a, 'web');
        $again->scope = 'conv:ONE';
        $this->assertSame($first['order_ref'], $again->run('start_order', ['option_ref' => $v->ref])['order_ref'], 'a repeat in the same conversation reuses it');

        $other = new AssistantTools($a, 'web');
        $other->scope = 'conv:TWO';
        $this->assertNotSame($first['order_ref'], $other->run('start_order', ['option_ref' => $v->ref])['order_ref']);

        $someoneElse = new AssistantTools($b, 'web');
        $someoneElse->scope = 'conv:ONE';
        $theirs = $someoneElse->run('start_order', ['option_ref' => $v->ref]);
        $this->assertSame($b->id, (int) DB::table('orders')->where('ref', $theirs['order_ref'])->value('user_id'), 'never another customer\'s order');
        $this->assertSame(2, DB::table('orders')->where('user_id', $a->id)->count());
    }

    public function test_retired_puja_services_are_neither_listed_nor_ordered(): void
    {
        $sold = $this->variant('remedy', 'gemstone-advice');
        $puja = $this->variant('puja', 'griha-shanti-puja');
        $prompt = app(Assistant::class)->systemPrompt();
        $this->assertStringContainsString('Gemstone Advice', $prompt);
        $this->assertStringNotContainsString('Griha Shanti Puja', $prompt);
        $this->assertStringContainsString('/puja', $prompt);

        $tools = new AssistantTools($this->customer('+919811100004'), 'web');
        $this->assertArrayHasKey('error', $tools->run('start_order', ['option_ref' => $puja->ref]));
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertArrayHasKey('order_ref', $tools->run('start_order', ['option_ref' => $sold->ref]));
    }

    public function test_the_catalogue_part_of_the_prompt_is_cached_until_it_changes(): void
    {
        $v = $this->variant();
        app(Assistant::class)->systemPrompt();
        DB::enableQueryLog();
        app(Assistant::class)->systemPrompt();
        $this->assertSame([], collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'offering_variants') && ! str_contains($q, 'COUNT(*)'))->values()->all());
        DB::disableQueryLog();

        $v->offering->translations()->where('locale', 'en')->update(['title' => 'Ratna Salah']);
        $this->assertStringContainsString('Ratna Salah', app(Assistant::class)->systemPrompt());
    }

    public function test_tool_errors_reach_the_model_without_internal_details(): void
    {
        Http::fake(['api.groq.com/*' => function (HttpRequest $r) {
            $this->bodies[] = $r->data();

            return Http::response(count($this->bodies) === 1 ? self::toolCall('anything', []) : self::text('Sorry.'));
        }]);
        app(AiProviders::class)->completeWithTools([['role' => 'user', 'content' => 'Hi']], [], function () {
            throw new RuntimeException('SQLSTATE[42S22]: Column not found: secret_column');
        });
        $tool = collect($this->bodies[1]['messages'])->firstWhere('role', 'tool');
        $this->assertStringNotContainsString('SQLSTATE', $tool['content']);
        $this->assertStringContainsString('This lookup failed', $tool['content']);
    }

    public function test_tool_dates_must_be_real_and_long_model_names_are_stored(): void
    {
        $this->assertNull(AssistantTools::validDate('9999-99-99'));
        $this->assertNull(AssistantTools::validDate('2026-02-30'));
        $this->assertNull(AssistantTools::validDate('1500-01-01'));
        $this->assertSame('2026-02-28', AssistantTools::validDate('2026-02-28'));
        $this->assertSame(['error' => 'Use a real date between 1800 and 2399 (YYYY-MM-DD).'], (new AssistantTools(null, 'web'))->run('panchang', ['date' => '2026-02-30']));

        $long = 'org/'.str_repeat('m', 140);
        app(SettingsRepository::class)->set('ai.groq.model', $long);
        Http::fake(['api.groq.com/*' => Http::response(self::text('Namaste.'))]);
        $r = app(Assistant::class)->chat($this->customer('+919811100005'), 'web', 'Hello there', null, '10.0.0.2');
        $this->assertSame('ai', $r['mode']);
        $this->assertSame(100, mb_strlen((string) DB::table('assistant_messages')->where('role', 'assistant')->value('model')));
    }
}
