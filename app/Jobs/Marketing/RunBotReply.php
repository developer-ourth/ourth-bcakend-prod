<?php

namespace App\Jobs\Marketing;

use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsAppBot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The WhatsApp bot's answer to one incoming message, off the webhook's request. */
class RunBotReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $contactId, public int $messageId, public bool $isFirstMessage, public ?int $linkWelcomeId = null) {}

    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(WhatsAppBot $bot): void
    {
        $contact = MarketingContact::find($this->contactId);
        $message = MarketingMessage::find($this->messageId);

        if ($contact && $message) {
            $bot->handle($contact, $message, $this->isFirstMessage, $this->linkWelcomeId);
        }
    }
}
