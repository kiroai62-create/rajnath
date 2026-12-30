<?php

namespace App\Jobs;

use App\Domain\Palmistry\PalmDrafter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes the AI first draft of one palm reading in the background: automatically when the photos arrive, or when
 * staff press "Write with AI" (then with the AI and model they chose; the others stay as fallbacks).
 * Runs on the "ai" queue, at most one per reading, and stops well before its timeout; failed() records a kill.
 */
class DraftPalmWithAi implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const TIMEOUT = 900;

    public const MARGIN = 120;

    public int $tries = 1;

    public int $timeout = self::TIMEOUT;

    public int $uniqueFor = self::TIMEOUT + 300;

    /** Defaults keep jobs queued by an earlier version (reading id only) working. */
    public ?string $provider = null;

    public ?string $model = null;

    public bool $rewrite = false;

    /** Token of the busy marker this run owns (null for older payloads). */
    public ?string $token = null;

    /** content_version of the reading when the draft was asked for. */
    public ?int $seenVersion = null;

    public function __construct(public int $readingId, ?string $provider = null, ?string $model = null, bool $rewrite = false, ?string $token = null, ?int $seenVersion = null)
    {
        $this->provider = $provider;
        $this->model = $model;
        $this->rewrite = $rewrite;
        $this->token = $token;
        $this->seenVersion = $seenVersion;
        $this->onQueue('ai');
    }

    public function uniqueId(): string
    {
        return 'palm-'.$this->readingId;
    }

    public function handle(PalmDrafter $drafter): void
    {
        $drafter->draftAndNotify($this->readingId, $this->provider, $this->model, $this->rewrite, $this->token, $this->seenVersion, microtime(true) + $this->timeout - self::MARGIN);
    }

    public function failed(?Throwable $e): void
    {
        $r = DB::table('palm_readings')->find($this->readingId);
        if ($r && in_array($r->status, ['submitted', 'in_review'], true)) {
            PalmDrafter::recordFailure($r, 'The AI draft stopped before it finished ('.mb_substr($e?->getMessage() ?: 'timed out', 0, 150).').');
        }
        PalmDrafter::release($this->readingId, $this->token);
    }
}
