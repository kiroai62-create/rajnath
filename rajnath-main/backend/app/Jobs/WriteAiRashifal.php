<?php

namespace App\Jobs;

use App\Domain\Content\RashifalWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Started when a working AI key is saved: writes the Rashifal for the current periods with AI
 * straight away (replacing the built-in engine readings) instead of waiting for the hourly
 * schedule. Each run makes a couple of AI calls and queues the next run until nothing is left.
 */
class WriteAiRashifal implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** One AI call per run (up to 180 s per request, two attempts, several providers) fits easily. */
    public int $timeout = 900;

    public function __construct(public int $round = 1)
    {
        $this->onQueue('ai');
    }

    public function handle(RashifalWriter $writer): void
    {
        if (! $writer->enabled()) {
            return;
        }
        $written = $writer->ensureCurrent(null, 1, microtime(true) + $this->timeout - 120);
        if ($this->round >= 40) {
            return;
        }
        if ($written > 0) {
            self::dispatch($this->round + 1);
        } elseif ($writer->skippedBusy) {
            self::dispatch($this->round + 1)->delay(now()->addMinutes(5));   // the hourly run is writing; look again later
        }
    }
}
