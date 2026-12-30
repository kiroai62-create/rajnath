<?php

namespace App\Console\Commands;

use App\Domain\Palmistry\PalmReadings;
use Illuminate\Console\Command;

/** One-off: deletes palm photos under palm/pending/ that were left behind by earlier purges and account deletions. */
class PalmPurgeOrphans extends Command
{
    protected $signature = 'arj:palm-purge-orphans';

    protected $description = 'Delete palm photos under palm/pending/ that no reading or open order uses any more.';

    public function handle(PalmReadings $palm): int
    {
        $this->info('Deleted '.$palm->purgeOrphanedPendingPhotos().' orphaned palm photo file(s).');

        return self::SUCCESS;
    }
}
