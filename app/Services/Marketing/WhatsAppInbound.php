<?php

namespace App\Services\Marketing;

use App\Jobs\Marketing\RunBotReply;
use App\Models\MarketingContact;
use App\Models\MarketingLink;
use App\Models\MarketingMessage;
use Illuminate\Support\Str;

/**
 * Stores what Meta's WhatsApp webhook delivers: incoming messages (team inbox,
 * consent, scoring, link attribution) and status updates for messages we sent
 * (sent → delivered → read, or failed).
 */
class WhatsAppInbound
{
    private const STOP_WORDS = ['stop', 'unsubscribe', 'stop all', 'opt out', 'optout'];
    private const START_WORDS = ['start', 'subscribe', 'unstop'];
    private const STATUS_RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private ContactService $contacts, private SequenceService $sequences, private WhatsAppCloud $whatsapp) {}

    /** @param  array  $value  entry[].changes[].value of a "messages" change */
    public function process(array $value): void
    {
        $names = collect($value['contacts'] ?? [])->mapWithKeys(
            fn ($c) => [($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]
        );

        foreach ($value['messages'] ?? [] as $message) {
            $this->handleMessage($message, $names[$message['from'] ?? ''] ?? null);
        }

        foreach ($value['statuses'] ?? [] as $status) {
            $this->handleStatus($status);
        }
    }

    private function handleMessage(array $message, ?string $profileName): void
    {
        $wamid = $message['id'] ?? null;
        $from = $message['from'] ?? null;

        if (! $wamid || ! $from || MarketingMessage::where('external_id', $wamid)->exists()) {
            return; // Meta retries deliveries
        }

        $body = $this->bodyOf($message);
        $referral = $message['referral'] ?? null;
        $isAd = ($referral['source_type'] ?? null) === 'ad';
        $link = $this->linkFromText($body);

        [$contact, $created] = $this->contacts->forWhatsApp(
            $from,
            $profileName,
            $isAd ? 'whatsapp_ctwa' : ($link ? 'link' : 'whatsapp_inbound'),
            $isAd ? ($referral['headline'] ?? $referral['source_id'] ?? null) : $link?->code,
        );

        // Someone we met on Instagram sent their personal code: one contact, not two
        if ($igContact = $this->instagramContactFromText($body, $contact)) {
            $contact = $this->contacts->mergeInto($contact, $igContact);
        }

        // First arrival through this link: its own welcome message (e.g. a coupon) replaces the default one
        $linkWelcome = null;
        if ($link) {
            $tag = 'link:' . Str::lower($link->code);
            if (! in_array($tag, $contact->tags ?? [], true) && filled($link->welcome_text)) {
                $linkWelcome = $link->id;
            }
            $this->contacts->tag($contact, $tag);
        }

        $isFirstMessage = $created || ! MarketingMessage::where('contact_id', $contact->id)->where('direction', 'in')->exists();
        $previousInbound = $contact->last_inbound_at;

        $inbound = MarketingMessage::create([
            'contact_id' => $contact->id,
            'channel' => 'whatsapp',
            'direction' => 'in',
            'type' => $message['type'] ?? 'text',
            'body' => $body,
            'payload' => $message,
            'external_id' => $wamid,
            'status' => 'received',
        ]);

        $contact->forceFill([
            'last_inbound_at' => now(),
            'last_message_at' => now(),
            'last_message_preview' => Str::limit((string) $body, 190),
            'unread_count' => $contact->unread_count + 1,
        ])->save();

        $word = Str::lower(trim((string) $body));

        if (in_array($word, self::STOP_WORDS, true)) {
            $this->contacts->optOut($contact);
            $this->whatsapp->text($contact, "You've been unsubscribed from OURTH offers on WhatsApp. Reply START anytime to subscribe again.");

            return;
        }

        if (in_array($word, self::START_WORDS, true)) {
            $this->contacts->optIn($contact, 'start_keyword', explicit: true);
            $this->whatsapp->text($contact, "You're subscribed to OURTH updates and offers on WhatsApp 🌿 Reply STOP anytime to unsubscribe.");

            return;
        }

        // Writing to us is consent to hear back (never overrides an earlier STOP)
        $this->contacts->optIn($contact, $isAd ? 'ctwa_ad' : 'whatsapp_inbound');

        // Follow-up sequences stop as soon as the person replies
        if (! $created) {
            $this->sequences->stopFor($contact, 'replied');
        }

        if ($isFirstMessage) {
            $this->contacts->addScore($contact, ContactService::SCORE_FIRST_MESSAGE, 'first message');
        } elseif (! $previousInbound || $previousInbound->lt(now()->subHours(12))) {
            $this->contacts->addScore($contact, ContactService::SCORE_REPLY, 'replied');
        }

        RunBotReply::dispatch($contact->id, $inbound->id, $isFirstMessage, $linkWelcome);
    }

    private function handleStatus(array $status): void
    {
        $message = MarketingMessage::where('external_id', $status['id'] ?? '')->first();
        $new = $status['status'] ?? null;

        if (! $message || ! $new) {
            return;
        }

        if ($new === 'failed') {
            $error = collect($status['errors'] ?? [])->map(
                fn ($e) => trim('[' . ($e['code'] ?? '') . '] ' . ($e['title'] ?? $e['message'] ?? '') . ' ' . ($e['error_data']['details'] ?? ''))
            )->implode('; ');

            $message->forceFill(['status' => 'failed', 'error' => $error ?: 'Delivery failed', 'failed_at' => now()])->save();

            return;
        }

        // Webhooks can arrive out of order: never move backwards (read → delivered)
        if (($rank = self::STATUS_RANK[$new] ?? null) === null || $rank <= (self::STATUS_RANK[$message->status] ?? -1)) {
            return;
        }

        $message->forceFill(array_filter([
            'status' => $new,
            'delivered_at' => in_array($new, ['delivered', 'read'], true) ? ($message->delivered_at ?? now()) : null,
            'read_at' => $new === 'read' ? now() : null,
        ]))->save();
    }

    private function bodyOf(array $message): string
    {
        return match ($message['type'] ?? 'text') {
            'text' => (string) ($message['text']['body'] ?? ''),
            'button' => (string) ($message['button']['text'] ?? ''),
            'interactive' => (string) ($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? '[reply]'),
            'image', 'video', 'document' => trim('[' . $message['type'] . '] ' . ($message[$message['type']]['caption'] ?? '')),
            'location' => '[location] ' . ($message['location']['name'] ?? $message['location']['address'] ?? ''),
            default => '[' . ($message['type'] ?? 'message') . ']',
        };
    }

    /** Pre-filled texts of tracked links end with "(ref CODE)". */
    private function linkFromText(string $body): ?MarketingLink
    {
        foreach ($this->refCodes($body) as $code) {
            if ($link = MarketingLink::where('code', $code)->first()) {
                return $link;
            }
        }

        return null;
    }

    private function instagramContactFromText(string $body, MarketingContact $current): ?MarketingContact
    {
        foreach ($this->refCodes($body) as $code) {
            $match = MarketingContact::where('ref_code', $code)->whereNull('wa_id')->whereNotNull('ig_user_id')->first();
            if ($match && ! $match->is($current)) {
                return $match;
            }
        }

        return null;
    }

    private function refCodes(string $body): array
    {
        preg_match_all('/\bref[\s:#-]*([A-Za-z0-9]{3,16})\b/i', $body, $m);

        return array_unique(array_map('strtoupper', $m[1] ?? []));
    }
}
