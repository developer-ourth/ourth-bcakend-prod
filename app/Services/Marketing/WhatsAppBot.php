<?php

namespace App\Services\Marketing;

use App\Models\MarketingAutoReply;
use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use App\Models\Product;
use Illuminate\Support\Str;

/**
 * Automatic replies on WhatsApp: a welcome menu for new chats, the product
 * catalogue, bulk-order qualification, hand-off to a person, and keyword rules
 * from the dashboard. It stays quiet once a person from the team is handling
 * the chat.
 */
class WhatsAppBot
{
    public const MENU = [
        ['id' => 'menu_shop', 'title' => '🛒 Shop products'],
        ['id' => 'menu_bulk', 'title' => '📦 Bulk / B2B order'],
        ['id' => 'menu_human', 'title' => '💬 Talk to us'],
    ];

    /** The bot stays silent this long after a team member replied. */
    private const HUMAN_QUIET_MINUTES = 60;

    public function __construct(private WhatsAppCloud $whatsapp, private ContactService $contacts) {}

    public function handle(MarketingContact $contact, MarketingMessage $inbound, bool $isFirstMessage): void
    {
        if (! MarketingSettings::botEnabled() || $contact->opted_out_at) {
            return;
        }

        $replyId = $inbound->payload['interactive']['button_reply']['id']
            ?? $inbound->payload['interactive']['list_reply']['id']
            ?? $inbound->payload['button']['payload']
            ?? null;

        // Buttons from our own menus always get an answer
        if ($replyId && $this->handleChoice($contact, (string) $replyId)) {
            return;
        }

        if ($contact->needs_human || $this->teamRepliedRecently($contact)) {
            return;
        }

        if ($rule = MarketingAutoReply::match('whatsapp', $inbound->body)) {
            $this->applyRule($contact, $rule);

            return;
        }

        if ($isFirstMessage) {
            $this->sendMenu($contact);
        }
    }

    public function sendMenu(MarketingContact $contact, ?string $text = null): void
    {
        $this->whatsapp->buttons($contact, MarketingSettings::personalize($text ?: MarketingSettings::get('marketing_welcome_text'), $contact), self::MENU);
    }

    public function sendCatalog(MarketingContact $contact): void
    {
        $products = Product::where('is_active', true)
            ->orderByDesc('is_featured')->orderBy('name')
            ->limit(10)->get();

        if ($products->isEmpty()) {
            $this->whatsapp->text($contact, 'Browse all our products here: ' . MarketingSettings::get('marketing_shop_url') . '/products');

            return;
        }

        $rows = $products->map(fn (Product $p) => [
            'id' => "product_{$p->id}",
            'title' => $p->name,
            'description' => '₹' . number_format((float) ($p->discounted_price ?: $p->base_price), 0) . ($p->unit ? " / {$p->unit}" : ''),
        ])->all();

        $this->whatsapp->list($contact, "Here are our bestsellers 🌿\nTap one to see details and buy.", 'View products', 'Products', $rows);
    }

    private function handleChoice(MarketingContact $contact, string $id): bool
    {
        if ($id === 'menu_shop') {
            $this->contacts->addScore($contact, ContactService::SCORE_PRODUCT_INTEREST, 'opened the catalogue');
            $this->sendCatalog($contact);

            return true;
        }

        if ($id === 'menu_bulk') {
            $this->contacts->tag($contact, 'b2b');
            $this->contacts->addScore($contact, ContactService::SCORE_BULK_ENQUIRY, 'asked for a bulk / B2B quote');
            $contact->forceFill(['needs_human' => true])->save();
            $this->whatsapp->text($contact, MarketingSettings::personalize(MarketingSettings::get('marketing_bulk_text'), $contact));

            return true;
        }

        if ($id === 'menu_human') {
            $this->contacts->addScore($contact, ContactService::SCORE_TALK_TO_US, 'asked to talk to the team');
            $contact->forceFill(['needs_human' => true])->save();
            $this->whatsapp->text($contact, MarketingSettings::personalize(MarketingSettings::get('marketing_handoff_text'), $contact));

            return true;
        }

        if (preg_match('/^product_(\d+)$/', $id, $m) && ($product = Product::find((int) $m[1]))) {
            $this->contacts->addScore($contact, ContactService::SCORE_PRODUCT_INTEREST, "interested in {$product->name}");
            $this->contacts->tag($contact, 'interest:' . Str::slug((string) ($product->category ?: $product->name)));
            $this->sendProduct($contact, $product);

            return true;
        }

        return false;
    }

    public function sendProduct(MarketingContact $contact, Product $product): void
    {
        $price = (float) ($product->discounted_price ?: $product->base_price);
        $mrp = (float) $product->base_price;

        $body = "*{$product->name}*\n"
            . '₹' . number_format($price, 0) . ($mrp > $price ? ' ~₹' . number_format($mrp, 0) . '~' : '')
            . ($product->unit ? " / {$product->unit}" : '')
            . ($product->description ? "\n\n" . Str::limit(strip_tags((string) $product->description), 300) : '');

        $url = MarketingSettings::get('marketing_shop_url') . '/products/' . ($product->slug ?: $product->sku ?: $product->id)
            . '?utm_source=whatsapp&utm_medium=bot&utm_campaign=catalogue';

        $this->whatsapp->ctaUrl($contact, $body, 'Buy now', $url, $this->publicImageUrl($product->primary_image_url));
    }

    private function applyRule(MarketingContact $contact, MarketingAutoReply $rule): void
    {
        $rule->increment('hits');
        $this->contacts->tag($contact, $rule->add_tag);
        $text = MarketingSettings::personalize($rule->reply_text, $contact);

        match ($rule->action) {
            'menu' => $this->sendMenu($contact, $text),
            'catalog' => [$this->whatsapp->text($contact, $text), $this->sendCatalog($contact)],
            'handoff' => [$contact->forceFill(['needs_human' => true])->save(), $this->whatsapp->text($contact, $text)],
            default => $this->whatsapp->text($contact, $text),
        };
    }

    private function teamRepliedRecently(MarketingContact $contact): bool
    {
        return MarketingMessage::where('contact_id', $contact->id)
            ->where('direction', 'out')
            ->whereNotNull('sent_by_user_id')
            ->where('created_at', '>=', now()->subMinutes(self::HUMAN_QUIET_MINUTES))
            ->exists();
    }

    /** WhatsApp only accepts public https images. */
    private function publicImageUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        if (str_starts_with($url, '/')) {
            $url = rtrim((string) config('app.url'), '/') . $url;
        }

        return str_starts_with($url, 'https://') ? $url : null;
    }
}
