<?php

namespace App\Services\Marketing;

use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use App\Models\MarketingTemplate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * WhatsApp Cloud API sender for marketing. Every message is logged as a
 * MarketingMessage first (status "queued"), then delivered; Meta's status
 * webhooks later move it to delivered / read / failed.
 */
class WhatsAppCloud
{
    /** Meta error codes that mean "slow down and retry", not "this message is bad". */
    private const RETRYABLE_CODES = [4, 80007, 130429, 131048, 131056];

    public function configured(): bool
    {
        return filled(MarketingSettings::get('whatsapp_phone_number_id')) && filled(MarketingSettings::get('whatsapp_access_token'));
    }

    // ── Message builders: each logs and sends one message ────────────────

    public function text(MarketingContact $contact, string $body, array $log = []): MarketingMessage
    {
        return $this->send($contact, ['type' => 'text', 'text' => ['preview_url' => true, 'body' => Str::limit($body, 4090, '')]], 'text', $body, $log);
    }

    /**
     * @param  string[]  $bodyParams  values for {{1}}, {{2}} … (personalisation tokens already replaced)
     */
    public function template(MarketingContact $contact, string $name, string $language, array $bodyParams = [], ?string $headerImage = null, array $log = [], array $extraComponents = []): MarketingMessage
    {
        return $this->send($contact, self::templateRequest($name, $language, $bodyParams, $headerImage, $extraComponents), 'template', self::renderTemplate($name, $language, $bodyParams), $log);
    }

    /** Up to 3 reply buttons: [['id' => 'menu_shop', 'title' => 'Shop products'], …] */
    public function buttons(MarketingContact $contact, string $body, array $buttons, array $log = []): MarketingMessage
    {
        $interactive = [
            'type' => 'button',
            'body' => ['text' => Str::limit($body, 1020, '')],
            'action' => ['buttons' => array_map(fn ($b) => ['type' => 'reply', 'reply' => ['id' => $b['id'], 'title' => Str::limit($b['title'], 20, '')]], array_slice($buttons, 0, 3))],
        ];

        return $this->send($contact, ['type' => 'interactive', 'interactive' => $interactive], 'interactive', $body, $log);
    }

    /** A list picker with up to 10 rows: [['id' => 'product_5', 'title' => …, 'description' => …]] */
    public function list(MarketingContact $contact, string $body, string $buttonLabel, string $sectionTitle, array $rows, array $log = []): MarketingMessage
    {
        $interactive = [
            'type' => 'list',
            'body' => ['text' => Str::limit($body, 1020, '')],
            'action' => [
                'button' => Str::limit($buttonLabel, 20, ''),
                'sections' => [[
                    'title' => Str::limit($sectionTitle, 24, ''),
                    'rows' => array_map(fn ($r) => array_filter([
                        'id' => $r['id'],
                        'title' => Str::limit($r['title'], 24, ''),
                        'description' => isset($r['description']) ? Str::limit($r['description'], 72, '') : null,
                    ]), array_slice($rows, 0, 10)),
                ]],
            ],
        ];

        return $this->send($contact, ['type' => 'interactive', 'interactive' => $interactive], 'interactive', $body, $log);
    }

    /** A card with an image, text and one link button (e.g. "Buy now"). */
    public function ctaUrl(MarketingContact $contact, string $body, string $label, string $url, ?string $imageUrl = null, array $log = []): MarketingMessage
    {
        $interactive = array_filter([
            'type' => 'cta_url',
            'header' => $imageUrl ? ['type' => 'image', 'image' => ['link' => $imageUrl]] : null,
            'body' => ['text' => Str::limit($body, 1020, '')],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => Str::limit($label, 20, ''), 'url' => $url]],
        ]);

        return $this->send($contact, ['type' => 'interactive', 'interactive' => $interactive], 'interactive', $body, $log);
    }

    // ── Core ─────────────────────────────────────────────────────────────

    /**
     * Log + send now. $log may carry campaign_id, enrollment_id, sent_by_user_id.
     */
    public function send(MarketingContact $contact, array $request, string $type, ?string $body, array $log = []): MarketingMessage
    {
        $message = MarketingMessage::create(array_merge($log, [
            'contact_id' => $contact->id,
            'channel' => 'whatsapp',
            'direction' => 'out',
            'type' => $type,
            'body' => $body,
            'payload' => ['request' => $request],
            'status' => 'queued',
        ]));

        $this->deliver($message, $contact);

        return $message;
    }

    /**
     * Send a queued message. Returns false when it failed; throws WhatsAppRateLimited
     * when Meta asks us to slow down (the message stays queued for a retry).
     */
    public function deliver(MarketingMessage $message, ?MarketingContact $contact = null): bool
    {
        $contact ??= $message->contact;

        if (! $this->configured()) {
            return $this->markFailed($message, 'WhatsApp is not configured (phone number id / access token).');
        }

        if (! $contact?->wa_id) {
            return $this->markFailed($message, 'Contact has no WhatsApp number.');
        }

        try {
            $response = Http::withToken(MarketingSettings::get('whatsapp_access_token'))
                ->timeout(20)
                ->post($this->url(MarketingSettings::get('whatsapp_phone_number_id') . '/messages'), array_merge([
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $contact->wa_id,
                ], $message->payload['request'] ?? []));
        } catch (\Throwable $e) {
            throw new WhatsAppRateLimited('WhatsApp API unreachable: ' . $e->getMessage());
        }

        $wamid = $response->json('messages.0.id');

        if ($response->successful() && $wamid) {
            $message->forceFill(['external_id' => $wamid, 'status' => 'sent', 'sent_at' => now(), 'error' => null])->save();
            $contact->forceFill([
                'last_message_at' => now(),
                'last_message_preview' => Str::limit((string) $message->body, 190),
            ])->save();

            return true;
        }

        $code = (int) $response->json('error.code');
        $error = trim(($response->json('error.message') ?? 'WhatsApp API error') . ' ' . ($response->json('error.error_data.details') ?? ''));

        if ($response->status() === 429 || in_array($code, self::RETRYABLE_CODES, true)) {
            throw new WhatsAppRateLimited("WhatsApp rate limit ({$code}): {$error}");
        }

        Log::warning("WhatsApp send failed for contact #{$contact->id}: [{$code}] {$error}");

        return $this->markFailed($message, "[{$code}] {$error}");
    }

    /** @param  array  $extraComponents  e.g. a tracked URL button from ClickTracker::templateButton() */
    public static function templateRequest(string $name, string $language, array $bodyParams = [], ?string $headerImage = null, array $extraComponents = []): array
    {
        $components = [];

        if ($headerImage) {
            $components[] = ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $headerImage]]]];
        }

        if ($bodyParams) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => Str::limit((string) $v, 1000, '')], array_values($bodyParams)),
            ];
        }

        array_push($components, ...array_values(array_filter($extraComponents)));

        return ['type' => 'template', 'template' => array_filter([
            'name' => $name,
            'language' => ['code' => $language],
            'components' => $components ?: null,
        ])];
    }

    /** The template's body with {{n}} filled in, for the inbox. */
    public static function renderTemplate(string $name, string $language, array $bodyParams): string
    {
        $template = MarketingTemplate::where('name', $name)->where('language', $language)->first();
        $body = collect($template?->components ?? [])->firstWhere('type', 'BODY')['text'] ?? null;

        if (! $body) {
            return "[Template: {$name}]";
        }

        return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn ($m) => (string) ($bodyParams[(int) $m[1] - 1] ?? $m[0]), $body);
    }

    public function url(string $path): string
    {
        return 'https://graph.facebook.com/' . config('services.meta.graph_version', 'v23.0') . '/' . ltrim($path, '/');
    }

    private function markFailed(MarketingMessage $message, string $error): bool
    {
        $message->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 1000), 'failed_at' => now()])->save();

        return false;
    }
}
