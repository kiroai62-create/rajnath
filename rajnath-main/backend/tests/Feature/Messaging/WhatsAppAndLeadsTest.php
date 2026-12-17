<?php

namespace Tests\Feature\Messaging;

use App\Domain\Assistant\AiProviders;
use App\Domain\WhatsApp\LeadIntake;
use App\Models\Enquiry;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** WhatsApp messages get their reply in the webhook answer; Justdial leads become enquiries; the AI chosen for a job goes first. */
class WhatsAppAndLeadsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-sidecar-secret-0123456789abcdef0123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.sidecar_secret' => self::SECRET]);
        app(SettingsRepository::class)->set('whatsapp.mode', 'web');
    }

    private function inbound(array $body)
    {
        return $this->withHeaders(['X-Sidecar-Secret' => self::SECRET])->postJson('/webhooks/whatsapp/web', $body + ['event' => 'message']);
    }

    public function test_every_message_gets_a_reply_back_in_the_webhook_answer(): void
    {
        $this->withHeaders(['X-Sidecar-Secret' => 'wrong'])->postJson('/webhooks/whatsapp/web', ['event' => 'message', 'from' => '919876543210', 'text' => 'hi'])->assertUnauthorized();

        $r = $this->inbound(['from' => '919876543210', 'jid' => '919876543210@s.whatsapp.net', 'id' => 'M1', 'name' => 'Ravi', 'text' => 'Office address and timings?'])->assertOk();
        $this->assertNotEmpty($r->json('reply'), 'answered from the website guide even without an AI key');
        $this->assertIsInt($r->json('out_id'));
        $this->assertTrue((bool) DB::table('whatsapp_contacts')->where('phone_e164', '+919876543210')->value('phone_verified'));

        $this->inbound(['from' => '919876543210', 'jid' => '919876543210@s.whatsapp.net', 'id' => 'M1', 'text' => 'Office address and timings?'])->assertOk()->assertJsonMissingPath('reply');

        $this->withHeaders(['X-Sidecar-Secret' => self::SECRET])->postJson('/webhooks/whatsapp/web', ['event' => 'delivered', 'out_id' => $r->json('out_id'), 'ok' => true, 'id' => 'OUT1'])->assertOk();
        $this->assertSame('sent', DB::table('whatsapp_messages')->find($r->json('out_id'))->status);

        // A chat whose number WhatsApp hides is answered too.
        $this->inbound(['jid' => '123456789012345@lid', 'id' => 'M2', 'text' => 'Hello'])->assertOk()->assertJsonStructure(['reply']);
    }

    public function test_justdial_leads_become_enquiries_once(): void
    {
        $token = app(LeadIntake::class)->justdialToken();
        $this->get('/webhooks/justdial/wrongtoken0000000000000000')->assertForbidden();
        $q = ['leadid' => 'JD123', 'prefix' => 'Mr', 'name' => 'Ramesh', 'mobile' => '9876543210', 'category' => 'Astrologers', 'city' => 'Patna'];
        $this->get('/webhooks/justdial/'.$token.'?'.http_build_query($q))->assertOk()->assertSee('RECEIVED');
        $this->post('/webhooks/justdial/'.$token, $q)->assertOk();
        $e = Enquiry::firstOrFail();
        $this->assertSame(1, Enquiry::count());
        $this->assertSame(['justdial', 'JD123', '+919876543210', 'Mr Ramesh'], [$e->source, $e->source_ref, $e->phone_e164, $e->name]);
    }

    public function test_the_ai_chosen_for_a_job_is_tried_first(): void
    {
        $s = app(SettingsRepository::class);
        foreach (['groq', 'gemini'] as $p) {
            $s->set("ai.$p.enabled", true);
            $s->set("ai.$p.key", 'k-'.$p, secret: true);
        }
        $s->set('ai.order', 'groq,gemini');
        $ai = app(AiProviders::class);
        $this->assertSame(['groq', 'gemini'], $ai->withPurpose('report')->order());
        $s->set('ai.route.report', 'gemini');
        $this->assertSame(['gemini', 'groq'], app(AiProviders::class)->withPurpose('report')->order());
        $this->assertSame(['groq', 'gemini'], app(AiProviders::class)->withPurpose('report')->prefer('groq')->order(), 'a choice made on the page wins');
        $this->assertSame(['groq', 'gemini'], app(AiProviders::class)->withPurpose('chat')->order(), 'other jobs keep the order');
    }
}
