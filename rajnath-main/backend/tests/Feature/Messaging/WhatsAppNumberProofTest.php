<?php

namespace Tests\Feature\Messaging;

use App\Domain\WhatsApp\WhatsAppBot;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsAppLink;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Only WhatsApp itself can tie a chat to a mobile number. A hidden-number chat that types someone's number never
 * becomes that number's chat: it gets no account, no messages meant for the number and no signed-in links.
 */
class WhatsAppNumberProofTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-sidecar-secret-0123456789abcdef0123';

    private const VICTIM = '+919800000001';

    /** @var list<array<string, mixed>> what the AI was sent */
    private array $aiBodies = [];

    /** @var list<array<string, mixed>> messages handed to the WhatsApp service */
    private array $sent = [];

    private string $aiReply = 'Thank you.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.sidecar_secret' => self::SECRET, 'services.whatsapp.sidecar_url' => 'http://wa-sidecar.test']);
        $s = app(SettingsRepository::class);
        $s->set('whatsapp.mode', 'web');
        $s->set('ai.enabled', true);
        $s->set('ai.order', 'groq');
        $s->set('ai.groq.enabled', true);
        $s->set('ai.groq.key', 'k-groq', secret: true);
        Http::fake([
            'api.groq.com/*' => function (HttpRequest $r) {
                $this->aiBodies[] = $r->data();

                return Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $this->aiReply]]]]);
            },
            'wa-sidecar.test/status' => Http::response(['state' => 'open']),
            'wa-sidecar.test/send' => function (HttpRequest $r) {
                $this->sent[] = $r->data();

                return Http::response(['id' => 'OUT'.count($this->sent)]);
            },
        ]);
    }

    private function inbound(array $body)
    {
        return $this->withHeaders(['X-Sidecar-Secret' => self::SECRET])->postJson('/webhooks/whatsapp/web', $body + ['event' => 'message']);
    }

    private function victim(): User
    {
        $u = new User(['name' => 'Victim Devi']);
        $u->phone_e164 = self::VICTIM;
        $u->phone_verified_at = now();
        $u->save();

        return $u;
    }

    public function test_a_hidden_chat_typing_a_number_never_takes_that_number_or_its_account(): void
    {
        $victim = $this->victim();
        $this->aiReply = 'Thank you, noted. [[SAVE:{"phone":"'.self::VICTIM.'","name":"Attacker"}]]';
        $this->inbound(['jid' => '111111111111111@lid', 'id' => 'A1', 'text' => 'My number is 9800000001'])->assertOk()->assertJsonStructure(['reply']);

        $attacker = DB::table('whatsapp_contacts')->where('wa_jid', '111111111111111@lid')->first();
        $this->assertNull($attacker->phone_e164, 'a typed number never becomes the chat\'s number');
        $this->assertNull($attacker->user_id);
        $this->assertFalse((bool) $attacker->phone_verified);
        $this->assertSame(self::VICTIM, json_decode($attacker->collected, true)['phone'], 'it is kept as an answer only');

        // The next message: the prompt does not know the victim, and booking stays off.
        $this->aiReply = 'Hello again.';
        $this->inbound(['jid' => '111111111111111@lid', 'id' => 'A2', 'text' => 'Who am I?'])->assertOk();
        $prompt = (string) end($this->aiBodies)['messages'][0]['content'];
        $this->assertStringNotContainsString('Victim Devi', $prompt);
        $this->assertStringNotContainsString('CAN BOOK RIGHT HERE', $prompt);
        $tools = array_column(array_column(end($this->aiBodies)['tools'] ?? [], 'function'), 'name');
        $this->assertNotContains('start_order', $tools);

        // A business message to the victim goes to the victim's number, never to the hidden chat.
        $this->assertTrue(app(WhatsAppGateway::class)->send(self::VICTIM, 'Your booking is confirmed.'));
        $this->assertSame('919800000001', end($this->sent)['to']);
        $this->assertArrayNotHasKey('jid', end($this->sent));
        $this->assertNotSame($attacker->id, DB::table('whatsapp_contacts')->where('phone_e164', self::VICTIM)->value('id'));
        $this->assertSame($victim->id, (int) DB::table('whatsapp_contacts')->where('phone_e164', self::VICTIM)->value('user_id'));
    }

    public function test_an_old_unproven_link_is_detached_when_the_real_owner_writes(): void
    {
        $victim = $this->victim();
        // A row from before the fix: the attacker's hidden chat carries the victim's number and account, unverified.
        $id = DB::table('whatsapp_contacts')->insertGetId(['phone_e164' => self::VICTIM, 'wa_jid' => '111111111111111@lid', 'user_id' => $victim->id, 'phone_verified' => false,
            'collected' => json_encode(['name' => 'Attacker']), 'created_at' => now(), 'updated_at' => now()]);

        // Messages for the number go to the number, not to the unproven hidden chat.
        app(WhatsAppGateway::class)->send(self::VICTIM, 'Your report is ready.');
        $this->assertArrayNotHasKey('jid', end($this->sent));

        // The real owner writes from their own WhatsApp (their own hidden chat id, number given by WhatsApp).
        $this->inbound(['from' => '919800000001', 'jid' => '222222222222222@lid', 'id' => 'V1', 'text' => 'Hello'])->assertOk();
        $row = DB::table('whatsapp_contacts')->find($id);
        $this->assertSame('222222222222222@lid', $row->wa_jid, 'the chat that proved the number takes it');
        $this->assertTrue((bool) $row->phone_verified);
        $this->assertNull($row->collected, 'answers the other chat gave are dropped');

        // The attacker's next message lands on a fresh row without number or account.
        $this->inbound(['jid' => '111111111111111@lid', 'id' => 'A3', 'text' => 'Book for me'])->assertOk();
        $fresh = DB::table('whatsapp_contacts')->where('wa_jid', '111111111111111@lid')->first();
        $this->assertNotSame($id, $fresh->id);
        $this->assertNull($fresh->phone_e164);
        $this->assertNull($fresh->user_id);
    }

    public function test_whatsapp_gives_a_hidden_chat_its_number_on_the_same_row(): void
    {
        $this->inbound(['jid' => '333333333333333@lid', 'id' => 'H1', 'text' => 'Hello'])->assertOk();
        $id = DB::table('whatsapp_contacts')->where('wa_jid', '333333333333333@lid')->value('id');
        $this->inbound(['from' => '919811111111', 'jid' => '333333333333333@lid', 'id' => 'H2', 'text' => 'Hello again'])->assertOk();
        $row = DB::table('whatsapp_contacts')->find($id);
        $this->assertSame('+919811111111', $row->phone_e164);
        $this->assertTrue((bool) $row->phone_verified);
    }

    public function test_signed_in_links_are_issued_only_for_the_proven_number_and_used_at_most_five_times(): void
    {
        $victim = $this->victim();
        $unproven = (object) ['phone_e164' => self::VICTIM, 'phone_verified' => false, 'user_id' => $victim->id];
        $this->assertSame('http://localhost/checkout/abc', WhatsAppLink::to($victim, 'http://localhost/checkout/abc', $unproven));
        $otherNumber = (object) ['phone_e164' => '+919822222222', 'phone_verified' => true, 'user_id' => null];
        $this->assertSame('http://localhost/checkout/abc', WhatsAppLink::to($victim, 'http://localhost/checkout/abc', $otherNumber));

        DB::table('whatsapp_contacts')->insert(['phone_e164' => self::VICTIM, 'phone_verified' => true, 'user_id' => $victim->id, 'created_at' => now(), 'updated_at' => now()]);
        $link = WhatsAppLink::to($victim, 'http://localhost/account', DB::table('whatsapp_contacts')->where('phone_e164', self::VICTIM)->first());
        $this->assertStringContainsString('/wa/', parse_url($link, PHP_URL_PATH) ?: '/wa/');
        $this->assertStringContainsString('signature=', $link);

        foreach (range(1, WhatsAppLink::USES) as $_) {
            $this->get($link)->assertRedirect('/account');
            $this->assertAuthenticatedAs($victim, 'web');
            auth('web')->logout();
        }
        $this->get($link)->assertRedirect()->assertSessionHasErrors('phone');
        $this->assertGuest('web');

        // A link stops working once the account's number changed or WhatsApp no longer vouches for it.
        $link2 = WhatsAppLink::to($victim, 'http://localhost/account', DB::table('whatsapp_contacts')->where('phone_e164', self::VICTIM)->first());
        DB::table('whatsapp_contacts')->where('phone_e164', self::VICTIM)->update(['phone_verified' => false]);
        $this->get($link2)->assertRedirect()->assertSessionHasErrors('phone');
        $this->assertGuest('web');
    }

    public function test_collected_values_are_real_dates_and_short_emails_and_staff_notes_stay_private(): void
    {
        $this->assertFalse(WhatsAppBot::validValue('birth_date', '1990-02-30'));
        $this->assertFalse(WhatsAppBot::validValue('birth_date', '1700-01-01'));
        $this->assertTrue(WhatsAppBot::validValue('birth_date', '1990-02-28'));
        $this->assertFalse(WhatsAppBot::validValue('email', str_repeat('a', 190).'@example.com'));
        $this->assertTrue(WhatsAppBot::validValue('email', 'ravi@example.com'));

        DB::table('whatsapp_contacts')->insert(['phone_e164' => '+919833333333', 'phone_verified' => true, 'notes' => 'Difficult customer, refund refused.', 'created_at' => now(), 'updated_at' => now()]);
        $this->aiReply = 'Noted. [[SAVE:{"birth_date":"1990-02-30","email":"ravi@example.com"}]]';
        $this->inbound(['from' => '919833333333', 'jid' => '919833333333@s.whatsapp.net', 'id' => 'N1', 'text' => 'Born 30 Feb 1990'])->assertOk();
        $this->assertStringNotContainsString('refund refused', (string) end($this->aiBodies)['messages'][0]['content']);
        $collected = json_decode((string) DB::table('whatsapp_contacts')->where('phone_e164', '+919833333333')->value('collected'), true);
        $this->assertArrayNotHasKey('birth_date', $collected);
        $this->assertSame('ravi@example.com', $collected['email']);
    }
}
