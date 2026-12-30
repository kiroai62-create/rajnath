<?php

use App\Domain\Analytics\ToolHistory;
use App\Domain\Assistant\AiUsage;
use App\Domain\Assistant\Assistant;
use App\Domain\Booking\Slots;
use App\Domain\Content\GocharRashifal;
use App\Domain\Content\RashifalWriter;
use App\Domain\Identity\Otp\OtpService;
use App\Domain\Palmistry\PalmReadings;
use App\Domain\Payments\PaymentReminders;
use App\Domain\Payments\Reconciler;
use App\Domain\Payments\ServiceDetails;
use App\Domain\Practitioners\Payouts;
use App\Domain\Practitioners\RazorpayX;
use App\Domain\Store\Shiprocket;
use App\Domain\WhatsApp\FollowUps;
use App\Domain\WhatsApp\LeadFollowUps;
use App\Http\Controllers\Admin\HealthController;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Payment reconciliation + ledger invariant check (needs `php artisan schedule:work` or cron).
// withoutOverlapping(N): the lock expires after N minutes (a little longer than the interval), so a run killed by a
// deploy or restart cannot leave the lock behind for the default 24 hours. onOneServer: money tasks never run twice
// even if a second scheduler is ever started.
Schedule::call(fn () => app(Reconciler::class)->run())->everyTenMinutes()->name('payments-reconcile')->withoutOverlapping(15)->onOneServer();
Schedule::command('queue:prune-failed --hours=720')->daily();
// Lead reminders on WhatsApp (Justdial and other leads), only between the allowed hours.
Schedule::call(fn () => app(LeadFollowUps::class)->run())->everyTenMinutes()->name('lead-follow-ups')->withoutOverlapping(15)->onOneServer();
// Expired app sign-ins (their push tokens go with them) and week-old sign-in codes (encrypted contact, IP).
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:05');
Schedule::call(fn () => OtpService::purgeOld())->dailyAt('03:07')->name('otp-retention');
// Queue heartbeat: the health page fails when the worker stops answering this probe.
Schedule::call(fn () => HealthController::probeQueue())->everyMinute()->name('queue-heartbeat')->withoutOverlapping(3);
Schedule::command('arj:analytics-prune')->dailyAt('03:10');
Schedule::command('arj:palm-purge-orphans')->dailyAt('03:25');   // palm photos from checkouts that were never paid
Schedule::call(fn () => ToolHistory::purgeUnverified() + AiUsage::purge())->dailyAt('03:15')->name('bot-runs-and-ai-log-retention');
Schedule::command('arj:geoip-import --force')->monthlyOn(3, '04:20');
Schedule::call(fn () => app(PalmReadings::class)->purgeOldPhotos() + ServiceDetails::purgeUnpaid())->dailyAt('03:30')->name('palm-photo-retention');
Schedule::call(fn () => app(Slots::class)->expireHolds())->everyMinute()->name('booking-holds')->withoutOverlapping(3);
Schedule::call(fn () => app(Slots::class)->sendReminders())->everyTenMinutes()->name('booking-reminders')->withoutOverlapping(15);
Schedule::call(fn () => app(Payouts::class)->release())->dailyAt('02:00')->name('earnings-release')->onOneServer();
Schedule::call(fn () => app(Assistant::class)->purge())->dailyAt('03:45')->name('assistant-retention');
// Heartbeat for Admin › Operational health, and provider status polling (webhook fallbacks).
Schedule::call(fn () => Cache::forever(HealthController::HEARTBEAT, now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat');
Schedule::call(fn () => app(Shiprocket::class)->sync())->hourly()->name('courier-tracking')->withoutOverlapping(70);
Schedule::call(fn () => app(RazorpayX::class)->sync())->everyFifteenMinutes()->name('razorpayx-payouts')->withoutOverlapping(20)->onOneServer();

// WhatsApp follow-ups: unpaid bookings (30–90 min old) and paid reports still waiting for birth details.
// Bookings left before paying: reminders after 2 and 5 hours (app, email, WhatsApp).
Schedule::call(fn () => app(PaymentReminders::class)->run())->everyTenMinutes()->name('payment-reminders')->withoutOverlapping(15)->onOneServer();
Schedule::call(fn () => app(FollowUps::class)->reportDetailsMissing())->hourlyAt(25)->name('whatsapp-report-details')->withoutOverlapping(70);

// AI Rashifal: keeps the current (and next) day, week, month and year written from the real transits.
Schedule::call(fn () => app(RashifalWriter::class)->ensureCurrent())->hourlyAt(17)->name('rashifal-writer')->withoutOverlapping(30);
// Built-in Rashifal from the ephemeris (no AI key needed): fills whatever the AI writer has not written.
Schedule::call(fn () => app(GocharRashifal::class)->ensureCurrent())->hourlyAt(47)->name('rashifal-engine')->withoutOverlapping(30);

Artisan::command('arj:engine-rashifal', function () {
    $this->info('Built-in Rashifal readings written: '.app(GocharRashifal::class)->ensureCurrent());
})->purpose('Write any missing Rashifal for the current periods from the ephemeris (no AI key needed)');

Artisan::command('arj:write-rashifal {--calls=40 : Most AI calls in this run}', function () {
    $w = app(RashifalWriter::class);
    if (! $w->enabled()) {
        $this->error('Turn on the AI assistant with at least one provider key in Admin › AI assistant first.');

        return 1;
    }
    $this->info('Rashifal readings written: '.$w->ensureCurrent(null, (int) $this->option('calls')));

    return 0;
})->purpose('Write any missing Rashifal for the current periods with AI');
