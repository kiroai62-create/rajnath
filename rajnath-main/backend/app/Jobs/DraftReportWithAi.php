<?php

namespace App\Jobs;

use App\Domain\Reports\ReportDrafter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Writes the AI draft of one report job in the background (it can take a minute). */
class DraftReportWithAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(public int $jobId) {}

    public function handle(ReportDrafter $drafter): void
    {
        $drafter->draftAndNotify($this->jobId);
    }
}
