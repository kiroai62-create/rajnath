<?php

namespace App\Jobs;

use App\Domain\Palmistry\PalmDrafter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes the AI first draft of one palm reading in the background: automatically when the photos arrive, or when
 * staff press "Write with AI" (then with the AI and model they chose; the others stay as fallbacks).
 */
class DraftPalmWithAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /** Defaults keep jobs queued by an earlier version (reading id only) working. */
    public ?string $provider = null;

    public ?string $model = null;

    public bool $rewrite = false;

    public function __construct(public int $readingId, ?string $provider = null, ?string $model = null, bool $rewrite = false)
    {
        $this->provider = $provider;
        $this->model = $model;
        $this->rewrite = $rewrite;
    }

    public function handle(PalmDrafter $drafter): void
    {
        $drafter->draftAndNotify($this->readingId, $this->provider, $this->model, $this->rewrite);
    }
}
