<?php

namespace App\Services\Marketing;

use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\MarketingAutomationRun;
use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Services\WhatsAppService;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic WhatsApp messages sent as approved templates, because a customer who
 * hasn't written in 24 hours can't receive anything else:
 *   order updates (utility, to every customer), abandoned cart and reorder
 *   reminders (marketing, subscribed contacts only, 10am–8pm).
 * Each one is sent at most once per order / cart.
 */
class AutomatedMessages
{
    /** event => [category, label, available placeholders] */
    public const EVENTS = [
        'order_confirmed' => ['utility', 'Order confirmed', ['{first_name}', '{name}', '{order_number}', '{order_total}', '{order_url}']],
        'order_shipped' => ['utility', 'Order shipped', ['{first_name}', '{name}', '{order_number}', '{tracking_url}', '{order_url}']],
        'order_delivered' => ['utility', 'Order delivered', ['{first_name}', '{name}', '{order_number}', '{product_name}', '{reorder_url}']],
        'cart_abandoned' => ['marketing', 'Abandoned cart', ['{first_name}', '{name}', '{product_name}', '{cart_url}', '{coupon}']],
        'reorder' => ['marketing', 'Reorder reminder', ['{first_name}', '{name}', '{product_name}', '{reorder_url}', '{coupon}', '{days}']],
    ];

    /** Placeholders that are links: they're sent as tracked links. */
    private const URL_TOKENS = ['{order_url}', '{tracking_url}', '{reorder_url}', '{cart_url}'];

    public function __construct(private WhatsAppCloud $whatsapp, private ContactService $contacts, private ClickTracker $clicks) {}

    /** @return array{enabled: bool, template_name: string, template_language: string, body_params: string[]} */
    public static function config(string $event): array
    {
        $saved = json_decode((string) AppSetting::where('key', "marketing_auto_{$event}")->value('value'), true) ?: [];

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'template_name' => (string) ($saved['template_name'] ?? ''),
            'template_language' => (string) ($saved['template_language'] ?? 'en'),
            'body_params' => array_values((array) ($saved['body_params'] ?? [])),
        ];
    }

    public static function saveConfig(string $event, array $config): void
    {
        AppSetting::updateOrCreate(['key' => "marketing_auto_{$event}"], ['value' => json_encode([
            'enabled' => (bool) ($config['enabled'] ?? false),
            'template_name' => trim((string) ($config['template_name'] ?? '')),
            'template_language' => trim((string) ($config['template_language'] ?? 'en')) ?: 'en',
            'body_params' => array_values(array_map('strval', (array) ($config['body_params'] ?? []))),
        ])]);
    }

    // ── Order updates ───────────────────────────────────────────────────

    public function orderUpdate(Order $order, string $status): void
    {
        $event = ['confirmed' => 'order_confirmed', 'dispatched' => 'order_shipped', 'delivered' => 'order_delivered'][$status] ?? null;
        $order->loadMissing('user', 'items.product');
        $phone = $order->delivery_phone ?: $order->user?->phone;

        if (! $event || ! $phone) {
            return;
        }

        $shop = rtrim(MarketingSettings::get('marketing_shop_url'), '/');
        $product = $order->items->sortByDesc('total_price')->first()?->product;

        $context = [
            '{order_number}' => $order->order_number,
            '{order_total}' => '₹' . number_format((float) $order->total_amount, 2),
            '{order_url}' => "{$shop}/dashboards/consumer/orders",
            '{tracking_url}' => $order->tracking_url ?: "{$shop}/dashboards/consumer/orders",
            '{product_name}' => $product?->name ?? 'your order',
            '{reorder_url}' => $product ? "{$shop}/products/" . ($product->slug ?: $product->sku ?: $product->id) : "{$shop}/products",
        ];

        $buttonUrl = ['order_confirmed' => $context['{order_url}'], 'order_shipped' => $context['{tracking_url}'], 'order_delivered' => $context['{reorder_url}']][$event];

        // Before templates are set up, keep the old plain-text confirmation
        $fallback = $event === 'order_confirmed' ? fn () => (new WhatsAppService())->sendOrderConfirmation($order) : null;

        $this->send($event, "order:{$order->id}", $phone, $order->user?->name, $context, $buttonUrl, requiresConsent: false, fallback: $fallback);
    }

    // ── Abandoned carts ─────────────────────────────────────────────────

    /** Carts left with items for at least the configured delay (default 60 min), within the last day. */
    public function abandonedCarts(): int
    {
        if (! $this->inSendingHours()) {
            return 0;
        }

        $delay = max(15, (int) (MarketingSettings::get('marketing_cart_delay_minutes') ?: 60));
        $shop = rtrim(MarketingSettings::get('marketing_shop_url'), '/');
        $sent = 0;

        Cart::with(['user', 'items.product'])
            ->whereHas('items')->whereNotNull('user_id')
            ->whereBetween('updated_at', [now()->subDay(), now()->subMinutes($delay)])
            ->get()
            ->each(function (Cart $cart) use ($shop, &$sent) {
                $user = $cart->user;

                if (! $user?->phone || $user->orders()->where('payment_status', 'paid')->where('created_at', '>=', $cart->updated_at)->exists()) {
                    return;
                }

                $context = [
                    '{product_name}' => $cart->items->first()?->product?->name ?? 'your items',
                    '{cart_url}' => "{$shop}/cart",
                    '{coupon}' => MarketingSettings::get('marketing_coupon_code'),
                ];

                $fallback = fn (MarketingContact $contact) => $contact->whatsappWindowOpen()
                    ? $this->whatsapp->text($contact, MarketingSettings::personalize("🌿 Hi {first_name}, you left {$context['{product_name}']} in your OURTH cart! Complete your order: ", $contact)
                        . $this->clicks->wrap($context['{cart_url}'], $contact, 'cart_abandoned'))
                    : null;

                if ($this->send('cart_abandoned', "cart:{$cart->id}:{$cart->updated_at->timestamp}", $user->phone, $user->name, $context, $context['{cart_url}'], requiresConsent: true, fallback: $fallback)) {
                    $sent++;
                }
            });

        return $sent;
    }

    // ── Reorder reminders ───────────────────────────────────────────────

    /** Customers whose order arrived N days ago (default 30) and who haven't ordered since. */
    public function reorderReminders(): int
    {
        if (! $this->inSendingHours() || ! self::config('reorder')['enabled']) {
            return 0;
        }

        $days = max(3, (int) (MarketingSettings::get('marketing_reorder_days') ?: 30));
        $shop = rtrim(MarketingSettings::get('marketing_shop_url'), '/');
        $sent = 0;

        Order::with(['user', 'items.product'])
            ->where('payment_status', 'paid')->whereNotNull('user_id')
            ->whereBetween(DB::raw('COALESCE(delivered_at, created_at)'), [now()->subDays($days + 7), now()->subDays($days)])
            ->get()
            ->each(function (Order $order) use ($days, $shop, &$sent) {
                $hasNewerOrder = Order::where('user_id', $order->user_id)->where('payment_status', 'paid')->where('created_at', '>', $order->created_at)->exists();
                $product = $order->items->sortByDesc('total_price')->first()?->product;

                if ($hasNewerOrder || ! $product) {
                    return;
                }

                $url = "{$shop}/products/" . ($product->slug ?: $product->sku ?: $product->id);
                $context = [
                    '{product_name}' => $product->name,
                    '{reorder_url}' => $url,
                    '{coupon}' => MarketingSettings::get('marketing_coupon_code'),
                    '{days}' => (string) $days,
                ];

                if ($this->send('reorder', "order:{$order->id}", $order->delivery_phone ?: $order->user?->phone, $order->user?->name, $context, $url, requiresConsent: true)) {
                    $sent++;
                }
            });

        return $sent;
    }

    // ── Core ────────────────────────────────────────────────────────────

    /**
     * @param  callable|null  $fallback  used when no template is configured for the event
     */
    private function send(string $event, string $subjectKey, ?string $phone, ?string $name, array $context, string $buttonUrl, bool $requiresConsent, ?callable $fallback = null): ?MarketingMessage
    {
        if (! $phone || ! PhoneNumber::toE164Digits($phone) || ! $this->whatsapp->configured()) {
            return null;
        }

        [$contact] = $this->contacts->forWhatsApp($phone, $name, 'website_order');

        if ($requiresConsent && ! $contact->isSubscribed()) {
            return null;
        }

        $config = self::config($event);

        if (! $config['enabled'] || $config['template_name'] === '') {
            if ($fallback && $this->claim($event, $subjectKey, $contact)) {
                $result = $fallback($contact);

                return $result instanceof MarketingMessage ? $result : null;
            }

            return null;
        }

        $run = $this->claim($event, $subjectKey, $contact);
        if (! $run) {
            return null; // already sent for this order / cart
        }

        $context += [
            '{first_name}' => $contact->firstName(),
            '{name}' => $contact->name ?: 'there',
        ];

        $params = array_map(function ($param) use ($context, $contact, $event) {
            $value = strtr((string) $param, $context);
            foreach (self::URL_TOKENS as $token) {
                if (str_contains((string) $param, $token) && isset($context[$token])) {
                    $value = str_replace($context[$token], $this->clicks->wrap($context[$token], $contact, $event), $value);
                }
            }

            return $value;
        }, $config['body_params']);

        [$button] = $this->clicks->templateButton($config['template_name'], $config['template_language'], $buttonUrl, $contact, $event);

        $message = $this->whatsapp->template($contact, $config['template_name'], $config['template_language'], $params, null, [], [$button]);
        $message->forceFill(['payload' => array_merge($message->payload ?? [], ['automation' => $event])])->save();
        $run->update(['message_id' => $message->id]);

        if ($message->status === 'failed') {
            Log::warning("Automated WhatsApp '{$event}' failed for {$subjectKey}: {$message->error}");
        }

        return $message;
    }

    /** Records that this event was sent for this subject; false if it already was. */
    private function claim(string $event, string $subjectKey, MarketingContact $contact): ?MarketingAutomationRun
    {
        try {
            return MarketingAutomationRun::create(['event' => $event, 'subject_key' => $subjectKey, 'contact_id' => $contact->id]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** Marketing reminders go out between 10am and 8pm India time only. */
    private function inSendingHours(): bool
    {
        $hour = (int) now('Asia/Kolkata')->format('G');

        return $hour >= 10 && $hour < 20;
    }
}
