<?php

namespace App\Services\Marketing;

use App\Models\MarketingContact;
use App\Models\MarketingEnrollment;
use App\Models\MarketingSequence;
use Illuminate\Support\Facades\Log;

/**
 * Automatic follow-ups: a sequence is a list of approved WhatsApp templates sent
 * after set delays to new contacts from one source. A contact leaves the sequence
 * as soon as they reply, buy or unsubscribe.
 */
class SequenceService
{
    public const TRIGGERS = ['any', 'whatsapp_inbound', 'whatsapp_ctwa', 'meta_lead_ad', 'link', 'instagram_dm', 'instagram_comment'];

    public function enrollForSource(MarketingContact $contact): void
    {
        $sequences = MarketingSequence::where('active', true)
            ->whereIn('trigger_source', array_filter(['any', $contact->source]))
            ->get();

        foreach ($sequences as $sequence) {
            $firstDelay = (float) ($sequence->steps[0]['delay_hours'] ?? 0);

            MarketingEnrollment::firstOrCreate(
                ['sequence_id' => $sequence->id, 'contact_id' => $contact->id],
                ['step_index' => 0, 'next_run_at' => now()->addMinutes((int) round($firstDelay * 60)), 'status' => 'active'],
            );
        }
    }

    public function stopFor(MarketingContact $contact, string $reason): void
    {
        MarketingEnrollment::where('contact_id', $contact->id)
            ->where('status', 'active')
            ->update(['status' => 'stopped', 'stop_reason' => $reason, 'next_run_at' => null]);
    }

    /** Send every step that is due. Called every minute by the scheduler. */
    public function runDue(WhatsAppCloud $whatsapp, int $limit = 200): int
    {
        $sent = 0;

        $due = MarketingEnrollment::with(['sequence', 'contact'])
            ->where('status', 'active')
            ->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')
            ->limit($limit)
            ->get();

        foreach ($due as $enrollment) {
            $sequence = $enrollment->sequence;
            $contact = $enrollment->contact;
            $step = $sequence?->steps[$enrollment->step_index] ?? null;

            if (! $sequence?->active || ! $step) {
                $enrollment->update(['status' => 'completed', 'next_run_at' => null]);
                continue;
            }

            if (! $contact->isSubscribed()) {
                $enrollment->update([
                    'status' => 'stopped',
                    'stop_reason' => $contact->opted_out_at ? 'opted_out' : ($contact->wa_id ? 'not_subscribed' : 'no_whatsapp'),
                    'next_run_at' => null,
                ]);
                continue;
            }

            // Claim the step first so an overlapping run can't send it twice
            $claimed = MarketingEnrollment::where('id', $enrollment->id)
                ->where('step_index', $enrollment->step_index)
                ->where('status', 'active')
                ->update(['next_run_at' => now()->addMinutes(30)]);

            if (! $claimed) {
                continue;
            }

            try {
                $params = array_map(fn ($p) => MarketingSettings::personalize((string) $p, $contact), $step['body_params'] ?? []);
                // Resolved here, not injected: ClickTracker depends on ContactService, which depends on this class
                [$button] = ! empty($step['link_url'])
                    ? app(ClickTracker::class)->templateButton($step['template_name'], $step['template_language'] ?? 'en', $step['link_url'], $contact, 'sequence')
                    : [null];
                $whatsapp->template($contact, $step['template_name'], $step['template_language'] ?? 'en', $params, $step['header_media_url'] ?? null, [
                    'enrollment_id' => $enrollment->id,
                ], [$button]);
                $sent++;
            } catch (WhatsAppRateLimited $e) {
                Log::warning("Sequence step delayed for enrollment #{$enrollment->id}: " . $e->getMessage());
                continue; // retried after the 30-minute claim
            }

            $next = $enrollment->step_index + 1;
            $nextStep = $sequence->steps[$next] ?? null;

            $enrollment->update($nextStep
                ? ['step_index' => $next, 'next_run_at' => now()->addMinutes((int) round(((float) ($nextStep['delay_hours'] ?? 24)) * 60))]
                : ['step_index' => $next, 'status' => 'completed', 'next_run_at' => null]);
        }

        return $sent;
    }
}
