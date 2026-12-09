<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** Phase 10: password reset flow — request, token reset, invalid token, no enumeration. */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function user(): User
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner-'.uniqid().'@acme.test', 'password' => 'oldpassword123',
            'business_name' => 'Acme', 'industry_slug' => 'general_retail', 'plan_slug' => 'enterprise',
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();

        return $owner;
    }

    public function test_reset_link_request_sends_notification_for_known_email()
    {
        Notification::fake();
        $user = $this->user();

        $response = $this->post(route('password.email'), ['email' => $user->email]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_link_request_does_not_enumerate_unknown_emails()
    {
        Notification::fake();

        $response = $this->post(route('password.email'), ['email' => 'nobody@example.com']);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        Notification::assertNothingSent();
    }

    public function test_password_can_be_reset_with_a_valid_token()
    {
        Notification::fake();
        $user = $this->user();
        $this->post(route('password.email'), ['email' => $user->email]);
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;
            return true;
        });
        $this->assertNotNull($token);

        $response = $this->post(route('password.update'), [
            'token' => $token, 'email' => $user->email,
            'password' => 'newpassword123', 'password_confirmation' => 'newpassword123',
        ]);

        $response->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('newpassword123', $user->fresh()->password));
        $this->assertFalse(Hash::check('oldpassword123', $user->fresh()->password));
        $this->assertFalse(Password::tokenExists($user, $token));
    }

    public function test_reset_with_an_invalid_token_is_rejected()
    {
        $user = $this->user();

        $response = $this->post(route('password.update'), [
            'token' => 'invalid-token', 'email' => $user->email,
            'password' => 'newpassword123', 'password_confirmation' => 'newpassword123',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('oldpassword123', $user->fresh()->password));
    }

    public function test_reset_pages_render()
    {
        $this->get(route('password.request'))->assertOk();
        $this->get(route('password.reset', ['token' => 'abc']))->assertOk();
    }
}
