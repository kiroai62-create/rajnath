<?php

namespace App\Jobs;

use App\Domain\WhatsApp\WhatsAppBot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Replies to one incoming WhatsApp message in the background (the webhook answers Meta / the sidecar at once). */
class HandleWhatsAppInbound implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $messageId) {}

    public function handle(WhatsAppBot $bot): void
    {
        $bot->handle($this->messageId);
    }
}
