<?php

namespace App\Console\Commands;

use App\Services\Marketing\AutomatedMessages;
use Illuminate\Console\Command;

class SendAbandonedCartReminders extends Command
{
    protected $signature = 'carts:send-abandoned-reminders';

    protected $description = 'WhatsApp reminder (approved template) for carts left with items, to subscribed customers only';

    public function handle(AutomatedMessages $messages): int
    {
        $sent = $messages->abandonedCarts();
        $this->info("Sent {$sent} abandoned cart reminders.");

        return self::SUCCESS;
    }
}
