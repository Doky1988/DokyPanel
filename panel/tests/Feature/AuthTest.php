<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/szolgaltatasok')->assertRedirect('/login');
        $this->get('/beallitasok')->assertRedirect('/login');
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')->assertOk()->assertSee('DokyPanel')->assertSee('Bejelentkezés');
    }

    public function test_admin_can_login_and_see_dashboard(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
        ]);

        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        $this->get('/')->assertOk()->assertSee('Jó napot');
    }

    public function test_wrong_password_is_rejected_and_logged(): void
    {
        $user = User::factory()->create();

        $this->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'login.failed', 'subject' => $user->email]);
    }

    public function test_two_factor_user_must_pass_challenge(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
        ])->assertRedirect('/two-factor');

        $this->assertGuest();
        $this->get('/two-factor')->assertOk()->assertSee('Kétfaktoros hitelesítés');

        $this->post('/two-factor', ['code' => Totp::code($secret)])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_authenticated_user_without_2fa_passed_cannot_skip_challenge(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);

        $this->actingAs($user)->get('/')->assertRedirect('/two-factor');
    }
}
