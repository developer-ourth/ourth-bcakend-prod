<?php

namespace App\Services\Marketing;

use App\Models\AppSetting;

/**
 * Marketing settings, editable from the admin dashboard (stored in app_settings).
 * Secrets (access tokens) are listed in AppSetting::SECRET_KEYS and never returned to the browser.
 */
class MarketingSettings
{
    /** Editable keys and their defaults. */
    public const DEFAULTS = [
        'whatsapp_phone_number_id' => '',
        'whatsapp_business_account_id' => '',
        'whatsapp_display_number' => '',
        'marketing_bot_enabled' => 'true',
        'marketing_welcome_text' => "Hi {first_name}! 🌿 Welcome to OURTH: 100% natural, compostable tableware.\nHow can we help you today?",
        'marketing_handoff_text' => 'Thanks! A team member will reply here shortly (Mon–Sat, 10am–7pm).',
        'marketing_bulk_text' => "Great! For a bulk quote please share:\n1) Products you need\n2) Quantity\n3) Delivery city\nOur team will send you the best price.",
        'marketing_hot_score' => '40',
        'marketing_shop_url' => 'https://www.healingourth.com',
        'instagram_account_id' => '',
        'instagram_page_id' => '',
        // AI sales assistant (needs ANTHROPIC_API_KEY on the server)
        'marketing_ai_enabled' => 'false',
        'marketing_ai_business_info' => '',
        'marketing_ai_daily_limit' => '30',
        // Automatic messages
        'marketing_coupon_code' => '',
        'marketing_cart_delay_minutes' => '60',
        'marketing_reorder_days' => '30',
        // Website "Get offers on WhatsApp" pop-up (public: read by the website)
        'website_whatsapp_popup_enabled' => 'false',
        'website_whatsapp_popup_link_code' => '',
        'website_whatsapp_popup_title' => 'Get 10% off on WhatsApp 🌿',
        'website_whatsapp_popup_text' => 'Chat with us on WhatsApp for offers, bulk prices and order updates.',
        'website_whatsapp_popup_delay' => '15',
    ];

    private static ?array $cache = null;

    public static function get(string $key): string
    {
        self::$cache ??= AppSetting::whereIn('key', array_merge(array_keys(self::DEFAULTS), AppSetting::SECRET_KEYS))
            ->pluck('value', 'key')->all();

        $value = self::$cache[$key] ?? null;

        return filled($value) ? (string) $value : (string) (self::DEFAULTS[$key] ?? env(strtoupper($key), ''));
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function botEnabled(): bool
    {
        return self::get('marketing_bot_enabled') === 'true';
    }

    public static function hotScore(): int
    {
        return max(1, (int) self::get('marketing_hot_score'));
    }

    /** Public settings for the dashboard: every editable key plus which secrets are set. */
    public static function forDashboard(): array
    {
        $values = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $values[$key] = self::get($key);
        }

        $values['whatsapp_access_token_set'] = filled(self::get('whatsapp_access_token'));
        $values['instagram_access_token_set'] = filled(self::get('instagram_access_token'));
        $values['ai_key_set'] = filled(config('services.anthropic.api_key'));
        $values['ai_model'] = (string) config('services.anthropic.sales_model');

        return $values;
    }

    public static function waLink(string $text): ?string
    {
        $number = preg_replace('/\D/', '', self::get('whatsapp_display_number'));

        return $number ? "https://wa.me/{$number}?text=" . rawurlencode($text) : null;
    }

    public static function personalize(string $text, \App\Models\MarketingContact $contact): string
    {
        return strtr($text, [
            '{name}' => $contact->name ?: 'there',
            '{first_name}' => $contact->firstName(),
            '{phone}' => $contact->wa_id ? '+' . $contact->wa_id : '',
        ]);
    }
}
