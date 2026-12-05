<?php

namespace Tests\Feature\Marketing;

use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\MarketingClick;
use App\Models\MarketingContact;
use App\Models\MarketingLink;
use App\Models\MarketingMessage;
use App\Models\MarketingTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Marketing\AiSalesAssistant;
use App\Services\Marketing\AutomatedMessages;
use App\Services\Marketing\ClickTracker;
use App\Services\Marketing\MarketingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/** Order updates, abandoned cart, reorder reminders, tracked links, QR welcome, AI assistant. */
class GrowthAutomationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'app-secret';

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Inside sending hours (10am–8pm India time)
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Asia/Kolkata'));

        config(['services.meta.app_secret' => self::SECRET, 'services.chatwoot.whatsapp_webhook_url' => null]);

        foreach ([
            'whatsapp_phone_number_id' => 'PNID',
            'whatsapp_access_token' => 'wa-token',
            'whatsapp_display_number' => '919999999999',
            'marketing_shop_url' => 'https://shop.test',
            'marketing_coupon_code' => 'GREEN10',
        ] as $key => $value) {
            AppSetting::create(['key' => $key, 'value' => $value]);
        }
        MarketingSettings::flush();

        Http::fake(function (HttpRequest $request) {
            return str_contains($request->url(), '/PNID/messages')
                ? Http::response(['messages' => [['id' => 'wamid.out.' . (++$this->sent)]]])
                : Http::response(['error' => ['message' => 'unexpected']], 500);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        MarketingSettings::flush();
        parent::tearDown();
    }

    // ── Order updates ───────────────────────────────────────────────────

    public function test_order_confirmation_is_sent_once_as_template_with_tracked_button(): void
    {
        $this->template('order_update', ['BODY' => 'Hi {{1}}, order {{2}} ({{3}}) is confirmed!', 'URL' => 'https://shop.test/r/{{1}}']);
        AutomatedMessages::saveConfig('order_confirmed', [
            'enabled' => true, 'template_name' => 'order_update', 'template_language' => 'en',
            'body_params' => ['{first_name}', '{order_number}', '{order_total}'],
        ]);

        $order = $this->order(['order_status' => 'pending', 'total_amount' => 1499]);
        $order->update(['order_status' => 'confirmed']);   // OrderObserver → SendOrderUpdate (sync queue)
        $order->update(['order_status' => 'processing']);
        $order->update(['order_status' => 'confirmed']);   // confirmed again: no second message

        $sent = Http::recorded(fn (HttpRequest $r) => ($r['template']['name'] ?? null) === 'order_update');
        $this->assertCount(1, $sent);

        $request = $sent[0][0];
        $this->assertSame('919876543210', $request['to']);
        $this->assertSame(['Asha', $order->order_number, '₹1,499.00'], array_column($request['template']['components'][0]['parameters'], 'text'));
        $this->assertSame('button', $request['template']['components'][1]['type']);

        $token = $request['template']['components'][1]['parameters'][0]['text'];
        $this->assertSame('https://shop.test/dashboards/consumer/orders', MarketingClick::where('token', $token)->value('url'));
        $this->assertDatabaseHas('marketing_automation_runs', ['event' => 'order_confirmed', 'subject_key' => "order:{$order->id}"]);
    }

    public function test_without_a_template_the_old_text_confirmation_is_used(): void
    {
        $order = $this->order(['order_status' => 'pending']);
        $order->update(['order_status' => 'confirmed']);

        // The legacy WhatsAppService (a no-op in tests) sends it; no template goes out and it is claimed once
        Http::assertNotSent(fn (HttpRequest $r) => isset($r['template']));
        $this->assertDatabaseHas('marketing_automation_runs', ['event' => 'order_confirmed', 'subject_key' => "order:{$order->id}", 'message_id' => null]);
    }

    // ── Abandoned cart & reorder ────────────────────────────────────────

    public function test_abandoned_cart_reminder_only_to_subscribed_and_only_once(): void
    {
        $this->template('cart_nudge', ['BODY' => 'Hi {{1}}, your {{2}} is waiting. Use {{3}}: {{4}}']);
        AutomatedMessages::saveConfig('cart_abandoned', [
            'enabled' => true, 'template_name' => 'cart_nudge', 'template_language' => 'en',
            'body_params' => ['{first_name}', '{product_name}', '{coupon}', '{cart_url}'],
        ]);

        $subscribed = $this->cart('9876543210', 'Asha');
        $this->cart('9811111111', 'Not subscribed');
        MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now()]);

        $this->travel(2)->hours();
        $this->artisan('carts:send-abandoned-reminders')->assertSuccessful();
        $this->artisan('carts:send-abandoned-reminders')->assertSuccessful();

        $sent = Http::recorded(fn (HttpRequest $r) => ($r['template']['name'] ?? null) === 'cart_nudge');
        $this->assertCount(1, $sent);
        $params = array_column($sent[0][0]['template']['components'][0]['parameters'], 'text');
        $this->assertSame(['Asha', 'Areca Plate', 'GREEN10'], array_slice($params, 0, 3));
        $this->assertStringStartsWith('https://shop.test/r/', $params[3]);
        $this->assertSame($subscribed->id, (int) explode(':', \App\Models\MarketingAutomationRun::sole()->subject_key)[1]);
    }

    public function test_cart_reminders_switched_off_send_nothing_even_inside_the_reply_window(): void
    {
        $this->cart('9876543210', 'Asha');
        MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now(), 'last_inbound_at' => now()]);

        $this->travel(2)->hours();
        $this->artisan('carts:send-abandoned-reminders')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_test_send_and_inbox_send_fill_the_tracked_button(): void
    {
        $this->template('sale', ['BODY' => 'Hi {{1}}!', 'URL' => 'https://shop.test/r/{{1}}']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson('/api/v1/admin/marketing/campaigns-test', [
            'phone' => '9876543210', 'template_name' => 'sale', 'template_language' => 'en', 'body_params' => ['Asha'],
            'link_url' => 'https://shop.test/products/plate',
        ])->assertOk();

        $contact = MarketingContact::where('wa_id', '919876543210')->sole();
        $this->actingAs($admin)->postJson("/api/v1/admin/marketing/conversations/{$contact->id}/send", [
            'channel' => 'whatsapp', 'kind' => 'template', 'template_name' => 'sale', 'template_language' => 'en', 'body_params' => ['Asha'],
        ])->assertOk();

        $buttons = Http::recorded(fn (HttpRequest $r) => ($r['template']['components'][1]['sub_type'] ?? null) === 'url');
        $this->assertCount(2, $buttons);
        $this->assertSame(['https://shop.test/products/plate', 'https://shop.test'],
            MarketingClick::orderBy('id')->pluck('url')->all());
    }

    public function test_no_marketing_reminders_at_night(): void
    {
        AutomatedMessages::saveConfig('cart_abandoned', ['enabled' => true, 'template_name' => 'cart_nudge', 'template_language' => 'en']);
        $this->cart('9876543210', 'Asha');
        MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now()]);

        Carbon::setTestNow(Carbon::parse('2026-12-05 23:30:00', 'Asia/Kolkata'));
        $this->artisan('carts:send-abandoned-reminders')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_reorder_reminder_after_n_days_unless_they_already_reordered(): void
    {
        AppSetting::create(['key' => 'marketing_reorder_days', 'value' => '30']);
        MarketingSettings::flush();
        AutomatedMessages::saveConfig('reorder', [
            'enabled' => true, 'template_name' => 'reorder_nudge', 'template_language' => 'en', 'body_params' => ['{first_name}', '{product_name}'],
        ]);

        $old = $this->order(['payment_status' => 'paid', 'order_status' => 'delivered']);
        $old->forceFill(['created_at' => now()->subDays(33), 'delivered_at' => now()->subDays(31)])->saveQuietly();
        MarketingContact::where('wa_id', '919876543210')->update(['opted_in_at' => now()]);

        $this->artisan('marketing:automations')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $r) => ($r['template']['name'] ?? null) === 'reorder_nudge'
            && $r['template']['components'][0]['parameters'][1]['text'] === 'Areca Plate');

        // A second customer who already reordered gets nothing
        $this->sent = 0;
        Http::fake(fn () => Http::response(['messages' => [['id' => 'x' . (++$this->sent)]]]));
        $other = $this->order(['payment_status' => 'paid', 'order_status' => 'delivered'], '9822222222');
        $other->forceFill(['created_at' => now()->subDays(33), 'delivered_at' => now()->subDays(31)])->saveQuietly();
        $this->order(['payment_status' => 'paid'], '9822222222');
        MarketingContact::where('wa_id', '919822222222')->update(['opted_in_at' => now()]);

        $this->artisan('marketing:automations')->assertSuccessful();
        Http::assertNotSent(fn (HttpRequest $r) => ($r['to'] ?? null) === '919822222222');
    }

    // ── Tracked links ───────────────────────────────────────────────────

    public function test_tracked_click_redirects_with_utm_and_scores_the_contact_once(): void
    {
        $contact = MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now(), 'score' => 0]);
        $url = app(ClickTracker::class)->wrap('https://shop.test/products/plate', $contact, 'bot_product');
        $token = Str::afterLast($url, '/r/');

        $first = $this->postJson("/api/v1/marketing/r/{$token}")->assertOk()->json('url');
        $this->postJson("/api/v1/marketing/r/{$token}")->assertOk();

        $this->assertSame('https://shop.test/products/plate?utm_source=whatsapp&utm_medium=bot_product', $first);
        $this->assertSame(2, MarketingClick::sole()->clicks);
        $this->assertSame(2, $contact->fresh()->score);
        $this->postJson('/api/v1/marketing/r/unknown123')->assertNotFound();
    }

    public function test_campaign_with_tracked_button_counts_clicks(): void
    {
        $this->template('sale', ['BODY' => 'Hi {{1}}!', 'URL' => 'https://shop.test/r/{{1}}']);
        MarketingContact::create(['wa_id' => '919000000001', 'name' => 'Asha', 'opted_in_at' => now()]);
        $admin = User::factory()->create(['role' => 'admin']);

        $id = $this->actingAs($admin)->postJson('/api/v1/admin/marketing/campaigns', [
            'name' => 'Sale', 'template_name' => 'sale', 'template_language' => 'en', 'body_params' => ['{first_name}'],
            'link_url' => 'https://shop.test/products?sale=1',
        ])->assertCreated()->json('data.id');

        $token = MarketingClick::where('campaign_id', $id)->value('token');
        Http::assertSent(fn (HttpRequest $r) => ($r['template']['components'][1]['parameters'][0]['text'] ?? null) === $token);

        $this->postJson("/api/v1/marketing/r/{$token}")->assertOk();
        $this->assertSame(1, $this->actingAs($admin)->getJson("/api/v1/admin/marketing/campaigns/{$id}")->json('data.stats.clicked'));
    }

    // ── QR on pack / pop-up welcome ─────────────────────────────────────

    public function test_first_scan_of_a_packaging_qr_gets_the_link_welcome_with_coupon(): void
    {
        MarketingLink::create(['code' => 'PACK1', 'name' => 'Plate box', 'channel' => 'packaging',
            'prefill_text' => 'Hi OURTH! I scanned the QR on my pack (ref PACK1)', 'welcome_text' => 'Thanks for scanning, {first_name}! Code GREEN10 = 10% off 🌿']);

        $this->whatsapp('919876543210', 'Hi OURTH! I scanned the QR on my pack (ref PACK1)', 'Asha');
        $this->whatsapp('919876543210', 'Hi OURTH! I scanned the QR on my pack (ref PACK1)', 'Asha');

        $welcomes = Http::recorded(fn (HttpRequest $r) => str_contains((string) ($r['interactive']['body']['text'] ?? ''), 'GREEN10'));
        $this->assertCount(1, $welcomes);
        $this->assertStringContainsString('Thanks for scanning, Asha!', $welcomes[0][0]['interactive']['body']['text']);
        $this->assertSame('link', MarketingContact::sole()->source);
    }

    // ── AI sales assistant ──────────────────────────────────────────────

    public function test_ai_reply_is_sent_with_tracked_links_and_its_signals_update_the_lead(): void
    {
        $product = Product::factory()->create(['name' => 'Areca Bowl', 'slug' => 'areca-bowl', 'category' => 'bowls']);
        $this->fakeAi([
            'reply' => 'Our Areca Bowl is ₹12 each. Order here: https://shop.test/products/areca-bowl',
            'handoff' => true, 'handoff_reason' => 'wants 5000 pcs quote',
            'product_ids' => [$product->id], 'bulk_inquiry' => true, 'quantity' => '5000', 'city' => 'Pune',
            'usage' => ['model' => 'claude-opus-5-5', 'input' => 900, 'cache_read' => 800, 'output' => 60],
        ]);

        $this->whatsapp('919876543210', 'Hi');                                 // first message: AI reply + menu buttons
        $this->whatsapp('919876543210', 'Need 5000 bowls in Pune, best price?');

        $contact = MarketingContact::sole();
        $this->assertTrue($contact->needs_human);
        $this->assertContains('b2b', $contact->tags);
        $this->assertContains('interest:bowls', $contact->tags);

        $aiMessage = MarketingMessage::where('direction', 'out')->get()->first(fn ($m) => $m->payload['ai'] ?? false);
        $this->assertStringContainsString('https://shop.test/r/', $aiMessage->body);
        $this->assertSame('5000', $aiMessage->payload['ai_signals']['quantity']);
        Http::assertSent(fn (HttpRequest $r) => ($r['interactive']['type'] ?? null) === 'button'
            && str_contains($r['interactive']['body']['text'], 'Areca Bowl is ₹12'));
    }

    public function test_when_ai_fails_the_chat_goes_to_a_person(): void
    {
        $this->fakeAi(null);

        $this->whatsapp('919876543210', 'Hi');
        $this->whatsapp('919876543210', 'Do you ship to Goa?');

        $this->assertTrue(MarketingContact::sole()->needs_human);
    }

    public function test_summary_reports_whatsapp_revenue_from_clicks_and_messages(): void
    {
        $order = $this->order(['payment_status' => 'paid', 'total_amount' => 800]);
        $contact = MarketingContact::where('wa_id', '919876543210')->sole();
        MarketingClick::create(['token' => 'abc12345', 'contact_id' => $contact->id, 'url' => 'https://shop.test', 'first_clicked_at' => now()->subDay()]);
        $order->forceFill(['created_at' => now()])->saveQuietly();

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/marketing/summary')
            ->assertOk()
            ->assertJsonPath('data.clicks_30d', 1)
            ->assertJsonPath('data.whatsapp_revenue_30d.orders', 1)
            ->assertJsonPath('data.whatsapp_revenue_30d.revenue', 800);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function fakeAi(?array $result): void
    {
        $ai = Mockery::mock(AiSalesAssistant::class);
        $ai->shouldReceive('enabled')->andReturn(true);
        $ai->shouldReceive('withinDailyLimit')->andReturn(true);
        $ai->shouldReceive('answer')->andReturn($result);
        $this->app->instance(AiSalesAssistant::class, $ai);
    }

    private function template(string $name, array $parts): void
    {
        $components = [['type' => 'BODY', 'text' => $parts['BODY']]];
        if (isset($parts['URL'])) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Open', 'url' => $parts['URL']]]];
        }
        MarketingTemplate::create(['name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'components' => $components]);
    }

    private function order(array $attributes = [], string $phone = '9876543210'): Order
    {
        $user = User::where('phone', $phone)->first() ?? User::factory()->create(['phone' => $phone, 'name' => 'Asha Rao']);
        $product = Product::where('name', 'Areca Plate')->first() ?? Product::factory()->create(['name' => 'Areca Plate', 'slug' => 'areca-plate']);
        MarketingContact::firstOrCreate(['wa_id' => '91' . $phone], ['user_id' => $user->id, 'name' => $user->name]);

        $order = Order::create(array_merge([
            'user_id' => $user->id, 'vendor_id' => $product->vendor_id, 'order_number' => 'ORD-' . strtoupper(Str::random(8)), 'uuid' => Str::uuid(),
            'order_status' => 'confirmed', 'payment_status' => 'pending', 'subtotal' => 500, 'total_amount' => 500,
            'delivery_address_line1' => '1 Eco St', 'delivery_city' => 'Pune', 'delivery_state' => 'Maharashtra',
            'delivery_postal_code' => '411001', 'delivery_phone' => $phone,
        ], $attributes));

        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'product_sku' => $product->sku, 'quantity' => 1, 'unit_price' => 500, 'total_price' => 500]);

        return $order;
    }

    private function cart(string $phone, string $name): Cart
    {
        $user = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $product = Product::where('name', 'Areca Plate')->first() ?? Product::factory()->create(['name' => 'Areca Plate']);
        $cart = Cart::create(['user_id' => $user->id, 'vendor_id' => $product->vendor_id]);
        CartItem::create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100, 'total_price' => 200]);

        return $cart;
    }

    private function whatsapp(string $from, string $text, string $name = 'Customer'): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => $name]]],
            'messages' => [['id' => 'wamid.in.' . Str::random(10), 'from' => $from, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);

        $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
        ], $body)->assertOk();
    }
}
