<?php

namespace App\Services\Marketing;

use App\Models\MarketingAutoReply;
use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use Illuminate\Support\Str;

/**
 * Instagram webhook (object "instagram"): DMs go to the team inbox and get an
 * automatic answer that moves the person to WhatsApp; comments that match a
 * keyword rule (e.g. "price") get a private DM and an optional public reply.
 */
class InstagramInbound
{
    private const HUMAN_QUIET_MINUTES = 60;

    public function __construct(private ContactService $contacts, private InstagramGraph $instagram, private ClickTracker $clicks) {}

    public function process(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            $ownId = (string) ($entry['id'] ?? MarketingSettings::get('instagram_account_id'));

            foreach ($entry['messaging'] ?? [] as $event) {
                $this->handleDm($event, $ownId);
            }

            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) === 'comments') {
                    $this->handleComment($change['value'] ?? [], $ownId);
                }
            }
        }
    }

    private function handleDm(array $event, string $ownId): void
    {
        $message = $event['message'] ?? null;
        $postback = $event['postback'] ?? null;
        $mid = $message['mid'] ?? $postback['mid'] ?? null;

        if (! $mid || ($message['is_deleted'] ?? false) || MarketingMessage::where('external_id', $mid)->exists()) {
            return;
        }

        // Echo = a message our account sent (e.g. typed in the Instagram app): log it in the inbox
        if ($message['is_echo'] ?? false) {
            $recipient = (string) ($event['recipient']['id'] ?? '');
            if ($recipient && ($contact = MarketingContact::where('ig_user_id', $recipient)->first())) {
                MarketingMessage::create([
                    'contact_id' => $contact->id, 'channel' => 'instagram', 'direction' => 'out', 'type' => 'text',
                    'body' => $this->bodyOf($message), 'payload' => $message, 'external_id' => $mid, 'status' => 'sent', 'sent_at' => now(),
                ]);
            }

            return;
        }

        $senderId = (string) ($event['sender']['id'] ?? '');
        if ($senderId === '' || $senderId === $ownId) {
            return;
        }

        $isAd = isset($message['referral']) || isset($event['referral']);
        [$contact, $created] = $this->contacts->forInstagram($senderId, null, 'instagram_dm', $isAd ? ($message['referral']['ad_id'] ?? 'instagram_ad') : null);

        $body = $postback ? (string) ($postback['title'] ?? '') : $this->bodyOf($message ?? []);
        $isFirst = $created || ! MarketingMessage::where('contact_id', $contact->id)->where('channel', 'instagram')->where('direction', 'in')->exists();
        $previous = $contact->last_ig_inbound_at;

        MarketingMessage::create([
            'contact_id' => $contact->id, 'channel' => 'instagram', 'direction' => 'in', 'type' => $postback ? 'postback' : 'text',
            'body' => $body, 'payload' => $event, 'external_id' => $mid, 'status' => 'received',
        ]);

        $contact->forceFill([
            'last_ig_inbound_at' => now(),
            'last_message_at' => now(),
            'last_message_preview' => Str::limit($body, 190),
            'unread_count' => $contact->unread_count + 1,
        ])->save();

        if ($isFirst) {
            $this->contacts->addScore($contact, ContactService::SCORE_FIRST_MESSAGE, 'first Instagram DM');
        } elseif (! $previous || $previous->lt(now()->subHours(12))) {
            $this->contacts->addScore($contact, ContactService::SCORE_REPLY, 'replied on Instagram');
        }

        $this->replyToDm($contact, $body, $isFirst);
    }

    private function replyToDm(MarketingContact $contact, string $body, bool $isFirst): void
    {
        if (! MarketingSettings::botEnabled() || $contact->needs_human || $this->teamRepliedRecently($contact)) {
            return;
        }

        if ($rule = MarketingAutoReply::match('instagram_dm', $body)) {
            $rule->increment('hits');
            $this->contacts->tag($contact, $rule->add_tag);

            if ($rule->action === 'handoff') {
                $contact->forceFill(['needs_human' => true])->save();
            }

            $this->sendWithWhatsAppButton($contact, MarketingSettings::personalize($rule->reply_text, $contact));

            return;
        }

        if ($isFirst) {
            $this->sendWithWhatsAppButton($contact, "Hi! 🌿 Thanks for reaching out to OURTH. Tap below to chat with us on WhatsApp for prices, bulk orders and offers, or shop online.");
        }
    }

    private function handleComment(array $value, string $ownId): void
    {
        $commentId = (string) ($value['id'] ?? $value['comment_id'] ?? '');
        $fromId = (string) ($value['from']['id'] ?? '');

        if ($commentId === '' || $fromId === '' || $fromId === $ownId || MarketingMessage::where('external_id', "comment_{$commentId}")->exists()) {
            return;
        }

        $mediaId = $value['media']['id'] ?? null;
        [$contact, $created] = $this->contacts->forInstagram($fromId, $value['from']['username'] ?? null, 'instagram_comment', $mediaId ? "post {$mediaId}" : null);

        MarketingMessage::create([
            'contact_id' => $contact->id, 'channel' => 'instagram', 'direction' => 'in', 'type' => 'comment',
            'body' => (string) ($value['text'] ?? ''), 'payload' => $value, 'external_id' => "comment_{$commentId}", 'status' => 'received',
        ]);

        $contact->forceFill(['last_message_at' => now(), 'last_message_preview' => Str::limit('💬 ' . ($value['text'] ?? ''), 190)])->save();

        // Only comments matching a keyword rule are answered, so ordinary comments aren't spammed
        $rule = MarketingAutoReply::match('instagram_comment', $value['text'] ?? '');
        if (! $rule || ! MarketingSettings::botEnabled()) {
            return;
        }

        $rule->increment('hits');
        $this->contacts->tag($contact, $rule->add_tag);
        $this->contacts->addScore($contact, ContactService::SCORE_PRODUCT_INTEREST, 'asked on an Instagram post');

        $waLink = $this->waLinkFor($contact);
        $text = MarketingSettings::personalize($rule->reply_text, $contact) . ($waLink ? "\n\nChat with us on WhatsApp: {$waLink}" : '');
        $this->instagram->privateReply($contact, $commentId, $text);

        if (filled($rule->public_reply)) {
            $this->instagram->publicReply($commentId, MarketingSettings::personalize($rule->public_reply, $contact));
        }
    }

    private function sendWithWhatsAppButton(MarketingContact $contact, string $text): void
    {
        $buttons = array_values(array_filter([
            ($wa = $this->waLinkFor($contact)) ? ['title' => 'Chat on WhatsApp', 'url' => $wa] : null,
            ['title' => 'Shop online', 'url' => $this->clicks->wrap(MarketingSettings::get('marketing_shop_url') . '/products', $contact, 'instagram')],
        ]));

        $this->instagram->linkButtons($contact, $text, $buttons);
    }

    /** wa.me link whose pre-filled text carries this contact's code, so WhatsApp knows who they are. */
    public function waLinkFor(MarketingContact $contact): ?string
    {
        return MarketingSettings::waLink("Hi OURTH! I found you on Instagram 🌿 (ref {$contact->ref_code})");
    }

    private function teamRepliedRecently(MarketingContact $contact): bool
    {
        return MarketingMessage::where('contact_id', $contact->id)->where('direction', 'out')
            ->whereNotNull('sent_by_user_id')->where('created_at', '>=', now()->subMinutes(self::HUMAN_QUIET_MINUTES))->exists();
    }

    private function bodyOf(array $message): string
    {
        if (filled($message['text'] ?? null)) {
            return (string) $message['text'];
        }

        $types = collect($message['attachments'] ?? [])->pluck('type')->filter()->implode(', ');

        return $types ? "[{$types}]" : '[message]';
    }
}
