<?php

namespace Tests\Feature\Marketing;

use App\Jobs\Marketing\NotifyHotLead;
use App\Models\AppSetting;
use App\Models\MarketingAutoReply;
use App\Models\MarketingCampaign;
use App\Models\MarketingContact;
use App\Models\MarketingEnrollment;
use App\Models\MarketingLink;
use App\Models\MarketingMessage;
use App\Models\MarketingSequence;
use App\Models\MarketingTemplate;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Marketing\CampaignService;
use App\Services\Marketing\ContactService;
use App\Services\Marketing\MarketingSettings;
use App\Services\Marketing\SequenceService;
use App\Services\Marketing\WhatsAppCloud;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppMarketingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'app-secret';

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.app_secret' => self::SECRET, 'services.chatwoot.whatsapp_webhook_url' => null]);

        foreach ([
            'whatsapp_phone_number_id' => 'PNID',
            'whatsapp_access_token' => 'wa-token',
            'whatsapp_business_account_id' => 'WABA',
            'whatsapp_display_number' => '919999999999',
            'instagram_page_id' => 'PAGE',
            'instagram_access_token' => 'ig-token',
            'instagram_account_id' => 'IGACC',
            'marketing_shop_url' => 'https://shop.test',
        ] as $key => $value) {
            AppSetting::create(['key' => $key, 'value' => $value]);
        }
        MarketingSettings::flush();

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/PNID/messages')) {
                return Http::response(['messages' => [['id' => 'wamid.out.' . (++$this->sent)]]]);
            }
            if (str_contains($url, '/PAGE/messages')) {
                return Http::response(['recipient_id' => 'x', 'message_id' => 'm_out_' . (++$this->sent)]);
            }
            if (str_contains($url, '/replies')) {
                return Http::response(['id' => 'reply_1']);
            }
            if (str_contains($url, 'WABA/message_templates')) {
                return Http::response(['data' => [[
                    'name' => 'diwali_offer', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING',
                    'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, get {{2}} off this Diwali!']],
                ]]]);
            }

            return Http::response(['error' => ['message' => 'unexpected ' . $url]], 500);
        });
    }

    protected function tearDown(): void
    {
        MarketingSettings::flush();
        parent::tearDown();
    }

    // ── WhatsApp inbound, consent and bot ───────────────────────────────

    public function test_first_whatsapp_message_creates_subscribed_contact_and_gets_welcome_menu(): void
    {
        $this->whatsappMessage('919876543210', 'Hi, do you have plates?', 'Asha');

        $contact = MarketingContact::where('wa_id', '919876543210')->sole();
        $this->assertSame('Asha', $contact->name);
        $this->assertSame('whatsapp_inbound', $contact->source);
        $this->assertTrue($contact->isSubscribed());
        $this->assertSame(1, $contact->unread_count);
        $this->assertSame(10, $contact->score);
        $this->assertSame('engaged', $contact->stage);

        $this->assertDatabaseHas('marketing_messages', ['contact_id' => $contact->id, 'direction' => 'in', 'body' => 'Hi, do you have plates?']);

        // Welcome menu with three reply buttons, logged as an automated outbound message
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/PNID/messages')
            && $r['to'] === '919876543210'
            && $r['interactive']['type'] === 'button'
            && count($r['interactive']['action']['buttons']) === 3
            && str_contains($r['interactive']['body']['text'], 'Hi Asha!'));
        $this->assertDatabaseHas('marketing_messages', ['contact_id' => $contact->id, 'direction' => 'out', 'status' => 'sent', 'sent_by_user_id' => null]);
    }

    public function test_duplicate_webhook_delivery_is_ignored(): void
    {
        $payload = $this->whatsappPayload('919876543210', 'Hello', 'Asha', 'wamid.same');
        $this->postSigned('/api/v1/webhooks/whatsapp', $payload)->assertOk();
        $this->postSigned('/api/v1/webhooks/whatsapp', $payload)->assertOk();

        $this->assertSame(1, MarketingMessage::where('direction', 'in')->count());
    }

    public function test_stop_unsubscribes_and_hi_does_not_resubscribe_but_start_does(): void
    {
        $this->whatsappMessage('919876543210', 'Hi');
        $this->whatsappMessage('919876543210', 'STOP');

        $contact = MarketingContact::sole();
        $this->assertFalse($contact->isSubscribed());
        $this->assertSame('lost', $contact->stage);
        Http::assertSent(fn (HttpRequest $r) => str_contains((string) ($r['text']['body'] ?? ''), 'unsubscribed'));

        $this->whatsappMessage('919876543210', 'hi again');
        $this->assertFalse($contact->fresh()->isSubscribed());

        $this->whatsappMessage('919876543210', 'start');
        $this->assertTrue($contact->fresh()->isSubscribed());
    }

    public function test_bulk_order_button_tags_b2b_hands_off_and_flags_hot_lead(): void
    {
        Bus::fake([NotifyHotLead::class]);
        AppSetting::create(['key' => 'marketing_hot_score', 'value' => '25']);
        MarketingSettings::flush();

        $this->whatsappMessage('919876543210', 'Hi');
        $this->whatsappButton('919876543210', 'menu_bulk', '📦 Bulk / B2B order');

        $contact = MarketingContact::sole();
        $this->assertContains('b2b', $contact->tags);
        $this->assertTrue($contact->needs_human);
        $this->assertSame(30, $contact->score);
        $this->assertSame('qualified', $contact->stage);
        Bus::assertDispatched(NotifyHotLead::class, fn ($job) => $job->contactId === $contact->id);
        Http::assertSent(fn (HttpRequest $r) => str_contains((string) ($r['text']['body'] ?? ''), 'bulk quote'));
    }

    public function test_shop_button_sends_product_list_and_product_choice_sends_buy_card(): void
    {
        $product = Product::factory()->create(['name' => 'Areca Plate 10in', 'base_price' => 300, 'discounted_price' => 250, 'slug' => 'areca-plate-10', 'is_active' => true]);

        $this->whatsappMessage('919876543210', 'Hi');
        $this->whatsappButton('919876543210', 'menu_shop', '🛒 Shop products');

        Http::assertSent(fn (HttpRequest $r) => ($r['interactive']['type'] ?? null) === 'list'
            && $r['interactive']['action']['sections'][0]['rows'][0]['id'] === "product_{$product->id}"
            && str_contains($r['interactive']['action']['sections'][0]['rows'][0]['description'], '₹250'));

        $this->whatsappList('919876543210', "product_{$product->id}", 'Areca Plate 10in');

        Http::assertSent(fn (HttpRequest $r) => ($r['interactive']['type'] ?? null) === 'cta_url'
            && str_starts_with($r['interactive']['action']['parameters']['url'], 'https://shop.test/r/'));
        $this->assertDatabaseHas('marketing_clicks', ['url' => 'https://shop.test/products/areca-plate-10', 'source' => 'bot_product']);
        $this->assertContains('interest:food', MarketingContact::sole()->tags);
    }

    public function test_keyword_rule_answers_and_bot_stays_quiet_after_a_person_replies(): void
    {
        MarketingAutoReply::create(['channel' => 'whatsapp', 'keywords' => ['price'], 'reply_text' => 'Prices start at ₹199', 'action' => 'text']);

        $this->whatsappMessage('919876543210', 'Hi');
        $this->whatsappMessage('919876543210', 'What is the PRICE?');
        Http::assertSent(fn (HttpRequest $r) => ($r['text']['body'] ?? null) === 'Prices start at ₹199');
        $this->assertSame(1, MarketingAutoReply::sole()->hits);

        // A team member answers from the inbox: the bot must not talk over them
        $contact = MarketingContact::sole();
        $agent = User::factory()->create(['role' => 'marketing']);
        $this->actingAs($agent)->postJson("/api/v1/admin/marketing/conversations/{$contact->id}/send", [
            'channel' => 'whatsapp', 'kind' => 'text', 'text' => 'Hi! Riya here.',
        ])->assertOk();

        $before = $this->sent;
        $this->whatsappMessage('919876543210', 'price for 500 pcs?');
        $this->assertSame($before, $this->sent);
    }

    public function test_delivery_statuses_update_messages_and_never_go_backwards(): void
    {
        $contact = MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now()]);
        $message = app(WhatsAppCloud::class)->text($contact, 'hello');
        $wamid = $message->external_id;

        $this->postSigned('/api/v1/webhooks/whatsapp', $this->statusPayload($wamid, 'read'))->assertOk();
        $this->postSigned('/api/v1/webhooks/whatsapp', $this->statusPayload($wamid, 'delivered'))->assertOk();

        $message->refresh();
        $this->assertSame('read', $message->status);
        $this->assertNotNull($message->read_at);

        $failed = app(WhatsAppCloud::class)->text($contact, 'again');
        $this->postSigned('/api/v1/webhooks/whatsapp', $this->statusPayload($failed->external_id, 'failed', [['code' => 131026, 'title' => 'Message undeliverable']]))->assertOk();
        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertStringContainsString('131026', $failed->fresh()->error);
    }

    // ── Tracked links and Instagram ─────────────────────────────────────

    public function test_tracked_link_counts_clicks_and_attributes_the_lead(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $link = $this->actingAs($admin)->postJson('/api/v1/admin/marketing/links', ['name' => 'IG bio', 'channel' => 'instagram_bio', 'code' => 'igbio'])
            ->assertOk()->json('data');

        $this->assertSame('IGBIO', $link['code']);
        $this->assertSame('https://shop.test/wa/igbio', $link['share_url']);

        $click = $this->postJson('/api/v1/marketing/links/igbio/click')->assertOk()->json('url');
        $this->assertStringStartsWith('https://wa.me/919999999999?text=', $click);
        $this->assertSame(1, MarketingLink::sole()->clicks);

        $this->whatsappMessage('919811111111', urldecode(Str::after($click, 'text=')));

        $contact = MarketingContact::where('wa_id', '919811111111')->sole();
        $this->assertSame('link', $contact->source);
        $this->assertSame('IGBIO', $contact->source_ref);
        $this->assertContains('link:igbio', $contact->tags);
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/v1/admin/marketing/links')->json('data.0.leads'));
    }

    public function test_instagram_dm_gets_whatsapp_button_and_ref_code_merges_the_contact(): void
    {
        $this->postSigned('/api/v1/webhooks/instagram', ['object' => 'instagram', 'entry' => [['id' => 'IGACC', 'messaging' => [[
            'sender' => ['id' => 'IGSID1'], 'recipient' => ['id' => 'IGACC'], 'timestamp' => 1,
            'message' => ['mid' => 'mid.1', 'text' => 'Do you deliver to Pune?'],
        ]]]]])->assertOk();

        $ig = MarketingContact::where('ig_user_id', 'IGSID1')->sole();
        $this->assertSame('instagram_dm', $ig->source);
        $this->assertNull($ig->wa_id);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/PAGE/messages')
            && $r['recipient']['id'] === 'IGSID1'
            && $r['message']['attachment']['payload']['buttons'][0]['title'] === 'Chat on WhatsApp'
            && str_contains(urldecode($r['message']['attachment']['payload']['buttons'][0]['url']), "(ref {$ig->ref_code})"));

        // They tap the button and send the pre-filled WhatsApp message
        $this->whatsappMessage('919822222222', "Hi OURTH! I found you on Instagram 🌿 (ref {$ig->ref_code})", 'Priya');

        $merged = MarketingContact::where('wa_id', '919822222222')->sole();
        $this->assertSame('IGSID1', $merged->ig_user_id);
        $this->assertSame('instagram_dm', $merged->source);
        $this->assertSame(1, MarketingContact::count());
        $this->assertSame(2, $merged->messages()->where('direction', 'in')->count());
    }

    public function test_instagram_comment_with_keyword_gets_private_dm_and_public_reply(): void
    {
        MarketingAutoReply::create([
            'channel' => 'instagram_comment', 'keywords' => ['price'], 'reply_text' => 'Hi {first_name}! Prices inside 🌿',
            'action' => 'wa_link', 'public_reply' => 'Sent you a DM! 📩', 'add_tag' => 'ig-price',
        ]);

        $comment = fn (string $id, string $text) => $this->postSigned('/api/v1/webhooks/instagram', ['object' => 'instagram', 'entry' => [['id' => 'IGACC', 'changes' => [[
            'field' => 'comments',
            'value' => ['id' => $id, 'text' => $text, 'from' => ['id' => 'IGSID9', 'username' => 'riya.eco'], 'media' => ['id' => 'MEDIA1']],
        ]]]]])->assertOk();

        $comment('C1', 'Love this! Price please?');
        $comment('C2', 'So pretty 😍');

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/PAGE/messages')
            && ($r['recipient']['comment_id'] ?? null) === 'C1'
            && str_contains($r['message']['text'], 'wa.me/919999999999'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'C1/replies') && $r['message'] === 'Sent you a DM! 📩');
        Http::assertNotSent(fn (HttpRequest $r) => ($r['recipient']['comment_id'] ?? null) === 'C2');

        $contact = MarketingContact::where('ig_user_id', 'IGSID9')->sole();
        $this->assertSame('riya.eco', $contact->ig_username);
        $this->assertContains('ig-price', $contact->tags);
    }

    // ── Campaigns ───────────────────────────────────────────────────────

    public function test_campaign_reaches_only_subscribed_contacts_and_reports_replies_and_orders(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/v1/admin/marketing/templates/sync')->assertOk();
        $this->assertSame(2, MarketingTemplate::sole()->bodyParamCount());

        $buyer = User::factory()->create(['phone' => '9000000001']);
        $a = MarketingContact::create(['wa_id' => '919000000001', 'name' => 'Asha Rao', 'opted_in_at' => now(), 'stage' => 'engaged', 'user_id' => $buyer->id]);
        MarketingContact::create(['wa_id' => '919000000002', 'name' => 'Bina', 'opted_in_at' => now(), 'stage' => 'customer']);
        MarketingContact::create(['wa_id' => '919000000003', 'name' => 'Opted out', 'opted_in_at' => now(), 'opted_out_at' => now(), 'stage' => 'engaged']);
        MarketingContact::create(['wa_id' => '919000000004', 'name' => 'Never opted in', 'stage' => 'engaged']);

        $this->actingAs($admin)->postJson('/api/v1/admin/marketing/audience/preview', ['audience' => ['stages' => ['engaged', 'customer']]])
            ->assertOk()->assertJsonPath('data.count', 2);

        $id = $this->actingAs($admin)->postJson('/api/v1/admin/marketing/campaigns', [
            'name' => 'Diwali', 'template_name' => 'diwali_offer', 'template_language' => 'en',
            'body_params' => ['{first_name}', '20%'], 'audience' => ['stages' => ['engaged', 'customer']],
        ])->assertCreated()->json('data.id');

        // Queue is synchronous in tests, so every message has been sent
        Http::assertSent(fn (HttpRequest $r) => ($r['to'] ?? null) === '919000000001'
            && $r['template']['components'][0]['parameters'][0]['text'] === 'Asha'
            && $r['template']['components'][0]['parameters'][1]['text'] === '20%');
        Http::assertNotSent(fn (HttpRequest $r) => in_array($r['to'] ?? null, ['919000000003', '919000000004'], true));
        $this->assertSame('Hi Asha, get 20% off this Diwali!', MarketingMessage::where('campaign_id', $id)->where('contact_id', $a->id)->value('body'));

        // Asha replies and buys
        $this->whatsappMessage('919000000001', 'Interested!');
        Order::create([
            'user_id' => $buyer->id, 'vendor_id' => Vendor::factory()->create()->id, 'order_number' => 'ORD-DIWALI1', 'uuid' => Str::uuid(),
            'order_status' => 'confirmed', 'payment_status' => 'paid', 'subtotal' => 500, 'total_amount' => 500,
            'delivery_address_line1' => 'x', 'delivery_city' => 'Pune', 'delivery_state' => 'Maharashtra', 'delivery_postal_code' => '411001', 'delivery_phone' => '9000000001',
        ]);

        app(CampaignService::class)->tick();

        $data = $this->actingAs($admin)->getJson("/api/v1/admin/marketing/campaigns/{$id}")->assertOk()->json('data');
        $this->assertSame('sent', $data['status']);
        $this->assertSame(2, $data['stats']['recipients']);
        $this->assertSame(2, $data['stats']['sent']);
        $this->assertSame(1, $data['stats']['replied']);
        $this->assertSame(1, $data['stats']['orders']);
        $this->assertEquals(500, $data['stats']['revenue']);
    }

    public function test_scheduled_campaign_starts_when_due(): void
    {
        MarketingContact::create(['wa_id' => '919000000001', 'opted_in_at' => now()]);
        $campaign = MarketingCampaign::create(['name' => 'Later', 'template_name' => 'hello', 'template_language' => 'en', 'status' => 'scheduled', 'scheduled_at' => now()->addHour()]);

        app(CampaignService::class)->tick();
        $this->assertSame('scheduled', $campaign->fresh()->status);

        $this->travel(2)->hours();
        app(CampaignService::class)->tick();
        app(CampaignService::class)->tick();
        $this->assertSame('sent', $campaign->fresh()->status);
        $this->assertSame(1, $campaign->fresh()->recipients_count);
    }

    // ── Sequences, orders, inbox rules ──────────────────────────────────

    public function test_sequence_sends_steps_on_schedule_and_stops_when_they_reply(): void
    {
        MarketingSequence::create(['name' => 'Welcome', 'trigger_source' => 'whatsapp_inbound', 'steps' => [
            ['delay_hours' => 1, 'template_name' => 'welcome_1', 'template_language' => 'en', 'body_params' => ['{first_name}']],
            ['delay_hours' => 48, 'template_name' => 'welcome_2', 'template_language' => 'en', 'body_params' => []],
        ]]);

        $this->whatsappMessage('919876543210', 'Hi', 'Asha');
        $enrollment = MarketingEnrollment::sole();
        $this->assertSame('active', $enrollment->status);

        $sequences = app(SequenceService::class);
        $this->assertSame(0, $sequences->runDue(app(WhatsAppCloud::class)));

        $this->travel(2)->hours();
        $this->assertSame(1, $sequences->runDue(app(WhatsAppCloud::class)));
        Http::assertSent(fn (HttpRequest $r) => ($r['template']['name'] ?? null) === 'welcome_1' && $r['template']['components'][0]['parameters'][0]['text'] === 'Asha');
        $this->assertSame(1, $enrollment->fresh()->step_index);

        $this->whatsappMessage('919876543210', 'Thanks, tell me more');
        $this->assertSame('stopped', $enrollment->fresh()->status);
        $this->assertSame('replied', $enrollment->fresh()->stop_reason);
    }

    public function test_paid_order_makes_contact_a_customer_once(): void
    {
        $user = User::factory()->create(['phone' => '9876543210']);
        $contact = MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now(), 'score' => 10, 'stage' => 'engaged']);
        $order = Order::create([
            'user_id' => $user->id, 'vendor_id' => Vendor::factory()->create()->id, 'order_number' => 'ORD-ONCE', 'uuid' => Str::uuid(),
            'order_status' => 'confirmed', 'payment_status' => 'paid', 'subtotal' => 100, 'total_amount' => 100,
            'delivery_address_line1' => 'x', 'delivery_city' => 'Pune', 'delivery_state' => 'Maharashtra', 'delivery_postal_code' => '411001', 'delivery_phone' => '9876543210',
        ]);

        app(ContactService::class)->recordOrder($order);
        app(ContactService::class)->recordOrder($order); // webhook + in-app verification

        $contact->refresh();
        $this->assertSame('customer', $contact->stage);
        $this->assertSame(60, $contact->score);
        $this->assertSame($user->id, $contact->user_id);
    }

    public function test_inbox_enforces_whatsapp_24h_rule_and_unsubscribes(): void
    {
        $agent = User::factory()->create(['role' => 'marketing']);
        $contact = MarketingContact::create(['wa_id' => '919876543210', 'opted_in_at' => now(), 'last_inbound_at' => now()->subDays(2)]);
        $url = "/api/v1/admin/marketing/conversations/{$contact->id}/send";

        $this->actingAs($agent)->postJson($url, ['channel' => 'whatsapp', 'kind' => 'text', 'text' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('success', false);

        $this->actingAs($agent)->postJson($url, ['channel' => 'whatsapp', 'kind' => 'template', 'template_name' => 'follow_up', 'body_params' => ['{first_name}']])
            ->assertOk();
        $this->assertDatabaseHas('marketing_messages', ['contact_id' => $contact->id, 'type' => 'template', 'sent_by_user_id' => $agent->id]);

        $contact->update(['opted_out_at' => now()]);
        $this->actingAs($agent)->postJson($url, ['channel' => 'whatsapp', 'kind' => 'template', 'template_name' => 'follow_up'])->assertStatus(422);

        $this->actingAs($agent)->postJson($url, ['channel' => 'instagram', 'kind' => 'text', 'text' => 'Hi'])->assertStatus(422);
    }

    public function test_marketing_api_requires_marketing_or_admin_role(): void
    {
        $this->getJson('/api/v1/admin/marketing/summary')->assertStatus(401);
        $this->actingAs(User::factory()->create(['role' => 'consumer']))->getJson('/api/v1/admin/marketing/summary')->assertStatus(403);

        $this->actingAs(User::factory()->create(['role' => 'marketing']))->getJson('/api/v1/admin/marketing/summary')
            ->assertOk()->assertJsonPath('data.configured.whatsapp', true);
    }

    public function test_settings_never_return_tokens_and_empty_token_keeps_saved_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->putJson('/api/v1/admin/marketing/settings', [
            'whatsapp_access_token' => '', 'marketing_welcome_text' => 'Namaste {first_name}!',
        ])->assertOk()->assertJsonPath('data.whatsapp_access_token_set', true)->assertJsonPath('data.marketing_welcome_text', 'Namaste {first_name}!');

        $this->assertStringNotContainsString('wa-token', $response->getContent());
        $this->assertSame('wa-token', AppSetting::where('key', 'whatsapp_access_token')->value('value'));
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function whatsappMessage(string $from, string $text, ?string $name = null): void
    {
        $this->postSigned('/api/v1/webhooks/whatsapp', $this->whatsappPayload($from, $text, $name))->assertOk();
    }

    private function whatsappButton(string $from, string $id, string $title): void
    {
        $this->postSigned('/api/v1/webhooks/whatsapp', $this->whatsappPayload($from, null, null, null, [
            'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]],
        ]))->assertOk();
    }

    private function whatsappList(string $from, string $id, string $title): void
    {
        $this->postSigned('/api/v1/webhooks/whatsapp', $this->whatsappPayload($from, null, null, null, [
            'type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => $id, 'title' => $title]],
        ]))->assertOk();
    }

    private function whatsappPayload(string $from, ?string $text, ?string $name = null, ?string $wamid = null, ?array $content = null): array
    {
        $message = ['id' => $wamid ?? 'wamid.in.' . Str::random(10), 'from' => $from, 'timestamp' => (string) time()]
            + ($content ?? ['type' => 'text', 'text' => ['body' => $text]]);

        return ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => $name ?? 'Customer']]],
            'messages' => [$message],
        ]]]]]];
    }

    private function statusPayload(string $wamid, string $status, array $errors = []): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'statuses' => [array_filter(['id' => $wamid, 'status' => $status, 'recipient_id' => '919876543210', 'errors' => $errors ?: null])],
        ]]]]]];
    }

    private function postSigned(string $uri, array $payload)
    {
        $body = json_encode($payload);

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
        ], $body);
    }
}
