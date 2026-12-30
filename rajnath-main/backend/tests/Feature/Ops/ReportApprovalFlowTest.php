<?php

namespace Tests\Feature\Ops;

use App\Domain\Payments\Checkout;
use App\Domain\Reports\ReportJobs;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** A report reaches the customer only after Acharya Ji approves it; his own note is kept; the order shows the stage. */
class ReportApprovalFlowTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    private function job(User $u): object
    {
        $orderId = DB::table('orders')->insertGetId(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'kind' => 'service', 'status' => 'paid', 'subtotal_minor' => 100000,
            'payable_minor' => 100000, 'wallet_applied_minor' => 0, 'currency' => 'INR', 'idempotency_key' => 'k'.Str::random(8), 'paid_at' => now(),
            'snapshot' => json_encode(['offering' => ['slug' => 'career-report', 'title' => 'Career Report', 'family' => 'report'], 'variant' => ['name' => 'PDF']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('report_jobs')->insert(['ref' => (string) Str::ulid(), 'user_id' => $u->id, 'order_id' => $orderId, 'offering_slug' => 'career-report', 'status' => 'in_preparation',
            'chart' => json_encode(['charts' => []]), 'subjects' => json_encode([['name' => 'Ravi', 'birth_date' => '1990-05-14', 'birth_time' => '10:30', 'place' => ['label' => 'Patna, Bihar, India']]]), 'language' => 'en', 'ai_drafted_at' => now(),
            'sections' => json_encode(['tenth' => str_repeat('Tenth house text. ', 20), 'strengths' => str_repeat('Strengths text. ', 20)]), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('report_jobs')->where('order_id', $orderId)->first();
    }

    public function test_customer_sees_nothing_until_approval_and_is_told_after(): void
    {
        $this->syncRbac();
        $u = User::factory()->create();
        $j = $this->job($u);
        $order = DB::table('orders')->find($j->order_id);
        $this->assertSame('review', Checkout::workStatus($order)['state']);
        $this->actingAs($u)->get(route('account.reports.show', $j->ref))->assertOk()->assertDontSee('Tenth house text');
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $u->id, 'title' => 'Your report is ready']);

        $staff = $this->makeStaff(['owner']);
        $this->asStaff($staff)->get(route('admin.ops.report', $j->ref))->assertOk()->assertSee(ReportJobs::NOTE_TITLE)->assertSee('Approve &amp; send', false);
        $sections = [ReportJobs::NOTE => 'Ravi ji, keep faith; Saturn supports you from March.', 'tenth' => str_repeat('Tenth house text. ', 20), 'strengths' => str_repeat('Strengths text. ', 20)];
        // An AI-drafted report with empty sections is not sent by accident: staff must confirm it.
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'sections' => $sections])->assertSessionHasErrors('sections');
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $u->id, 'title' => 'Your report is ready']);
        $this->asStaff($staff)->post(route('admin.ops.report.save', $j->ref), ['action' => 'complete', 'allow_empty' => '1', 'sections' => $sections])->assertRedirect();

        $this->assertDatabaseHas('user_notifications', ['user_id' => $u->id, 'title' => 'Your report is ready']);
        $this->assertSame('ready', Checkout::workStatus(DB::table('orders')->find($j->order_id))['state']);
        $this->assertNotNull(DB::table('report_jobs')->find($j->id)->approved_at);
        $this->flushSession();
        $this->actingAs($u)->get(route('account.reports.show', $j->ref))->assertOk()->assertSee('Saturn supports you from March')->assertSee('Tenth house text');
    }
}
