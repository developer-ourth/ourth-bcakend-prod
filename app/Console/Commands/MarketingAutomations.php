<?php

namespace App\Console\Commands;

use App\Services\Marketing\AutomatedMessages;
use Illuminate\Console\Command;

/** Hourly: reorder reminders for customers whose last order arrived N days ago. */
class MarketingAutomations extends Command
{
    protected $signature = 'marketing:automations';

    protected $description = 'Send WhatsApp reorder reminders';

    public function handle(AutomatedMessages $messages): int
    {
        $this->info('Sent ' . $messages->reorderReminders() . ' reorder reminders.');

        return self::SUCCESS;
    }
}
