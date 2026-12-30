<?php

namespace App\Jobs;

use App\Domain\Reports\ReportDrafter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes the AI first draft of one report in the background: automatically when the customer's details arrive,
 * or when staff press "Write with AI" (then with the AI and model they chose; the others stay as fallbacks).
 */
class DraftReportWithAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1500;

    /** Defaults keep jobs queued by an earlier version (job id only) working. */
    public ?string $provider = null;

    public ?string $model = null;

    public function __construct(public int $jobId, ?string $provider = null, ?string $model = null)
    {
        $this->provider = $provider;
        $this->model = $model;
    }

    public function handle(ReportDrafter $drafter): void
    {
        $drafter->draftAndNotify($this->jobId, $this->provider, $this->model);
    }
}
