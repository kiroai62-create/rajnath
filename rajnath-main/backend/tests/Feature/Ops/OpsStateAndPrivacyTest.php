<?php

namespace Tests\Feature\Ops;

use App\Domain\Booking\Slots;
use App\Domain\Palmistry\PalmReadings;
use App\Domain\Payments\Checkout;
use App\Domain\Privacy\PrivacyService;
use App\Domain\Puja\PujaBookings;
use App\Domain\Reports\ReportJobs;
use App\Models\Offering;
use App\Models\OfferingVariant;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Carbon\Carbon;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/**
 * Daily operations and customer data: transitions happen once, nothing closes a future consultation,
 * refunded or abandoned work can be cancelled, and account deletion really removes personal data.
 */
class OpsStateAndPrivacyTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Monday 2 Nov 2026, 08:30 IST
        Carbon::setTestNow('2026-11-02 03:00:00');
        $this->seed(CatalogueSeeder::class);
        $this->syncRbac();
        $s = app(SettingsRepository::class);
        $s->set('payments.razorpay.key_id', 'rzp_test_'.str_repeat('D', 14));
        $s->set('payments.razorpay.key_secret', 'sec', secret: true);
        $s->set('payments.razorpay.webhook_secret', 'wh', secret: true);
        Http::fake(['api.razorpay.com/v1/orders' => fn ($r) => Http::response(['id' => 'order_P'.(++$this->seq), 'amount' => $r['amount']])]);
        Storage::fake('local');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(?string $phone = null): User
    {
        $u = new User(['name' => 'Seeker', 'email' => uniqid().'@example.com', 'phone_e164' => $phone]);
        $u->save();

        return $u;
    }

    private function order(User $u, array $snapshot = [], string $status = 'paid'): object
    {
        $id = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => $status, 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(10), 'paid_at' => now(),
            'snapshot' => json_encode($snapshot + ['offering' => ['slug' => 'career-report', 'title' => 'Career Report', 'family' => 'report'], 'variant' => ['name' => 'PDF']]),
            'created_at' => now(), 'updated_at' => now()]);

        return DB::table('orders')->find($id);
    }

    private function reportJob(User $u, string $status = 'in_preparation', string $orderStatus = 'paid'): object
    {
        $o = $this->order($u, [], $orderStatus);
        DB::table('report_jobs')->insert(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $o->id, 'offering_slug' => 'career-report', 'status' => $status,
            'chart' => json_encode(['charts' => []]), 'subjects' => json_encode([['name' => 'Ravi', 'birth_date' => '1990-05-14', 'birth_time' => '10:30', 'place' => ['label' => 'Patna, Bihar, India']]]), 'language' => 'en', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('report_jobs')->where('order_id', $o->id)->first();
    }

    /** A paid palm reading whose photos were sent at checkout (stored under palm/pending/). */
    private function palmReading(User $u, string $status = 'submitted'): object
    {
        $dir = 'palm/pending/'.Str::ulid();
        Storage::disk('local')->put($dir.'/left.jpg', 'L');
        Storage::disk('local')->put($dir.'/right.jpg', 'R');
        $o = $this->order($u, ['details' => ['palm' => ['left_photo' => $dir.'/left.jpg', 'right_photo' => $dir.'/right.jpg', 'age' => 30, 'question' => 'Career?']]]);
        DB::table('palm_readings')->insert(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $o->id, 'status' => $status, 'left_photo' => $dir.'/left.jpg',
            'right_photo' => $dir.'/right.jpg', 'dominant_hand' => 'right', 'age' => 30, 'question' => 'Career?', 'report_language' => 'en', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('palm_readings')->where('order_id', $o->id)->first();
    }

    private function capture(object $order): void
    {
        $p = DB::table('payments')->where('order_id', $order->id)->first();
        $this->assertSame('applied', app(Checkout::class)->applyCapture($p->provider_order_id, 'pay_'.$order->id, (int) $p->amount_minor, 'upi'));
    }

    private function confirmedBooking(User $u): object
    {
        DB::table('availability_rules')->insert(['weekday' => 2, 'start_local' => '10:00', 'end_local' => '12:00', 'slot_minutes' => 30, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $v = Offering::where('slug', 'janma-kundali-reading')->first()->variants()->where('mode', 'video')->first();
        $v->update(['price_minor' => 210000, 'active' => true, 'duration_min' => 30]);
        [$b, $r] = app(Slots::class)->hold($u, OfferingVariant::find($v->id), '2026-11-03T04:30Z', null, null, 'k-'.uniqid());
        $this->capture($r['order']);

        return DB::table('bookings')->find($b->id);
    }

    private function notices(User $u, string $title): int
    {
        return DB::table('user_notifications')->where('user_id', $u->id)->where('title', $title)->count();
    }

    // ------------------------------------------------------------------ bookings

    public function test_future_booking_cannot_be_closed_and_closing_happens_once(): void
    {
        $u = $this->customer();
        $b = $this->confirmedBooking($u);
        $staff = $this->makeStaff(['administrator']);

        $this->asStaff($staff)->get(route('admin.ops.bookings'))->assertOk()->assertSee('appear once the consultation has started')->assertDontSee('value="no_show"', false);
        $this->asStaff($staff)->put(route('admin.ops.booking', $b->ref), ['status' => 'completed'])->assertSessionHasErrors('status');
        $this->assertSame('confirmed', DB::table('bookings')->find($b->id)->status);

        Carbon::setTestNow('2026-11-03 04:40:00');
        $this->asStaff($staff)->get(route('admin.ops.bookings'))->assertOk()->assertSee('value="no_show"', false)->assertSee('data-confirm="Mark this consultation as done?', false);
        $stale = DB::table('bookings')->find($b->id);
        app(Slots::class)->setOutcome($stale, 'completed', null, $staff);
        $this->assertSame('completed', DB::table('bookings')->find($b->id)->status);
        // A second (stale) click is refused and does not invite twice; a closed booking's link cannot be changed either
        $this->expectValidation(fn () => app(Slots::class)->setOutcome($stale, 'no_show', null, $staff), 'status');
        $this->assertSame('completed', DB::table('bookings')->find($b->id)->status);
        $this->assertSame(1, $this->notices($u, 'How was your experience?'));
        $this->asStaff($staff)->put(route('admin.ops.booking', $b->ref), ['meeting_link' => 'https://meet.example.com/late'])->assertSessionHasErrors('meeting_link');
        $this->assertSame(0, $this->notices($u, 'Your consultation link'));
    }

    public function test_staff_cannot_move_a_booking_the_customer_cancelled_meanwhile(): void
    {
        $u = $this->customer();
        $b = $this->confirmedBooking($u);
        app(Slots::class)->cancelByCustomer($b, $u);
        $this->expectValidation(fn () => app(Slots::class)->moveByStaff($b, '2026-11-02T14:00', null, $this->makeStaff(['administrator'])), 'start_local');
        $this->assertSame('cancelled', DB::table('bookings')->find($b->id)->status);
        $this->assertSame(0, DB::table('booking_units')->where('booking_id', $b->id)->count(), 'the slot stays free');
        $this->assertSame(0, $this->notices($u, 'Booking moved'));
    }

    public function test_bookings_page_handles_only_acharya_ji_hours_and_leave(): void
    {
        $staff = $this->makeStaff(['administrator']);
        $theirs = DB::table('availability_rules')->insertGetId(['resource_key' => 7, 'weekday' => 3, 'start_local' => '15:00', 'end_local' => '17:00', 'slot_minutes' => 45, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('availability_exceptions')->insert(['resource_key' => 7, 'date' => '2026-11-20', 'reason' => 'Practitioner away', 'created_at' => now(), 'updated_at' => now()]);

        $this->asStaff($staff)->get(route('admin.ops.bookings'))->assertOk()->assertDontSee('15:00–17:00')->assertDontSee('Practitioner away');
        $this->asStaff($staff)->delete(route('admin.ops.rule.delete', $theirs))->assertNotFound();
        $this->assertDatabaseHas('availability_rules', ['id' => $theirs]);

        // Overlapping hours are refused; adjacent hours are fine
        $this->asStaff($staff)->post(route('admin.ops.rule'), ['weekday' => 3, 'start_local' => '09:00', 'end_local' => '12:00', 'slot_minutes' => 30])->assertSessionHasNoErrors();
        $this->asStaff($staff)->post(route('admin.ops.rule'), ['weekday' => 3, 'start_local' => '11:00', 'end_local' => '13:00', 'slot_minutes' => 30])->assertSessionHasErrors('start_local');
        $this->asStaff($staff)->post(route('admin.ops.rule'), ['weekday' => 3, 'start_local' => '12:00', 'end_local' => '13:00', 'slot_minutes' => 30])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('availability_rules')->where('resource_key', 0)->count());

        // Leave on the same day as a practitioner's leave is allowed, audited, and can be removed again
        $this->asStaff($staff)->post(route('admin.ops.leave'), ['date' => '2026-11-20', 'reason' => 'Travel'])->assertSessionHasNoErrors();
        $this->asStaff($staff)->post(route('admin.ops.leave'), ['date' => '2026-11-20'])->assertSessionHasErrors('date');
        $this->assertDatabaseHas('audit_logs', ['action' => 'booking.leave_added']);
        $mine = DB::table('availability_exceptions')->where('resource_key', 0)->first();
        $this->assertArrayNotHasKey('2026-11-20', app(Slots::class)->available(30, 21));
        $this->asStaff($this->makeStaff(['fulfilment']))->delete(route('admin.ops.leave.delete', $mine->id))->assertForbidden();
        $this->asStaff($staff)->delete(route('admin.ops.leave.delete', $mine->id))->assertRedirect();
        $this->assertDatabaseMissing('availability_exceptions', ['id' => $mine->id]);
        $this->assertDatabaseHas('availability_exceptions', ['resource_key' => 7, 'date' => '2026-11-20']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'booking.leave_deleted']);
    }

    // ------------------------------------------------------------------ reports, palm, puja

    public function test_report_is_approved_and_announced_once(): void
    {
        $u = $this->customer();
        $j = $this->reportJob($u);
        $staff = $this->makeStaff(['fulfilment']);
        $text = ['tenth' => str_repeat('Tenth house text. ', 10), 'strengths' => str_repeat('Strengths text. ', 10)];

        app(ReportJobs::class)->save($j, $text, false, $staff);
        app(ReportJobs::class)->save($j, $text, false, $staff); // same draft twice in one second is fine
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'sections' => $text])->assertSessionHasNoErrors();
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'sections' => $text])->assertSessionHasErrors('sections');
        $this->expectValidation(fn () => app(ReportJobs::class)->save($j, $text, true, $staff), 'sections');
        $this->assertSame(1, $this->notices($u, 'Your report is ready'));
        $this->assertSame(1, $this->notices($u, 'How was your experience?'));
        $this->asStaff($staff)->get(route('admin.ops.report', $j->ref))->assertOk()->assertSee('Approved');
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.viewed']);
    }

    public function test_refunded_report_cannot_be_approved_and_can_be_cancelled(): void
    {
        $u = $this->customer();
        $j = $this->reportJob($u, 'in_preparation', 'refunded');
        $staff = $this->makeStaff(['fulfilment']);
        $this->asStaff($staff)->get(route('admin.ops.report', $j->ref))->assertOk()->assertSee('This order was refunded');
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'sections' => ['tenth' => str_repeat('a ', 40), 'strengths' => str_repeat('b ', 40)]])
            ->assertSessionHasErrors('sections');
        $this->assertSame(0, $this->notices($u, 'Your report is ready'));

        $this->asStaff($this->makeStaff(['content_author']))->post(route('admin.ops.report.cancel', $j->ref), ['reason' => 'Refunded'])->assertForbidden();
        $this->asStaff($staff)->post(route('admin.ops.report.cancel', $j->ref), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->asStaff($staff)->post(route('admin.ops.report.cancel', $j->ref), ['reason' => 'Order refunded at your request.'])->assertSessionHasNoErrors();
        $this->asStaff($staff)->post(route('admin.ops.report.cancel', $j->ref), ['reason' => 'Again'])->assertSessionHasErrors('reason');
        $this->assertSame('cancelled', DB::table('report_jobs')->find($j->id)->status);
        $this->assertSame(1, $this->notices($u, 'Report cancelled'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.cancelled']);
        $this->actingAs($u)->get(route('account.reports.show', $j->ref))->assertOk()->assertSee('was cancelled');
        $this->actingAs($u)->get(route('account.reports.index'))->assertOk()->assertSee('Cancelled');

        // Completed reports cannot be cancelled
        $done = $this->reportJob($u, 'completed');
        $this->asStaff($staff)->post(route('admin.ops.report.cancel', $done->ref), ['reason' => 'x'])->assertSessionHasErrors('reason');
    }

    public function test_palm_reading_is_completed_once_and_cancel_deletes_checkout_photos(): void
    {
        $u = $this->customer();
        $r = $this->palmReading($u);
        $staff = $this->makeStaff(['fulfilment']);
        $sections = ['sections' => ['overview' => str_repeat('Overview of the hands. ', 5), 'guidance' => str_repeat('Guidance text. ', 5)]];

        $this->asStaff($staff)->get(route('admin.palm.show', $r->ref))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'palm.viewed']);
        $this->asStaff($staff)->post(route('admin.palm.report', $r->ref), ['action' => 'complete'] + $sections)->assertSessionHasNoErrors();
        $this->expectValidation(fn () => app(PalmReadings::class)->saveReport($r, $sections['sections'], true, $staff), 'overview');
        $this->assertSame(1, $this->notices($u, 'Your palmistry report is ready'));

        $open = $this->palmReading($u, 'awaiting_photos');
        $this->asStaff($staff)->post(route('admin.palm.cancel', $open->ref), ['reason' => 'No photos were sent.'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', DB::table('palm_readings')->find($open->id)->status);
        Storage::disk('local')->assertMissing($open->left_photo);
        Storage::disk('local')->assertMissing(dirname($open->left_photo));
        $this->actingAs($u)->get(route('account.palm.show', $open->ref))->assertOk()->assertSee('was cancelled');
        $this->asStaff($staff)->post(route('admin.palm.cancel', $r->ref), ['reason' => 'x'])->assertSessionHasErrors('reason');
    }

    public function test_palm_retention_purge_deletes_photos_sent_at_checkout_and_orphans(): void
    {
        $u = $this->customer();
        $r = $this->palmReading($u, 'completed');
        DB::table('palm_readings')->where('id', $r->id)->update(['completed_at' => now()->subDays(200)]);
        $this->assertSame(1, app(PalmReadings::class)->purgeOldPhotos());
        Storage::disk('local')->assertMissing($r->left_photo);
        Storage::disk('local')->assertMissing($r->right_photo);

        // Left behind by an earlier purge: not referenced any more, older than two days
        Storage::disk('local')->put('palm/pending/OLD/left.jpg', 'x');
        touch(Storage::disk('local')->path('palm/pending/OLD/left.jpg'), now()->subDays(3)->getTimestamp());
        $kept = $this->palmReading($u);
        touch(Storage::disk('local')->path($kept->left_photo), now()->subDays(3)->getTimestamp());
        $this->artisan('arj:palm-purge-orphans')->assertSuccessful();
        Storage::disk('local')->assertMissing('palm/pending/OLD/left.jpg');
        Storage::disk('local')->assertExists($kept->left_photo);
    }

    public function test_puja_transitions_happen_once_and_refunded_puja_is_not_delivered(): void
    {
        $u = $this->customer();
        $staff = $this->makeStaff(['fulfilment']);
        $offering = Offering::where('slug', 'puja-rituals')->first();
        $o = $this->order($u);
        $mk = fn (string $status) => DB::table('puja_bookings')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $o->id, 'offering_id' => $offering->id,
            'status' => $status, 'location' => 'online', 'created_at' => now(), 'updated_at' => now()]);
        $b = DB::table('puja_bookings')->find($mk('performed'));
        app(PujaBookings::class)->complete($b, $staff);
        $this->expectValidation(fn () => app(PujaBookings::class)->complete($b, $staff), 'status');
        $this->assertSame(1, $this->notices($u, 'Your puja has been performed'));

        DB::table('puja_bookings')->where('id', $b->id)->delete();
        $s = DB::table('puja_bookings')->find($mk('scheduled'));
        $this->asStaff($staff)->get(route('admin.ops.puja', $s->ref))->assertOk()->assertSee('id="pf-note"', false);
        app(PujaBookings::class)->markPerformed($s, [UploadedFile::fake()->image('a.jpg', 800, 600)], null, null, $staff);
        $this->expectValidation(fn () => app(PujaBookings::class)->markPerformed($s, [UploadedFile::fake()->image('b.jpg', 800, 600)], null, null, $staff), 'photos');
        $this->assertCount(1, json_decode(DB::table('puja_bookings')->find($s->id)->evidence, true)['photos']);
        $this->assertCount(1, Storage::disk('local')->allFiles('puja/'.$s->ref), 'the photos of the refused second upload are removed');
        $this->assertSame(1, $this->notices($u, 'Puja performed — photos added'));

        DB::table('orders')->where('id', $o->id)->update(['status' => 'refunded']);
        $p = DB::table('puja_bookings')->find($s->id);
        $this->expectValidation(fn () => app(PujaBookings::class)->complete($p, $staff), 'status');
        $this->asStaff($staff)->get(route('admin.ops.puja', $p->ref))->assertOk()->assertSee('This order was refunded')->assertSee(substr($o->ref, -10));
        $this->assertTrue(app(PujaBookings::class)->cancelForOrder($o->id));
        $this->assertFalse(app(PujaBookings::class)->cancelForOrder($o->id));
        $this->assertSame('cancelled', DB::table('puja_bookings')->find($s->id)->status);
    }

    // ------------------------------------------------------------------ privacy

    public function test_refunded_work_does_not_block_deletion_but_paid_work_waiting_for_the_customer_does(): void
    {
        $u = $this->customer();
        $waiting = $this->reportJob($u, 'awaiting_details');
        $palm = $this->palmReading($u, 'awaiting_photos');
        $refunded = $this->reportJob($u, 'in_preparation', 'refunded');
        // Paid work still waiting for birth details or palm photos would be lost without a refund: it blocks.
        $this->assertSame([
            'A report you paid for is waiting for your birth details. Send them, or ask support to cancel and refund it, before deleting your account.',
            'A palm reading you paid for is waiting for your palm photos. Upload them, or ask support to cancel and refund it, before deleting your account.',
        ], app(PrivacyService::class)->blockers($u));
        $this->assertSame('blocked', app(PrivacyService::class)->delete($u)->status);
        $this->assertSame('awaiting_details', DB::table('report_jobs')->find($waiting->id)->status);
        DB::table('orders')->whereIn('id', [$waiting->order_id, $palm->order_id])->update(['status' => 'refunded']);
        $this->assertSame([], app(PrivacyService::class)->blockers($u));

        $busy = $this->reportJob($u);
        $this->assertSame(['A report you paid for is still being prepared.'], app(PrivacyService::class)->blockers($u));
        app(ReportJobs::class)->cancel($busy, 'Customer asked to stop.', $this->makeStaff(['fulfilment']));
        $this->assertSame([], app(PrivacyService::class)->blockers($u->fresh()));

        $this->assertSame('completed', app(PrivacyService::class)->delete($u->fresh())->status);
        $this->assertSame(['cancelled', 'cancelled'], [DB::table('report_jobs')->find($waiting->id)->status, DB::table('report_jobs')->find($refunded->id)->status]);
        $this->assertSame(0, DB::table('palm_readings')->where('user_id', $u->id)->where('status', '!=', 'cancelled')->count());
    }

    public function test_account_deletion_removes_personal_data_everywhere_but_keeps_order_amounts(): void
    {
        $phone = '+919812345678';
        $u = $this->customer($phone);
        $palm = $this->palmReading($u, 'completed');
        $job = $this->reportJob($u, 'completed');
        DB::table('report_jobs')->where('id', $job->id)->update(['delivery' => Crypt::encryptString(json_encode(['name' => 'Seeker', 'address' => '12 MG Road']))]);
        $reportOrder = $this->order($u, ['details' => ['kind' => 'report', 'report' => ['question' => 'Will I marry?', 'delivery' => ['address' => '12 MG Road, Patna']]]]);
        $b = $this->confirmedBooking($u);
        DB::table('bookings')->where('id', $b->id)->update(['status' => 'completed', 'moved_note' => 'See you at home, 12 MG Road']);
        $contact = DB::table('whatsapp_contacts')->insertGetId(['phone_e164' => $phone, 'name' => 'Seeker WA', 'notes' => 'Prefers Hindi', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('whatsapp_messages')->insert(['contact_id' => $contact, 'direction' => 'in', 'provider' => 'cloud', 'body' => 'My birth date is 1 Jan 1990', 'created_at' => now()]);
        $other = DB::table('whatsapp_contacts')->insertGetId(['phone_e164' => '+919800000000', 'name' => 'Someone else', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('enquiries')->insert(['ref' => (string) Str::ulid(), 'user_id' => null, 'source' => 'whatsapp', 'name' => 'Guest Seeker', 'phone_e164' => $phone, 'message' => 'Call me',
            'whatsapp_answers' => json_encode(['birth_place' => 'Patna']), 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('puja_requests')->insert(['ref' => (string) Str::ulid(), 'user_id' => null, 'name' => 'Guest Seeker', 'phone_e164' => $phone, 'puja_type' => 'Satyanarayan', 'mode' => 'home',
            'address' => '12 MG Road', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        Carbon::setTestNow('2026-11-04 03:00:00');

        $res = app(PrivacyService::class)->delete($u);
        $this->assertSame('completed', $res->status);

        Storage::disk('local')->assertMissing($palm->left_photo);
        Storage::disk('local')->assertMissing($palm->right_photo);
        $this->assertNull(DB::table('report_jobs')->find($job->id)->delivery);
        $snap = json_decode(DB::table('orders')->find($reportOrder->id)->snapshot, true);
        $this->assertArrayNotHasKey('details', $snap);
        $this->assertSame('career-report', $snap['offering']['slug'], 'what was bought is kept');
        $this->assertSame(100000, (int) DB::table('orders')->find($reportOrder->id)->subtotal_minor, 'amounts are kept');
        $this->assertNull(DB::table('bookings')->find($b->id)->moved_note);
        $this->assertDatabaseMissing('whatsapp_contacts', ['id' => $contact]);
        $this->assertSame(0, DB::table('whatsapp_messages')->where('contact_id', $contact)->count());
        $this->assertDatabaseHas('whatsapp_contacts', ['id' => $other]);
        $this->assertSame(0, DB::table('enquiries')->where('phone_e164', $phone)->count());
        $this->assertSame(0, DB::table('enquiries')->whereNotNull('whatsapp_answers')->count());
        $this->assertSame(0, DB::table('puja_requests')->where('phone_e164', $phone)->orWhere('address', '12 MG Road')->count());
        $steps = json_decode($res->steps, true);
        $this->assertContains('checkout details (addresses, questions, sankalp) removed from orders', $steps);
        $this->assertContains('WhatsApp chats deleted (1)', $steps);
    }

    public function test_deletion_runs_only_from_a_deletion_request_and_deleted_accounts_stay_deleted(): void
    {
        $u = $this->customer();
        $owner = $this->makeStaff(['owner']);
        $export = DB::table('privacy_requests')->insertGetId(['ref' => $ref = (string) Str::ulid(), 'user_id' => $u->id, 'type' => 'export', 'status' => 'completed', 'case_status' => 'closed',
            'created_at' => now(), 'updated_at' => now()]);
        $this->asStaff($owner)->get(route('admin.privacy.show', $ref))->assertOk()->assertDontSee('Run deletion');
        $this->asStaff($owner)->post(route('admin.privacy.delete', $ref), ['confirm' => 'DELETE'])->assertNotFound();
        $this->assertSame('active', $u->fresh()->status);
        $this->assertNotNull($export);

        app(PrivacyService::class)->delete($u);
        $gone = $u->fresh();
        $this->assertSame('anonymized', $gone->status);
        $this->asStaff($owner)->get(route('admin.customers.show', $gone))->assertOk()->assertSee('cannot be reactivated')->assertDontSee('Reactivate');
        $this->asStaff($owner)->put(route('admin.customers.status', $gone), ['status' => 'active', 'reason' => 'Mistake'])->assertSessionHasErrors('reason');
        $this->assertSame('anonymized', $gone->fresh()->status);
    }

    // ------------------------------------------------------------------ smaller checks

    public function test_staff_typed_review_needs_a_second_person_and_exports_follow_the_filter(): void
    {
        $publisher = $this->makeStaff(['content_publisher']);
        $this->asStaff($publisher)->post(route('admin.reviews.store'), ['rating' => 5, 'body' => 'Very helpful consultation, thank you.', 'display_name' => 'R. K.',
            'permission_note' => 'WhatsApp message, 2 Nov 2026'])->assertSessionHasNoErrors();
        $r = DB::table('reviews')->first();
        $this->assertSame($publisher->id, (int) $r->created_by);
        $this->asStaff($publisher)->post(route('admin.reviews.moderate', $r->ref), ['action' => 'approve'])->assertSessionHasErrors('action');
        $this->asStaff($this->makeStaff(['content_reviewer']))->post(route('admin.reviews.moderate', $r->ref), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', DB::table('reviews')->find($r->id)->status);

        foreach (['justdial' => 'From Justdial', 'website' => 'From the website'] as $source => $name) {
            DB::table('enquiries')->insert(['ref' => (string) Str::ulid(), 'source' => $source, 'name' => $name, 'phone_e164' => '+919800000001', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        }
        $csv = $this->asStaff($this->makeStaff(['administrator']))->get(route('admin.enquiries.export', ['status' => 'all', 'source' => 'justdial']))->assertOk()->streamedContent();
        $this->assertStringContainsString('From Justdial', $csv);
        $this->assertStringNotContainsString('From the website', $csv);
    }

    public function test_supplier_authorisation_can_be_viewed_and_is_replaced(): void
    {
        $staff = $this->makeStaff(['administrator']);
        $pdf = fn () => UploadedFile::fake()->createWithContent('auth.pdf', "%PDF-1.4\n%test\n");
        $this->asStaff($staff)->post(route('admin.ops.supplier'), ['kind' => 'temple', 'name' => 'Test Temple', 'authorization' => $pdf()])->assertSessionHasNoErrors();
        $s = DB::table('suppliers')->first();
        $this->asStaff($staff)->get(route('admin.ops.suppliers'))->assertOk()->assertSee(route('admin.ops.supplier.authorization', $s->ref));
        $this->asStaff($staff)->get(route('admin.ops.supplier.authorization', $s->ref))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseHas('audit_logs', ['action' => 'supplier.authorization_viewed']);
        $this->asStaff($this->makeStaff(['fulfilment']))->get(route('admin.ops.supplier.authorization', $s->ref))->assertForbidden();

        $this->asStaff($staff)->post(route('admin.ops.supplier'), ['id' => $s->id, 'kind' => 'temple', 'name' => 'Test Temple', 'authorization' => $pdf()])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($s->authorization_doc);
        Storage::disk('local')->assertExists(DB::table('suppliers')->find($s->id)->authorization_doc);
    }

    private function expectValidation(callable $fn, string $field): void
    {
        try {
            $fn();
            $this->fail('Expected a validation error on '.$field);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }
}
