<?php

namespace App\Services\Marketing;

use App\Models\MarketingClick;
use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use App\Models\MarketingTemplate;
use Illuminate\Support\Str;

/**
 * Tracked links: links sent in WhatsApp point to <shop>/r/<token>, which records
 * the click (and who clicked) before redirecting. Orders by that contact in the
 * following days count as revenue from WhatsApp.
 */
class ClickTracker
{
    public function __construct(private ContactService $contacts) {}

    /** A tracked link to $url for this contact. */
    public function wrap(string $url, MarketingContact $contact, string $source, ?int $campaignId = null): string
    {
        return $this->shortUrl($this->token($url, $contact, $source, $campaignId));
    }

    /** Creates the click record and returns its token (for template URL buttons ending in /r/{{1}}). */
    public function token(string $url, MarketingContact $contact, string $source, ?int $campaignId = null): string
    {
        do {
            $token = Str::lower(Str::random(10));
        } while (MarketingClick::where('token', $token)->exists());

        MarketingClick::create([
            'token' => $token,
            'contact_id' => $contact->id,
            'campaign_id' => $campaignId,
            'source' => $source,
            'url' => $url,
        ]);

        return $token;
    }

    /** Ties every token in a sent message to that message (so campaign stats can count clicks). */
    public function attach(MarketingMessage $message, array $tokens): void
    {
        if ($tokens) {
            MarketingClick::whereIn('token', $tokens)->update(['message_id' => $message->id, 'campaign_id' => $message->campaign_id]);
        }
    }

    /** Replace links to our own shop in free text (e.g. AI replies) with tracked links. */
    public function wrapShopLinks(string $text, MarketingContact $contact, string $source): string
    {
        $shop = preg_quote(rtrim(MarketingSettings::get('marketing_shop_url'), '/'), '#');

        return preg_replace_callback("#{$shop}(/[^\s)*_~]*)?#", function ($m) use ($contact, $source) {
            // Don't wrap links that are already tracked
            return str_contains($m[0], '/r/') || str_contains($m[0], '/wa/') ? $m[0] : $this->wrap($m[0], $contact, $source);
        }, $text);
    }

    /** Record a click; returns the destination with UTM tags, or null for an unknown token. */
    public function resolve(string $token): ?string
    {
        $click = MarketingClick::where('token', strtolower($token))->first();

        if (! $click) {
            return null;
        }

        $first = ! $click->first_clicked_at;
        $click->forceFill([
            'clicks' => $click->clicks + 1,
            'first_clicked_at' => $click->first_clicked_at ?? now(),
            'last_clicked_at' => now(),
        ])->save();

        if ($first && ($contact = MarketingContact::find($click->contact_id))) {
            $this->contacts->addScore($contact, 2, 'clicked a link');
        }

        return $this->withUtm($click->url, $click->source ?? 'whatsapp', $click->campaign_id);
    }

    /**
     * If the template has a URL button ending in /r/{{1}}, returns the button component
     * carrying a fresh token for $targetUrl (so the button is tracked too).
     *
     * @return array{0: array|null, 1: string|null} [component, token]
     */
    public function templateButton(string $templateName, string $language, string $targetUrl, MarketingContact $contact, string $source, ?int $campaignId = null): array
    {
        $template = MarketingTemplate::where('name', $templateName)->where('language', $language)->first();
        $buttons = collect($template?->components ?? [])->firstWhere('type', 'BUTTONS')['buttons'] ?? [];

        foreach (array_values($buttons) as $index => $button) {
            if (($button['type'] ?? null) === 'URL' && str_contains((string) ($button['url'] ?? ''), '/r/{{1}}')) {
                $token = $this->token($targetUrl, $contact, $source, $campaignId);

                return [[
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => (string) $index,
                    'parameters' => [['type' => 'text', 'text' => $token]],
                ], $token];
            }
        }

        return [null, null];
    }

    public function shortUrl(string $token): string
    {
        return rtrim(MarketingSettings::get('marketing_shop_url'), '/') . '/r/' . $token;
    }

    private function withUtm(string $url, string $source, ?int $campaignId): string
    {
        $shop = rtrim(MarketingSettings::get('marketing_shop_url'), '/');

        if (! str_starts_with($url, $shop)) {
            return $url; // only tag our own site
        }

        $params = http_build_query(array_filter([
            'utm_source' => 'whatsapp',
            'utm_medium' => $source,
            'utm_campaign' => $campaignId ? "campaign-{$campaignId}" : null,
        ]));

        return $url . (str_contains($url, '?') ? '&' : '?') . $params;
    }
}
