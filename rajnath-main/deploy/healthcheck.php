<?php

// Container healthchecks for the queue workers and the scheduler (docker-compose.yml). Exit 0 = healthy.
//   arj-healthcheck scheduler   the scheduler wrote its heartbeat in the last 5 minutes
//   arj-healthcheck queue       the default worker ran the probe job in the last 40 minutes
//                               (a broadcast or site scan can keep it busy for up to 30 minutes)
//   arj-healthcheck deps        Redis and the database answer (the "ai" worker has no probe job)
// Heartbeats stop while the site is in maintenance mode, so the containers show "unhealthy" then.

use App\Http\Controllers\Admin\HealthController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? '';
try {
    require '/var/www/backend/vendor/autoload.php';
    $app = require '/var/www/backend/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    switch ($mode) {
        case 'scheduler':
            $beat = Cache::get(HealthController::HEARTBEAT);
            $ok = $beat && time() - strtotime((string) $beat) < 300;
            break;
        case 'queue':
            $beat = (int) Cache::get(HealthController::QUEUE_HEARTBEAT);
            $ok = $beat > 0 && time() - $beat < 2400;
            break;
        case 'deps':
            Cache::get('healthcheck.probe');
            DB::select('select 1');
            $ok = true;
            break;
        default:
            fwrite(STDERR, "usage: arj-healthcheck scheduler|queue|deps\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
exit($ok ? 0 : 1);
