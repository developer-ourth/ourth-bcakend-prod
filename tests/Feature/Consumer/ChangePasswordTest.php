<?php

namespace Tests\Feature\Consumer;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_changes_and_other_devices_are_signed_out(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);
        $user->createToken('phone');
        $current = $user->createToken('browser')->plainTextToken;

        $this->withToken($current)->putJson('/api/v1/me/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password-2', $user->fresh()->password));
        $this->assertSame(['browser'], $user->tokens()->pluck('name')->all());
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);

        $this->actingAs($user)->putJson('/api/v1/me/password', [
            'current_password' => 'wrong',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('old-password-1', $user->fresh()->password));
    }

    public function test_requires_login_and_confirmation(): void
    {
        $this->putJson('/api/v1/me/password', [])->assertStatus(401);

        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);
        $this->actingAs($user)->putJson('/api/v1/me/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2',
            'password_confirmation' => 'mismatch-123',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
