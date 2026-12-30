<?php

namespace App\Jobs;

use App\Domain\Reports\ReportDrafter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes the AI first draft of one report in the background: automatically when the customer's details arrive,
 * or when staff press "Write with AI" (then with the AI and model they chose; the others stay as fallbacks).
 * Runs on the "ai" queue (its own worker), at most one per report, and stops well before its timeout. If the
 * worker still kills it, failed() records the error, clears the busy marker and alerts the team.
 */
class DraftReportWithAi implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const TIMEOUT = 1500;

    /** The drafter stops this many seconds before the timeout (saving and alerts need a moment too). */
    public const MARGIN = 180;

    public int $tries = 1;

    public int $timeout = self::TIMEOUT;

    public int $uniqueFor = self::TIMEOUT + 300;

    /** Defaults keep jobs queued by an earlier version (job id only) working. */
    public ?string $provider = null;

    public ?string $model = null;

    /** Token of the busy marker this run owns (null for older payloads). */
    public ?string $token = null;

    /** content_version of the report when the draft was asked for. */
    public ?int $seenVersion = null;

    public function __construct(public int $jobId, ?string $provider = null, ?string $model = null, ?string $token = null, ?int $seenVersion = null)
    {
        $this->provider = $provider;
        $this->model = $model;
        $this->token = $token;
        $this->seenVersion = $seenVersion;
        $this->onQueue('ai');
    }

    public function uniqueId(): string
    {
        return 'report-'.$this->jobId;
    }

    public function handle(ReportDrafter $drafter): void
    {
        $drafter->draftAndNotify($this->jobId, $this->provider, $this->model, $this->token, $this->seenVersion, microtime(true) + $this->timeout - self::MARGIN);
    }

    /** Killed (timeout, worker crash) or failed outside the drafter: staff see why and are told. */
    public function failed(?Throwable $e): void
    {
        $job = DB::table('report_jobs')->find($this->jobId);
        if ($job && $job->status === 'in_preparation') {
            ReportDrafter::recordFailure($job, 'The AI draft stopped before it finished ('.mb_substr($e?->getMessage() ?: 'timed out', 0, 150).').');
        }
        ReportDrafter::release($this->jobId, $this->token);
    }
}
