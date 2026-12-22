<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PublicPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_link_is_private_single_use_and_revokes_sessions(): void
    {
        $user = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $user->createToken('test');
        $token = null;
        Mail::shouldReceive('send')->once()->withArgs(function ($views, $data) use (&$token) {
            preg_match('/reset_token=([a-f0-9]{64})/', $data['link'], $matches);
            $token = $matches[1] ?? null;
            return $token !== null && isset($views['html'], $views['text']);
        });

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk();
        $this->assertSame($known->json(), $unknown->json());
        $this->assertDatabaseHas('public_password_resets', ['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        $payload = ['email' => $user->email, 'token' => $token, 'password' => 'NewPassword1!', 'password_confirmation' => 'NewPassword1!'];
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();
        $this->assertTrue(Hash::check('NewPassword1!', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('public_password_resets', 0);
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertUnprocessable();
    }

    public function test_expired_and_internal_account_tokens_are_rejected(): void
    {
        $buyer = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $token = bin2hex(random_bytes(32));
        foreach ([$buyer, $admin] as $user) {
            DB::table('public_password_resets')->insert([
                'user_id' => $user->id, 'token_hash' => hash('sha256', $token),
                'created_at' => $user->id === $buyer->id ? now()->subMinutes(61) : now(),
            ]);
            $this->postJson('/api/v1/auth/reset-password', [
                'email' => $user->email, 'token' => $token,
                'password' => 'NewPassword1!', 'password_confirmation' => 'NewPassword1!',
            ])->assertUnprocessable();
        }
    }
}
