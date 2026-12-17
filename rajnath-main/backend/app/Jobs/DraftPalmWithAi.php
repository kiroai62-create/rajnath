<?php

namespace App\Jobs;

use App\Domain\Palmistry\PalmDrafter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Writes the AI first draft of one palm reading in the background. */
class DraftPalmWithAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $readingId) {}

    public function handle(PalmDrafter $drafter): void
    {
        $drafter->draftAndNotify($this->readingId);
    }
}
