<?php

namespace App\Services\Marketing;

use App\Jobs\Marketing\SendMarketingMessage;
use App\Models\MarketingCampaign;
use App\Models\MarketingMessage;
use App\Models\MarketingTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Template campaigns to a consented audience. Launch creates one queued
 * message per recipient, then the queue sends them at ~20 per second
 * (well under the Cloud API's limit) and Meta's webhooks report delivery.
 */
class CampaignService
{
    private const PER_SECOND = 20;

    public function __construct(private ClickTracker $clicks) {}

    /** Days after delivery in which a reply or a paid order counts towards the campaign. */
    public const REPLY_WINDOW_DAYS = 3;
    public const ORDER_WINDOW_DAYS = 7;

    public function launch(MarketingCampaign $campaign): void
    {
        $claimed = MarketingCampaign::where('id', $campaign->id)
            ->whereIn('status', ['draft', 'scheduled'])
            ->update(['status' => 'sending', 'started_at' => now(), 'error' => null]);

        if (! $claimed) {
            return; // already launched by another run
        }

        $campaign->refresh();

        $template = MarketingTemplate::where('name', $campaign->template_name)->where('language', $campaign->template_language)->first();
        if ($template && strtoupper((string) $template->status) !== 'APPROVED') {
            $campaign->update(['status' => 'failed', 'error' => "Template '{$campaign->template_name}' is {$template->status}, not APPROVED.", 'finished_at' => now()]);

            return;
        }

        $count = 0;

        AudienceQuery::build($campaign->audience ?? [])->select(['id', 'name', 'wa_id'])->chunkById(500, function ($contacts) use ($campaign, &$count) {
            $now = now();
            $rows = [];

            foreach ($contacts as $contact) {
                $params = array_map(fn ($p) => MarketingSettings::personalize((string) $p, $contact), $campaign->body_params ?? []);
                // A tracked button (template URL ending in /r/{{1}}) gets its own token per recipient
                [$button] = $campaign->link_url
                    ? $this->clicks->templateButton($campaign->template_name, $campaign->template_language, $campaign->link_url, $contact, 'campaign', $campaign->id)
                    : [null];
                $rows[] = [
                    'contact_id' => $contact->id,
                    'channel' => 'whatsapp',
                    'direction' => 'out',
                    'type' => 'template',
                    'body' => WhatsAppCloud::renderTemplate($campaign->template_name, $campaign->template_language, $params),
                    'payload' => json_encode(['request' => WhatsAppCloud::templateRequest($campaign->template_name, $campaign->template_language, $params, $campaign->header_media_url, [$button])]),
                    'status' => 'queued',
                    'campaign_id' => $campaign->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('marketing_messages')->insert($rows);
            $count += count($rows);
        });

        $campaign->update(['recipients_count' => $count]);

        $i = 0;
        MarketingMessage::where('campaign_id', $campaign->id)->where('status', 'queued')->select('id')->chunkById(1000, function ($messages) use (&$i) {
            foreach ($messages as $message) {
                SendMarketingMessage::dispatch($message->id)->delay(now()->addSeconds(intdiv($i++, self::PER_SECOND)));
            }
        });

        if ($count === 0) {
            $campaign->update(['status' => 'sent', 'finished_at' => now(), 'error' => 'No subscribed contacts match this audience.']);
        }
    }

    /** Scheduler: start campaigns that are due, and close campaigns with nothing left to send. */
    public function tick(): void
    {
        MarketingCampaign::where('status', 'scheduled')->where('scheduled_at', '<=', now())->get()
            ->each(fn (MarketingCampaign $c) => $this->launch($c));

        MarketingCampaign::where('status', 'sending')->get()->each(function (MarketingCampaign $campaign) {
            $queued = $campaign->messages()->where('status', 'queued')->exists();

            if (! $queued) {
                $campaign->update(['status' => 'sent', 'finished_at' => now()]);
            } elseif ($campaign->started_at?->lt(now()->subHours(6))) {
                // Messages stuck for hours (queue worker down?): retry them once more
                $campaign->messages()->where('status', 'queued')->where('updated_at', '<', now()->subHour())->pluck('id')
                    ->each(fn ($id) => SendMarketingMessage::dispatch($id));
            }
        });
    }

    public function cancel(MarketingCampaign $campaign): void
    {
        $campaign->messages()->where('status', 'queued')->update(['status' => 'failed', 'error' => 'Campaign cancelled', 'failed_at' => now()]);
        $campaign->update(['status' => 'cancelled', 'finished_at' => now()]);
    }

    public function stats(MarketingCampaign $campaign): array
    {
        $counts = $campaign->messages()->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')->pluck('total', 'status');

        $delivered = (int) (($counts['delivered'] ?? 0) + ($counts['read'] ?? 0));

        // Replies: the contact wrote to us within 3 days after this campaign's message was sent
        $replied = DB::table('marketing_messages as c')
            ->where('c.campaign_id', $campaign->id)
            ->whereNotNull('c.sent_at')
            ->whereExists(fn ($q) => $q->from('marketing_messages as r')
                ->whereColumn('r.contact_id', 'c.contact_id')
                ->where('r.direction', 'in')
                ->whereColumn('r.created_at', '>=', 'c.sent_at')
                ->where('r.created_at', '<=', DB::raw($this->addDays('c.sent_at', self::REPLY_WINDOW_DAYS))))
            ->count();

        // Paid orders within 7 days after the message was sent, by recipients linked to an account
        $orders = DB::table('marketing_messages as c')
            ->join('marketing_contacts as mc', 'mc.id', '=', 'c.contact_id')
            ->join('orders as o', 'o.user_id', '=', 'mc.user_id')
            ->where('c.campaign_id', $campaign->id)
            ->whereNotNull('c.sent_at')
            ->where('o.payment_status', 'paid')
            ->whereColumn('o.created_at', '>=', 'c.sent_at')
            ->where('o.created_at', '<=', DB::raw($this->addDays('c.sent_at', self::ORDER_WINDOW_DAYS)))
            ->selectRaw('COUNT(DISTINCT o.id) as orders, COALESCE(SUM(o.total_amount), 0) as revenue')
            ->first();

        return [
            'recipients' => (int) $campaign->recipients_count,
            'queued' => (int) ($counts['queued'] ?? 0),
            'sent' => (int) (($counts['sent'] ?? 0) + $delivered),
            'delivered' => $delivered,
            'read' => (int) ($counts['read'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'clicked' => \App\Models\MarketingClick::where('campaign_id', $campaign->id)->whereNotNull('first_clicked_at')->count(),
            'replied' => $replied,
            'orders' => (int) ($orders->orders ?? 0),
            'revenue' => round((float) ($orders->revenue ?? 0), 2),
        ];
    }

    /** "column + N days", for Postgres (production) and SQLite (tests). */
    private function addDays(string $column, int $days): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "datetime({$column}, '+{$days} days')"
            : "{$column} + interval '{$days} days'";
    }
}
