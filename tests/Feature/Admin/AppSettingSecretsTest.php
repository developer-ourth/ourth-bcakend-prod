<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppSettingSecretsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::create(['key' => 'whatsapp_access_token', 'value' => 'EAAG-secret-token']);
        AppSetting::create(['key' => 'meta_capi_token', 'value' => 'EAAG-capi-token']);
        AppSetting::create(['key' => 'whatsapp_phone_number_id', 'value' => '1234567890']);
        AppSetting::create(['key' => 'marketing_ai_business_info', 'value' => 'Internal bulk price list']);
        AppSetting::create(['key' => 'website_whatsapp_popup_enabled', 'value' => 'true']);
    }

    public function test_public_settings_never_expose_credentials(): void
    {
        foreach (['/api/v1/app-settings', '/api/v1/website-settings'] as $url) {
            $response = $this->getJson($url)->assertOk();

            $this->assertStringNotContainsString('EAAG-', $response->getContent());
            $response->assertJsonMissingPath('whatsapp_access_token')
                ->assertJsonMissingPath('meta_capi_token')
                ->assertJsonMissingPath('marketing_ai_business_info')
                ->assertJsonPath('website_whatsapp_popup_enabled', 'true')
                ->assertJsonPath('app_background_color', '#FAF8F3');
        }
    }

    public function test_saving_with_empty_secret_keeps_the_stored_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson('/api/v1/admin/website-settings', [
            'whatsapp_access_token' => '',
            'meta_capi_token' => null,
            'whatsapp_phone_number_id' => '999',
        ])->assertOk()
            ->assertJsonPath('secrets_set.whatsapp_access_token', true)
            ->assertJsonMissingPath('settings.whatsapp_access_token');

        $this->assertSame('EAAG-secret-token', AppSetting::where('key', 'whatsapp_access_token')->value('value'));
        $this->assertSame('EAAG-capi-token', AppSetting::where('key', 'meta_capi_token')->value('value'));
        $this->assertSame('999', AppSetting::where('key', 'whatsapp_phone_number_id')->value('value'));

        $this->actingAs($admin)->postJson('/api/v1/admin/website-settings', ['whatsapp_access_token' => 'EAAG-new'])->assertOk();
        $this->assertSame('EAAG-new', AppSetting::where('key', 'whatsapp_access_token')->value('value'));
    }

    public function test_secrets_status_is_admin_only(): void
    {
        $this->getJson('/api/v1/admin/settings/secrets-status')->assertStatus(401);
        $this->actingAs(User::factory()->create(['role' => 'consumer']))->getJson('/api/v1/admin/settings/secrets-status')->assertStatus(403);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/settings/secrets-status')
            ->assertOk()
            ->assertJsonPath('data.whatsapp_access_token', true)
            ->assertJsonPath('data.google_places_api_key', false);
    }
}
