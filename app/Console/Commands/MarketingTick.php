<?php

namespace App\Console\Commands;

use App\Services\Marketing\CampaignService;
use App\Services\Marketing\SequenceService;
use App\Services\Marketing\WhatsAppCloud;
use Illuminate\Console\Command;

/** Every minute: start scheduled campaigns, close finished ones, send due follow-up steps. */
class MarketingTick extends Command
{
    protected $signature = 'marketing:tick';

    protected $description = 'Run scheduled WhatsApp campaigns and follow-up sequences';

    public function handle(CampaignService $campaigns, SequenceService $sequences, WhatsAppCloud $whatsapp): int
    {
        $campaigns->tick();
        $sent = $whatsapp->configured() ? $sequences->runDue($whatsapp) : 0;

        if ($sent) {
            $this->info("Sent {$sent} follow-up messages.");
        }

        return self::SUCCESS;
    }
}
