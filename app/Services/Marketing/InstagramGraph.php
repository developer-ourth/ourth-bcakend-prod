<?php

namespace App\Services\Marketing;

use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Instagram messaging through the linked Facebook Page (Instagram API with
 * Facebook Login): DMs inside the 24-hour window, one private reply per
 * comment (within 7 days), and public comment replies. Instagram does not
 * allow broadcasts; its job here is to move people to WhatsApp.
 */
class InstagramGraph
{
    public function configured(): bool
    {
        return filled(MarketingSettings::get('instagram_page_id')) && filled(MarketingSettings::get('instagram_access_token'));
    }

    public function text(MarketingContact $contact, string $text, array $log = []): MarketingMessage
    {
        return $this->send($contact, ['recipient' => ['id' => $contact->ig_user_id], 'message' => ['text' => self::fit($text, 1000)]], 'text', $text, $log);
    }

    /** Text with up to 3 link buttons: [['title' => 'Chat on WhatsApp', 'url' => …]] */
    public function linkButtons(MarketingContact $contact, string $text, array $buttons, array $log = []): MarketingMessage
    {
        $message = ['attachment' => ['type' => 'template', 'payload' => [
            'template_type' => 'button',
            'text' => self::fit($text, 640),
            'buttons' => array_map(fn ($b) => ['type' => 'web_url', 'url' => $b['url'], 'title' => Str::limit($b['title'], 20, '')], array_slice($buttons, 0, 3)),
        ]]];

        return $this->send($contact, ['recipient' => ['id' => $contact->ig_user_id], 'message' => $message], 'buttons', $text, $log);
    }

    /** The single private DM Instagram allows in answer to a comment. */
    public function privateReply(MarketingContact $contact, string $commentId, string $text): MarketingMessage
    {
        return $this->send($contact, ['recipient' => ['comment_id' => $commentId], 'message' => ['text' => self::fit($text, 1000)]], 'private_reply', $text);
    }

    public function publicReply(string $commentId, string $text): bool
    {
        if (! $this->configured()) {
            return false;
        }

        $response = Http::withToken(MarketingSettings::get('instagram_access_token'))->timeout(20)
            ->post($this->url("{$commentId}/replies"), ['message' => self::fit($text, 1000)]);

        if ($response->failed()) {
            Log::warning("Instagram public reply failed on comment {$commentId}: " . $response->body());
        }

        return $response->successful();
    }

    private function send(MarketingContact $contact, array $request, string $type, string $body, array $log = []): MarketingMessage
    {
        $message = MarketingMessage::create(array_merge($log, [
            'contact_id' => $contact->id,
            'channel' => 'instagram',
            'direction' => 'out',
            'type' => $type,
            'body' => $body,
            'payload' => ['request' => $request],
            'status' => 'queued',
        ]));

        if (! $this->configured()) {
            $message->forceFill(['status' => 'failed', 'error' => 'Instagram is not configured (page id / access token).', 'failed_at' => now()])->save();

            return $message;
        }

        if (! isset($request['recipient']['comment_id']) && ! $contact->ig_user_id) {
            $message->forceFill(['status' => 'failed', 'error' => 'Contact has no Instagram account.', 'failed_at' => now()])->save();

            return $message;
        }

        try {
            $response = Http::withToken(MarketingSettings::get('instagram_access_token'))->timeout(20)
                ->post($this->url(MarketingSettings::get('instagram_page_id') . '/messages'), array_merge(['messaging_type' => 'RESPONSE'], $request));
        } catch (\Throwable $e) {
            $message->forceFill(['status' => 'failed', 'error' => 'Instagram unreachable: ' . $e->getMessage(), 'failed_at' => now()])->save();

            return $message;
        }

        if ($response->successful() && ($mid = $response->json('message_id'))) {
            $message->forceFill(['external_id' => $mid, 'status' => 'sent', 'sent_at' => now()])->save();
            $contact->forceFill(['last_message_at' => now(), 'last_message_preview' => Str::limit($body, 190)])->save();
        } else {
            $error = $response->json('error.message') ?? $response->body();
            $message->forceFill(['status' => 'failed', 'error' => mb_substr((string) $error, 0, 1000), 'failed_at' => now()])->save();
            Log::warning("Instagram send failed for contact #{$contact->id}: {$error}");
        }

        return $message;
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/' . config('services.meta.graph_version', 'v23.0') . '/' . ltrim($path, '/');
    }

    /** Instagram limits texts in bytes, not characters. */
    private static function fit(string $text, int $bytes): string
    {
        return strlen($text) <= $bytes ? $text : mb_strcut($text, 0, $bytes - 3, 'UTF-8') . '...';
    }
}
