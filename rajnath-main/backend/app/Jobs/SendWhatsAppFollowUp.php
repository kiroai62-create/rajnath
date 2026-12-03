<?php

namespace App\Jobs;

use App\Domain\WhatsApp\FollowUps;
use App\Models\Enquiry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends the WhatsApp follow-up for a new enquiry in the background. */
class SendWhatsAppFollowUp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $enquiryId) {}

    public function handle(FollowUps $followUps): void
    {
        if ($e = Enquiry::find($this->enquiryId)) {
            $followUps->enquiry($e);
        }
    }
}
