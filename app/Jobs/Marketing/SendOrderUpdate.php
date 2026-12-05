<?php

namespace App\Jobs\Marketing;

use App\Models\Order;
use App\Services\Marketing\AutomatedMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** WhatsApp order update (confirmed / shipped / delivered) as an approved template. */
class SendOrderUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $orderId, public string $status) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(AutomatedMessages $messages): void
    {
        if ($order = Order::find($this->orderId)) {
            $messages->orderUpdate($order, $this->status);
        }
    }
}
