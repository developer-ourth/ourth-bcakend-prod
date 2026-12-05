<?php

namespace App\Services\Marketing;

use App\Jobs\Marketing\NotifyHotLead;
use App\Models\MarketingContact;
use App\Models\MarketingEnrollment;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contacts, consent and lead scoring.
 *
 * Stages: new → engaged (score ≥ 10) → qualified (score ≥ hot threshold, a "hot lead")
 * → customer (paid order). "lost" = unsubscribed.
 */
class ContactService
{
    public const SCORE_FIRST_MESSAGE = 10;
    public const SCORE_REPLY = 3;
    public const SCORE_PRODUCT_INTEREST = 5;
    public const SCORE_TALK_TO_US = 10;
    public const SCORE_BULK_ENQUIRY = 20;
    public const SCORE_ORDER = 50;

    public function __construct(private SequenceService $sequences) {}

    /**
     * @return array{0: MarketingContact, 1: bool} [contact, created]
     */
    public function forWhatsApp(string $waId, ?string $name, string $source, ?string $sourceRef = null): array
    {
        $waId = PhoneNumber::toE164Digits($waId) ?? preg_replace('/\D/', '', $waId);

        $contact = MarketingContact::firstOrCreate(['wa_id' => $waId], [
            'name' => $name ?: null,
            'source' => $source,
            'source_ref' => $sourceRef ? Str::limit($sourceRef, 120, '') : null,
            'user_id' => PhoneNumber::findUser($waId)?->id,
            'ref_code' => $this->newRefCode(),
        ]);

        $created = $contact->wasRecentlyCreated;

        if (! $created) {
            $contact->fill(array_filter([
                'name' => $contact->name ?: $name,
                'user_id' => $contact->user_id ?: PhoneNumber::findUser($waId)?->id,
            ]))->save();
        }

        if ($created) {
            $this->sequences->enrollForSource($contact);
        }

        return [$contact, $created];
    }

    /**
     * @return array{0: MarketingContact, 1: bool}
     */
    public function forInstagram(string $igUserId, ?string $username, string $source, ?string $sourceRef = null): array
    {
        $contact = MarketingContact::firstOrCreate(['ig_user_id' => $igUserId], [
            'ig_username' => $username,
            'source' => $source,
            'source_ref' => $sourceRef ? Str::limit($sourceRef, 120, '') : null,
            'ref_code' => $this->newRefCode(),
        ]);

        if (! $contact->wasRecentlyCreated && $username && ! $contact->ig_username) {
            $contact->update(['ig_username' => $username]);
        }

        return [$contact, $contact->wasRecentlyCreated];
    }

    /**
     * Consent. An implicit opt-in (they messaged us) never overrides an earlier "STOP";
     * only an explicit one (START) does.
     */
    public function optIn(MarketingContact $contact, string $source, bool $explicit = false): void
    {
        if ($contact->opted_out_at && ! $explicit) {
            return;
        }

        if (! $contact->opted_in_at || $contact->opted_out_at) {
            $contact->forceFill([
                'opted_in_at' => now(),
                'opt_in_source' => $source,
                'opted_out_at' => null,
                'stage' => $contact->stage === 'lost' ? 'engaged' : $contact->stage,
            ])->save();
        }
    }

    public function optOut(MarketingContact $contact): void
    {
        $contact->forceFill([
            'opted_out_at' => now(),
            'stage' => $contact->stage === 'customer' ? 'customer' : 'lost',
        ])->save();

        $this->sequences->stopFor($contact, 'opted_out');
    }

    public function addScore(MarketingContact $contact, int $points, string $reason = ''): void
    {
        $contact->score += $points;
        $wasHot = $contact->stage === 'qualified';

        if (in_array($contact->stage, ['new', 'engaged'], true)) {
            if ($contact->score >= MarketingSettings::hotScore()) {
                $contact->stage = 'qualified';
            } elseif ($contact->score >= 10) {
                $contact->stage = 'engaged';
            }
        }

        $contact->save();

        if (! $wasHot && $contact->stage === 'qualified') {
            NotifyHotLead::dispatch($contact->id, $reason)->afterCommit();
        }
    }

    public function tag(MarketingContact $contact, ?string $tag): void
    {
        $tag = Str::lower(trim((string) $tag));

        if ($tag !== '' && ! in_array($tag, $contact->tags ?? [], true)) {
            $contact->tags = array_values(array_merge($contact->tags ?? [], [$tag]));
            $contact->save();
        }
    }

    /** A paid order: the contact becomes a customer and their follow-up sequences stop. */
    public function recordOrder(Order $order): void
    {
        // The Razorpay webhook and the in-app payment check both report the same order
        if (! Cache::add("marketing-order:{$order->id}", true, now()->addDays(30))) {
            return;
        }

        $order->loadMissing('user');
        $waIds = array_filter([
            PhoneNumber::toE164Digits($order->user?->phone),
            PhoneNumber::toE164Digits($order->delivery_phone),
        ]);

        $contacts = MarketingContact::query()
            ->where(fn ($q) => $q->when($order->user_id, fn ($q) => $q->where('user_id', $order->user_id))->orWhereIn('wa_id', $waIds ?: ['-']))
            ->get();

        foreach ($contacts as $contact) {
            $contact->forceFill(['user_id' => $contact->user_id ?: $order->user_id, 'stage' => 'customer'])->save();
            $this->addScore($contact, self::SCORE_ORDER, 'ordered');
            $this->tag($contact, 'customer');
            $this->sequences->stopFor($contact, 'ordered');
        }
    }

    /**
     * Someone who first talked to us on Instagram sent their ref code on WhatsApp:
     * fold the Instagram contact into the WhatsApp one.
     */
    public function mergeInto(MarketingContact $target, MarketingContact $source): MarketingContact
    {
        if ($target->is($source)) {
            return $target;
        }

        DB::transaction(function () use ($target, $source) {
            MarketingMessage::where('contact_id', $source->id)->update(['contact_id' => $target->id]);
            MarketingEnrollment::where('contact_id', $source->id)
                ->whereNotIn('sequence_id', MarketingEnrollment::where('contact_id', $target->id)->pluck('sequence_id'))
                ->update(['contact_id' => $target->id]);

            $fields = [
                'ig_user_id' => $source->ig_user_id,
                'ig_username' => $source->ig_username,
                'last_ig_inbound_at' => $source->last_ig_inbound_at,
                'tags' => array_values(array_unique(array_merge($target->tags ?? [], $source->tags ?? []))),
                'score' => $target->score + $source->score,
            ];

            // The Instagram conversation came first, so it is the true lead source.
            if ($source->source) {
                $fields['source'] = $source->source;
                $fields['source_ref'] = $source->source_ref;
            }

            $source->delete(); // frees the unique ig_user_id before it moves
            $target->forceFill($fields)->save();
        });

        return $target->refresh();
    }

    private function newRefCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (MarketingContact::where('ref_code', $code)->exists() || ! preg_match('/[A-Z]/', $code));

        return $code;
    }
}
