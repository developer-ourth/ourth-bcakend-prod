<?php

namespace App\Jobs\Marketing;

use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsAppCloud;
use App\Services\Marketing\WhatsAppRateLimited;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one queued campaign message. Recipients who unsubscribed after the
 * campaign was launched are skipped.
 */
class SendMarketingMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $messageId) {}

    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(WhatsAppCloud $whatsapp): void
    {
        $message = MarketingMessage::with('contact')->find($this->messageId);

        if (! $message || $message->status !== 'queued') {
            return;
        }

        if (! $message->contact?->isSubscribed()) {
            $message->forceFill(['status' => 'failed', 'error' => 'Contact unsubscribed', 'failed_at' => now()])->save();

            return;
        }

        try {
            $whatsapp->deliver($message, $message->contact);
        } catch (WhatsAppRateLimited $e) {
            $message->touch();
            $this->release($this->backoff()[min($this->attempts() - 1, 3)]);
        }
    }

    public function failed(\Throwable $e): void
    {
        MarketingMessage::where('id', $this->messageId)->where('status', 'queued')
            ->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'failed_at' => now()]);
    }
}
