<?php

namespace Tests\Feature\Messaging;

use App\Domain\WhatsApp\LeadFollowUps;
use App\Domain\WhatsApp\LeadIntake;
use App\Models\Enquiry;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;
use ZipArchive;

/**
 * Justdial leads end to end: received (webhook, Excel/CSV import, typed in), greeted on WhatsApp, reminded only
 * between the allowed hours until they reply, handed to the assistant when they reply, put on the call list when
 * they never do, marked booked when they pay, and never messaged again after STOP.
 */
class JustdialLeadsTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    private const SECRET = 'test-sidecar-secret-0123456789abcdef0123';

    /** @var list<array{to: ?string, text: string}> */
    private array $sent = [];

    /** What the fake AI answers (null = AI not reachable). */
    private ?string $aiReply = null;

    /** Messages the fake AI was given. */
    private ?string $aiAsked = null;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->syncRbac();
        Mail::fake();
        config(['services.whatsapp.sidecar_secret' => self::SECRET]);
        app(SettingsRepository::class)->set('whatsapp.mode', 'web');
        Cache::put('wa.web.open', true, 3600);
        Http::fake(function ($req) {
            if (str_contains($req->url(), 'api.groq.com')) {
                $this->aiAsked = json_encode($req->data()['messages'], JSON_UNESCAPED_UNICODE);

                return $this->aiReply === null ? Http::response(['error' => ['message' => 'down']], 500)
                    : Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $this->aiReply]]]]);
            }
            if (str_ends_with(parse_url($req->url(), PHP_URL_PATH) ?? '', '/send')) {
                $this->sent[] = ['to' => $req->data()['to'] ?? null, 'text' => (string) ($req->data()['text'] ?? '')];

                return Http::response(['id' => 'OUT'.count($this->sent)]);
            }

            return Http::response(['state' => 'open']);
        });
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function justdial(array $q): void
    {
        $this->get('/webhooks/justdial/'.app(LeadIntake::class)->justdialToken().'?'.http_build_query($q))->assertOk()->assertSee('RECEIVED');
    }

    private function inbound(string $from, string $text, string $id): void
    {
        $this->withHeaders(['X-Sidecar-Secret' => self::SECRET])->postJson('/webhooks/whatsapp/web', ['event' => 'message', 'from' => $from, 'jid' => $from.'@s.whatsapp.net', 'id' => $id, 'text' => $text])->assertOk();
    }

    public function test_a_lead_without_reply_is_reminded_in_allowed_hours_then_goes_to_the_call_list(): void
    {
        $this->justdial(['leadid' => 'JD1', 'name' => 'Ramesh', 'mobile' => '9876543210', 'category' => 'Astrologers', 'city' => 'Patna']);
        $e = Enquiry::firstOrFail();
        $this->assertCount(1, $this->sent, 'greeted at once');
        $this->assertStringContainsString('Namaste Ramesh', $this->sent[0]['text']);
        $this->assertStringContainsString('on Justdial', $this->sent[0]['text']);
        $this->assertSame('contacted', $e->status);
        $this->assertSame('2026-12-30 13:00', $e->next_follow_up_at->tz('Asia/Kolkata')->format('Y-m-d H:i'));

        $f = app(LeadFollowUps::class);
        $this->assertSame(0, $f->run()['sent'], 'nothing is due yet');

        Carbon::setTestNow(Carbon::parse('2026-12-30 13:05', 'Asia/Kolkata'));
        $this->assertSame(1, $f->run()['sent']);
        $this->assertStringContainsString('Did you get the information', $this->sent[1]['text']);
        $this->assertSame(0, $f->run()['sent'], 'a reminder is never sent twice');
        $e->refresh();
        $this->assertSame(1, $e->follow_up_step);
        $this->assertSame('2026-12-31 13:05', $e->next_follow_up_at->tz('Asia/Kolkata')->format('Y-m-d H:i'));

        // At night nothing goes out: the reminder waits for the morning.
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:30', 'Asia/Kolkata'));
        $this->assertSame(0, $f->run()['sent']);
        $this->assertSame('2027-01-01 09:00', $e->fresh()->next_follow_up_at->tz('Asia/Kolkata')->format('Y-m-d H:i'));

        Carbon::setTestNow(Carbon::parse('2027-01-01 09:01', 'Asia/Kolkata'));
        $this->assertSame(1, $f->run()['sent']);
        Carbon::setTestNow(Carbon::parse('2027-01-04 10:00', 'Asia/Kolkata'));
        $r = $f->run();
        $this->assertSame([1, 1], [$r['sent'], $r['to_call']], 'the last reminder, then the team is asked to call');
        $this->assertStringContainsString('last reminder', $this->sent[3]['text']);
        $e->refresh();
        $this->assertTrue($e->needs_call);
        $this->assertNull($e->next_follow_up_at);
        $this->assertCount(4, $this->sent);

        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->get(route('admin.enquiries.index', ['status' => 'to_call']))->assertOk()->assertSee('Ramesh')->assertSee('call them');
        $this->asStaff($owner)->get(route('admin.dashboard'))->assertOk()->assertSee('Leads to call');
        $this->asStaff($owner)->post(route('admin.enquiries.automation', $e), ['action' => 'called'])->assertRedirect();
        $this->assertFalse($e->fresh()->needs_call);
    }

    public function test_a_reply_hands_the_lead_to_the_assistant_a_payment_books_it_and_stop_is_respected(): void
    {
        $this->justdial(['leadid' => 'JD2', 'name' => 'Sita', 'mobile' => '9876500001', 'category' => 'Kundli']);
        $e = Enquiry::firstOrFail();
        $this->inbound('919876500001', 'Haan ji, kundli banwani hai. Rate kya hai?', 'IN1');
        $e->refresh();
        $this->assertSame('interested', $e->status);
        $this->assertNotNull($e->replied_at);
        $this->assertNull($e->next_follow_up_at, 'reminders stop when they reply');
        Carbon::setTestNow(now()->addDays(5));
        $this->assertSame(0, app(LeadFollowUps::class)->run()['sent']);

        // They paid for a service: the lead is booked.
        $u = new User(['name' => 'Sita', 'email' => 'sita@example.com']);
        $u->phone_e164 = '+919876500001';
        $u->phone_verified_at = now();
        $u->save();
        app(LeadFollowUps::class)->onOrderPaid((object) ['id' => 77, 'user_id' => $u->id]);
        $this->assertSame(['booked', 77], [$e->fresh()->status, (int) $e->fresh()->order_id]);

        // Someone who writes STOP never gets an automatic message again, even for a new Justdial lead.
        $this->inbound('919876500002', 'hello', 'IN2');
        $this->inbound('919876500002', 'STOP', 'IN3');
        $this->assertNotNull(DB::table('whatsapp_contacts')->where('phone_e164', '+919876500002')->value('opted_out_at'));
        $before = count($this->sent);
        $this->justdial(['leadid' => 'JD3', 'name' => 'Mohan', 'mobile' => '9876500002']);
        $this->assertCount($before, $this->sent, 'no greeting after STOP');
        $this->assertNull(Enquiry::where('source_ref', 'JD3')->value('last_contacted_at'));
    }

    public function test_the_same_person_again_is_added_to_the_open_lead(): void
    {
        $this->justdial(['leadid' => 'JD4', 'name' => 'Ravi', 'mobile' => '9876500003', 'category' => 'Vastu']);
        $this->justdial(['leadid' => 'JD5', 'name' => 'Ravi', 'mobile' => '9876500003', 'category' => 'Gemstone']);
        $this->assertSame(1, Enquiry::count());
        $this->assertStringContainsString('Gemstone', Enquiry::first()->message);
        $this->assertCount(1, $this->sent, 'greeted once');
    }

    public function test_justdial_excel_and_pasted_rows_are_imported_once(): void
    {
        $owner = $this->makeStaff(['owner']);
        $rows = [['Lead ID', 'Name', 'Mobile No', 'Category', 'City', 'Lead Date'], ['JDX1', 'Anil Kumar', '9876511111', 'Astrologers', 'Patna', '2026-12-30'],
            ['JDX2', 'Old Lead', '9876522222', 'Vastu', 'Gaya', '2026-11-01'], ['JDX3', 'No Number', 'abc', 'Kundli', 'Patna', '2026-12-30']];
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $strings = array_values(array_unique(array_merge(...$rows)));
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', array_map(fn ($s) => '<si><t>'.htmlspecialchars($s).'</t></si>', $strings)).'</sst>');
        $xml = '';
        foreach ($rows as $i => $r) {
            $xml .= '<row r="'.($i + 1).'">'.implode('', array_map(fn ($v, $c) => '<c r="'.chr(65 + $c).($i + 1).'" t="s"><v>'.array_search($v, $strings, true).'</v></c>', $r, array_keys($r))).'</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
        $zip->close();
        $file = new UploadedFile($path, 'justdial-leads.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->asStaff($owner)->post(route('admin.enquiries.import'), ['source' => 'justdial', 'file' => $file, 'greet' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Import done: 2 new leads, 0 already known, 1 without a valid mobile number.');
        $this->assertSame(['JDX1', 'JDX2'], Enquiry::orderBy('id')->pluck('source_ref')->all());
        $this->assertCount(1, $this->sent, 'only the fresh lead is greeted; the old one is just saved');
        $this->assertSame('+919876511111', '+'.$this->sent[0]['to']);

        // The same leads again (pasted from a sheet, tab separated) are not added twice.
        $paste = "Lead ID\tName\tMobile\nJDX1\tAnil Kumar\t9876511111\nJDX9\tNew Person\t09876533333";
        $this->asStaff($owner)->post(route('admin.enquiries.import'), ['source' => 'justdial', 'rows' => $paste, 'greet' => '0'])
            ->assertSessionHas('status', 'Import done: 1 new leads, 1 already known, 0 without a valid mobile number.');
        $this->assertSame(3, Enquiry::count());
        $this->asStaff($owner)->post(route('admin.enquiries.import'), ['source' => 'justdial', 'file' => UploadedFile::fake()->create('old.xls', 10)])->assertSessionHasErrors('file');
    }

    public function test_settings_page_saves_messages_and_hours_and_the_lead_page_controls_reminders(): void
    {
        $owner = $this->makeStaff(['owner']);
        $this->asStaff($owner)->get(route('admin.enquiries.settings'))->assertOk()->assertSee('/webhooks/justdial/', false)->assertSee('Reminder 3');
        $this->asStaff($owner)->put(route('admin.enquiries.settings.save'), ['auto' => '1', 'enabled' => '1', 'from_hour' => 10, 'to_hour' => 9])->assertSessionHasErrors('to_hour');
        $this->asStaff($owner)->put(route('admin.enquiries.settings.save'), ['auto' => '1', 'enabled' => '1', 'from_hour' => 10, 'to_hour' => 20,
            'steps' => [['hours' => 2, 'text' => 'Hello {name}, any questions about {service}?'], ['hours' => 48, 'text' => ''], ['hours' => 5, 'text' => '']]])->assertSessionHasNoErrors();
        $this->assertSame([['hours' => 2, 'text' => 'Hello {name}, any questions about {service}?']], app(LeadFollowUps::class)->steps());
        $this->asStaff($this->makeStaff(['support']))->put(route('admin.enquiries.settings.save'), ['from_hour' => 9, 'to_hour' => 21])->assertForbidden();

        $this->justdial(['leadid' => 'JD6', 'name' => 'Kiran', 'mobile' => '9876500006']);
        $e = Enquiry::firstOrFail();
        $this->assertSame('2026-12-30 12:00', $e->next_follow_up_at->tz('Asia/Kolkata')->format('Y-m-d H:i'));
        $this->asStaff($owner)->get(route('admin.enquiries.show', $e))->assertOk()->assertSee('Lead automation')->assertSee('Reminder 1 of 1')->assertSee('Namaste Kiran');
        $this->asStaff($owner)->post(route('admin.enquiries.automation', $e), ['action' => 'pause'])->assertRedirect();
        Carbon::setTestNow(now()->addHours(3));
        $this->assertSame(0, app(LeadFollowUps::class)->run()['sent'], 'paused');
        $this->asStaff($owner)->post(route('admin.enquiries.automation', $e), ['action' => 'send_now'])->assertRedirect();
        $this->assertSame(1, app(LeadFollowUps::class)->run()['sent']);
        $this->assertSame('Hello Kiran, any questions about your enquiry?', end($this->sent)['text']);

        // Closing a lead stops everything.
        $this->asStaff($owner)->put(route('admin.enquiries.update', $e), ['status' => 'lost'])->assertRedirect();
        $this->assertNull($e->fresh()->next_follow_up_at);
        $this->asStaff($owner)->get(route('admin.enquiries.index', ['status' => 'all', 'q' => '98765 00006']))->assertOk()->assertSee('Kiran');
    }

    public function test_the_ai_writes_the_first_message_for_what_they_asked(): void
    {
        $s = app(SettingsRepository::class);
        foreach (['ai.enabled' => true, 'ai.order' => 'groq', 'ai.groq.enabled' => true] as $k => $v) {
            $s->set($k, $v);
        }
        $s->set('ai.groq.key', 'gsk_test', secret: true);
        $this->aiReply = 'Namaste Pooja 🙏 Justdial par aapki shaadi ke liye kundli milan ki enquiry mili. Kripya dono ke janm ki date, time aur jagah bhej dijiye. Hum yahin WhatsApp par booking kar denge. https://spam.example';
        $this->justdial(['leadid' => 'JD7', 'name' => 'Pooja', 'mobile' => '9876500007', 'category' => 'Kundli Matching', 'message' => 'shaadi ke liye']);
        $this->assertStringContainsString('Kundli Matching', (string) $this->aiAsked);
        $this->assertStringContainsString('kundli milan', $this->sent[0]['text']);
        $this->assertStringNotContainsString('spam.example', $this->sent[0]['text'], 'links from the AI are removed');
        $this->assertStringContainsString(route('services.index'), $this->sent[0]['text']);
        $this->assertSame('contacted', Enquiry::first()->status);

        // An unusable AI answer falls back to the fixed greeting.
        $this->aiReply = 'Sure!';
        $this->justdial(['leadid' => 'JD8', 'name' => 'Arun', 'mobile' => '9876500008']);
        $this->assertStringContainsString('Thank you for your enquiry on Justdial', end($this->sent)['text']);
    }
}
