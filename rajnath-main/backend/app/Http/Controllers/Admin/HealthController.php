<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Assistant\AiProviders;
use App\Domain\Astro\Engine;
use App\Domain\Meetings\Meetings;
use App\Domain\Messaging\ProviderConfig;
use App\Domain\Notify\Fcm;
use App\Domain\Payments\Invoices;
use App\Domain\Payments\Razorpay;
use App\Domain\Practitioners\RazorpayX;
use App\Domain\Store\Shiprocket;
use App\Domain\WhatsApp\WhatsAppConfig;
use App\Http\Controllers\Controller;
use App\Support\Pdf\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Throwable;

/**
 * Admin › Operational health (AD-18): database, cache, storage and disk space, queue backlog and
 * failed jobs, scheduler heartbeat, astronomy engine, PDF printer, provider set-up, delivery
 * failures and open reconciliation findings. Read-only; needs health.view.
 */
class HealthController extends Controller
{
    public const HEARTBEAT = 'ops:scheduler:heartbeat';

    /** Unix time the queue worker last ran a probe job. */
    public const QUEUE_HEARTBEAT = 'ops:queue:heartbeat';

    /** Unix time the oldest unanswered probe job was queued. */
    public const QUEUE_PROBE = 'ops:queue:probe';

    public function __invoke(): View
    {
        $this->authorize('health.view');
        $checks = [];
        $add = function (string $name, callable $fn) use (&$checks) {
            try {
                [$state, $detail] = $fn();
            } catch (Throwable $e) {
                report($e);
                [$state, $detail] = ['fail', 'Error: '.mb_substr($e->getMessage(), 0, 160)];
            }
            $checks[] = ['name' => $name, 'state' => $state, 'detail' => $detail];
        };

        $add('Database', function () {
            DB::select('select 1');
            $files = count(glob(database_path('migrations/*.php')));
            $ran = DB::table('migrations')->count();

            return $ran >= $files ? ['ok', "Connected · $ran migrations applied"] : ['fail', ($files - $ran).' migrations not applied (run php artisan migrate)'];
        });
        $add('WhatsApp incoming messages', function () {
            $warn = app(WhatsAppConfig::class)->inboundWarning();

            return $warn ? ['warn', $warn] : ['ok', 'Incoming messages can be verified (or WhatsApp is not in Cloud mode)'];
        });
        $add('Cache', function () {
            Cache::put('health.probe', 1, 10);

            return Cache::get('health.probe') === 1 ? ['ok', 'Read and write work ('.config('cache.default').')'] : ['fail', 'Value not read back'];
        });
        $add('Storage and disk', function () {
            Storage::disk('local')->put('.health-probe', '1');
            Storage::disk('local')->delete('.health-probe');
            $free = @disk_free_space(storage_path());
            $total = @disk_total_space(storage_path());
            $pct = $free && $total ? (int) round($free * 100 / $total) : null;

            return [$pct !== null && $pct < 10 ? 'warn' : 'ok', 'Writable'.($free ? ' · '.round($free / 1073741824, 1).' GB free'.($pct !== null ? " ($pct%)" : '') : '')];
        });
        $add('Queue', fn () => $this->queueCheck());
        $add('Failed jobs (24 h)', function () {
            $n = DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count();

            return [$n > 0 ? 'warn' : 'ok', $n.' failed'];
        });
        $add('Scheduler', function () {
            $beat = Cache::get(self::HEARTBEAT);
            if (! $beat) {
                return ['fail', 'No heartbeat yet — cron must run php artisan schedule:run every minute'];
            }
            $age = now()->diffInSeconds(CarbonImmutable::parse($beat), true);

            return [$age > 180 ? 'fail' : 'ok', 'Last run '.CarbonImmutable::parse($beat)->tz('Asia/Kolkata')->format('d M, g:i:s A').' IST'];
        });
        $add('Astronomy engine', fn () => app(Engine::class)->available() ? ['ok', 'Swiss Ephemeris engine and data files found'] : ['fail', 'Engine or ephemeris files missing (engine/build.sh)']);
        $add('PDF printing', fn () => app(Pdf::class)->available() ? ['ok', 'Chromium found ('.config('pdf.binary').')'] : ['warn', 'Chromium not found — PDF downloads unavailable (set PDF_CHROME_BINARY)']);
        $add('Open reconciliation findings', function () {
            $crit = DB::table('reconciliation_findings')->whereNull('resolved_at')->where('severity', 'critical')->count();
            $all = DB::table('reconciliation_findings')->whereNull('resolved_at')->count();

            return [$crit ? 'fail' : ($all ? 'warn' : 'ok'), "$all open ($crit critical) — Finance"];
        });
        $add('Email and SMS deliveries (24 h)', function () {
            $failed = DB::table('provider_deliveries')->where('created_at', '>', now()->subDay())->where('status', 'failed')->count();
            $sent = DB::table('provider_deliveries')->where('created_at', '>', now()->subDay())->where('status', 'accepted')->count();

            return [$failed > 0 ? 'warn' : 'ok', "$sent accepted · $failed failed"];
        });

        $rzp = app(Razorpay::class);
        $cfg = app(ProviderConfig::class);
        $meet = app(Meetings::class);
        $providers = [
            'Email (SMTP)' => $cfg->mailConfigured(),
            'SMS' => $cfg->smsDriver() !== 'none',
            'Razorpay payments' => $rzp->configured() ? ($rzp->mode() === 'live' ? ($rzp->liveAllowed() ? 'Live' : 'Live keys, live off') : 'Test mode') : false,
            'GST invoices' => app(Invoices::class)->enabled(),
            'RazorpayX payouts' => app(RazorpayX::class)->configured(),
            'Shiprocket courier' => app(Shiprocket::class)->configured(),
            'Push (Firebase)' => app(Fcm::class)->configured(),
            'In-app calls (LiveKit)' => $meet->configured('livekit'),
            'AI assistant' => app(AiProviders::class)->available(),
        ];

        return view('admin.health', ['checks' => $checks, 'providers' => $providers,
            'failed' => DB::table('failed_jobs')->orderByDesc('id')->limit(10)->get(['uuid', 'queue', 'exception', 'failed_at']),
            'app' => ['Environment' => app()->environment(), 'Debug mode' => config('app.debug') ? 'ON — turn off in production' : 'off', 'PHP' => PHP_VERSION, 'Laravel' => app()->version(),
                'Time (IST)' => now('Asia/Kolkata')->format('d M Y, g:i A')]]);
    }

    /**
     * Queue check for the configured connection (Redis in production, also database): jobs waiting, age of the
     * oldest one, and whether a worker really runs jobs. A small probe job is queued; the worker writes
     * QUEUE_HEARTBEAT when it runs it. A probe left unanswered for 5 minutes means no worker is running.
     *
     * @return array{0: string, 1: string}
     */
    private function queueCheck(): array
    {
        $connection = (string) config('queue.default');
        if ($connection === 'sync') {
            return ['ok', 'Jobs run immediately (sync driver)'];
        }
        $queue = Queue::connection($connection);
        $pending = $queue->size();
        $oldest = method_exists($queue, 'creationTimeOfOldestPendingJob') ? $queue->creationTimeOfOldestPendingJob() : null;
        $age = $oldest ? max(0, now()->timestamp - (int) $oldest) : 0;
        $waiting = $pending.' waiting'.($oldest ? ' · oldest '.intdiv($age, 60).' min' : '')." ($connection)";

        $now = now()->timestamp;
        $probe = Cache::get(self::QUEUE_PROBE);
        $beat = Cache::get(self::QUEUE_HEARTBEAT);
        if (! $probe) {
            self::probeQueue();

            return [$age > 600 ? 'fail' : 'warn', $waiting.' · test job sent to the worker, reload in a minute'];
        }
        if (! $beat || $beat < $probe) {
            $wait = $now - (int) $probe;
            if ($wait > 300 && Cache::add(self::QUEUE_PROBE.':retry', 1, 300)) {
                self::probeQueue();
            }

            return $wait > 300 || $age > 600
                ? ['fail', $waiting.' · the worker has not run a job for '.intdiv($wait, 60).' min — is the queue worker running?']
                : ['ok', $waiting.' · test job sent '.$wait.' s ago'];
        }
        if ($now - (int) $probe > 60) {
            self::probeQueue();
        }

        return [$age > 600 ? 'fail' : 'ok', $waiting.' · worker ran a job '.intdiv($now - (int) $beat, 60).' min ago'.($age > 600 ? ' — is the queue worker keeping up?' : '')];
    }

    /**
     * Queues the probe job that proves a worker is running. While an earlier probe is unanswered its time is
     * kept, so calling this from the scheduler every minute still lets a stopped worker show up.
     */
    public static function probeQueue(): void
    {
        $probe = Cache::get(self::QUEUE_PROBE);
        $beat = Cache::get(self::QUEUE_HEARTBEAT);
        if (! $probe || ($beat && $beat >= $probe)) {
            Cache::forever(self::QUEUE_PROBE, now()->timestamp);
        }
        dispatch(static fn () => Cache::forever(HealthController::QUEUE_HEARTBEAT, now()->timestamp));
    }
}
