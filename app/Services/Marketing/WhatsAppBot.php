<?php

namespace App\Services\Marketing;

use App\Models\MarketingAutoReply;
use App\Models\MarketingContact;
use App\Models\MarketingLink;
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

    public function __construct(private WhatsAppCloud $whatsapp, private ContactService $contacts, private AiSalesAssistant $ai, private ClickTracker $clicks) {}

    public function handle(MarketingContact $contact, MarketingMessage $inbound, bool $isFirstMessage, ?int $linkWelcomeId = null): void
    {
        if (! MarketingSettings::botEnabled() || $contact->opted_out_at) {
            return;
        }

        // Came through a QR code / pop-up / bio link with its own welcome (e.g. a coupon)
        if ($linkWelcomeId && ($link = MarketingLink::find($linkWelcomeId)) && filled($link->welcome_text)) {
            $this->sendMenu($contact, $link->welcome_text);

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

        if ($this->ai->enabled() && $this->ai->withinDailyLimit($contact)) {
            $this->replyWithAi($contact, $isFirstMessage);

            return;
        }

        if ($isFirstMessage) {
            $this->sendMenu($contact);
        }
    }

    /** Claude answers; its buying signals update the lead, and it can hand the chat to a person. */
    private function replyWithAi(MarketingContact $contact, bool $isFirstMessage): void
    {
        $result = $this->ai->answer($contact);

        if (! $result) {
            // Never leave a customer unanswered because the AI failed
            $isFirstMessage ? $this->sendMenu($contact) : $contact->forceFill(['needs_human' => true])->save();

            return;
        }

        $reply = $this->clicks->wrapShopLinks($result['reply'], $contact, 'ai');
        $message = $isFirstMessage
            ? $this->whatsapp->buttons($contact, $reply, self::MENU)
            : $this->whatsapp->text($contact, $reply);

        $message->forceFill(['payload' => array_merge($message->payload ?? [], [
            'ai' => true,
            'ai_usage' => $result['usage'],
            'ai_signals' => array_diff_key($result, array_flip(['reply', 'usage'])),
        ])])->save();

        foreach (Product::whereIn('id', $result['product_ids'])->get() as $product) {
            $this->contacts->tag($contact, 'interest:' . Str::slug((string) ($product->category ?: $product->name)));
        }

        if ($result['product_ids'] && ! in_array('ai:product_interest', $contact->tags ?? [], true)) {
            $this->contacts->tag($contact, 'ai:product_interest');
            $this->contacts->addScore($contact, ContactService::SCORE_PRODUCT_INTEREST, 'asked about products');
        }

        if ($result['bulk_inquiry'] && ! in_array('b2b', $contact->tags ?? [], true)) {
            $this->contacts->tag($contact, 'b2b');
            $this->contacts->addScore($contact, ContactService::SCORE_BULK_ENQUIRY, trim('bulk enquiry ' . $result['quantity'] . ' ' . $result['city']));
        }

        if ($result['handoff']) {
            $contact->forceFill(['needs_human' => true])->save();
            $this->contacts->addScore($contact, ContactService::SCORE_TALK_TO_US, $result['handoff_reason'] ?: 'AI handed the chat to the team');
        }

        // One product the customer is clearly after: show its card with a Buy button (once a day)
        if (count($result['product_ids']) === 1 && ! $result['handoff']) {
            $productId = $result['product_ids'][0];
            $shownToday = MarketingMessage::where('contact_id', $contact->id)->where('direction', 'out')
                ->where('created_at', '>=', now()->subDay())->where('payload->product_id', $productId)->exists();

            if (! $shownToday && ($product = Product::find($productId))) {
                $this->sendProduct($contact, $product);
            }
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
            $this->whatsapp->text($contact, 'Browse all our products here: ' . $this->clicks->wrap(MarketingSettings::get('marketing_shop_url') . '/products', $contact, 'bot_catalogue'));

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

        $url = $this->clicks->wrap(MarketingSettings::get('marketing_shop_url') . '/products/' . ($product->slug ?: $product->sku ?: $product->id), $contact, 'bot_product');

        $message = $this->whatsapp->ctaUrl($contact, $body, 'Buy now', $url, $this->publicImageUrl($product->primary_image_url));
        $message->forceFill(['payload' => array_merge($message->payload ?? [], ['product_id' => $product->id])])->save();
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
