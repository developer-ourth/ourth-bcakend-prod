<?php

namespace App\Jobs\Marketing;

use App\Models\MarketingContact;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Emails the sales inbox when a contact becomes a hot (qualified) lead. */
class NotifyHotLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $contactId, public string $reason = '') {}

    public function handle(): void
    {
        $contact = MarketingContact::find($this->contactId);
        $to = env('MARKETING_LEADS_EMAIL') ?: env('ADMIN_NOTIFICATION_EMAIL');

        if (! $contact || ! $to) {
            return;
        }

        $inbox = rtrim((string) env('ADMIN_DASHBOARD_URL', 'https://www.healingourth.com'), '/') . '/dashboards/whatsapp/inbox?contact=' . $contact->id;

        $lines = [
            "{$contact->displayName()} is now a hot lead (score {$contact->score}).",
            $this->reason ? "Latest action: {$this->reason}" : null,
            $contact->wa_id ? "WhatsApp: +{$contact->wa_id}" : null,
            $contact->ig_username ? "Instagram: @{$contact->ig_username}" : null,
            'Source: ' . ($contact->source ?? 'unknown') . ($contact->source_ref ? " ({$contact->source_ref})" : ''),
            $contact->tags ? 'Tags: ' . implode(', ', $contact->tags) : null,
            '',
            "Open the conversation: {$inbox}",
        ];

        try {
            Mail::raw(implode("\n", array_filter($lines, fn ($l) => $l !== null)), fn ($m) => $m->to($to)->subject("🔥 Hot lead: {$contact->displayName()}"));
        } catch (\Throwable $e) {
            Log::warning('Hot lead email failed: ' . $e->getMessage());
        }
    }
}
