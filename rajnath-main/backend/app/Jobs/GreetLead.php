<?php

namespace App\Jobs;

use App\Domain\WhatsApp\FollowUps;
use App\Domain\WhatsApp\LeadFollowUps;
use App\Domain\WhatsApp\LeadIntake;
use App\Models\Enquiry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * First WhatsApp message to a new lead (written by the AI for what they asked, or the fixed greeting), then the
 * automatic reminders are planned. From the first reply on, the WhatsApp assistant handles the conversation.
 */
class GreetLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $enquiryId, public bool $greet = true) {}

    public function handle(FollowUps $followUps, LeadFollowUps $leads): void
    {
        $e = Enquiry::with('offering.translations')->find($this->enquiryId);
        if (! $e || $e->last_contacted_at || ! in_array($e->status, Enquiry::OPEN, true)) {
            return;
        }
        $greeted = $this->greet && (bool) rescue(fn () => $followUps->lead($e, LeadIntake::SOURCES[$e->source] ?? 'Other'), false, true);
        $leads->start($e, $greeted);
    }
}
