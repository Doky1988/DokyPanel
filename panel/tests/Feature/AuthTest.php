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

    public function test_failed_login_is_written_to_the_auth_log_without_password(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);
        $path = (string) config('dokypanel.auth_log');

        $this->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $log = (string) file_get_contents($path);
        $this->assertStringContainsString('auth.failed ip=127.0.0.1 email='.$user->email, $log);
        $this->assertStringNotContainsString('wrong-password', $log);
        $this->assertStringNotContainsString($user->password, $log);
    }

    public function test_failed_two_factor_code_is_written_to_the_auth_log(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);
        $path = (string) config('dokypanel.auth_log');

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
        ])->assertRedirect('/two-factor');

        $this->from('/two-factor')->post('/two-factor', ['code' => 'invalid'])
            ->assertRedirect('/two-factor')->assertSessionHasErrors('code');

        $log = (string) file_get_contents($path);
        $this->assertStringContainsString('auth.2fa_failed ip=127.0.0.1 email='.$user->email, $log);
    }

    public function test_login_is_rate_limited_per_source_ip_across_different_emails(): void
    {
        $path = (string) config('dokypanel.auth_log');

        for ($i = 0; $i < 20; $i++) {
            $this->from('/login')->post('/login', [
                'email' => "nobody{$i}@example.com",
                'password' => 'wrong-password',
            ])->assertRedirect('/login')->assertSessionHasErrors('email');
        }

        $this->from('/login')->post('/login', [
            'email' => 'another@example.com',
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $errors = session('errors')->get('email');
        $this->assertStringContainsString('Túl sok sikertelen próbálkozás', $errors[0]);
        $this->assertSame(20, substr_count((string) file_get_contents($path), 'auth.failed'));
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

    public function test_authenticated_user_without_2fa_passed_is_logged_out_for_full_login(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);

        $this->actingAs($user)->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_two_factor_challenge_requires_password_step_and_cannot_be_completed_from_a_stale_session(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);

        $this->actingAs($user)->get('/')->assertRedirect('/login');
        $this->actingAs($user)->get('/two-factor')->assertRedirect('/login');
        $this->actingAs($user)->post('/two-factor', ['code' => Totp::code($secret)])
            ->assertRedirect('/login');
        $this->assertGuest();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'login.success']);
    }

    public function test_two_factor_challenge_expires_and_is_invalid_after_password_change(): void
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
        $this->travel(11)->minutes();
        $this->post('/two-factor', ['code' => Totp::code($secret)])->assertRedirect('/login');
        $this->assertGuest();
        $this->travelBack();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
        ])->assertRedirect('/two-factor');
        $user->forceFill(['password' => 'new-correct-horse-123'])->save();
        $this->post('/two-factor', ['code' => Totp::code($secret)])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_totp_code_cannot_be_replayed_for_a_second_login(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);
        $code = Totp::code($secret);

        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
            ->assertRedirect('/two-factor');
        $this->post('/two-factor', ['code' => $code])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
            ->assertRedirect('/two-factor');
        $this->from('/two-factor')->post('/two-factor', ['code' => $code])
            ->assertRedirect('/two-factor')->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_recovery_code_can_only_be_used_once(): void
    {
        $secret = Totp::generateSecret();
        $codes = Totp::recoveryCodes();
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'recovery_codes' => array_map(fn ($c) => password_hash(str_replace('-', '', $c), PASSWORD_BCRYPT), $codes),
        ]);

        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
            ->assertRedirect('/two-factor');
        $this->post('/two-factor', ['code' => $codes[0]])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertCount(count($codes) - 1, $user->fresh()->recovery_codes);

        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
            ->assertRedirect('/two-factor');
        $this->from('/two-factor')->post('/two-factor', ['code' => $codes[0]])
            ->assertRedirect('/two-factor')->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_enabling_two_factor_rotates_remember_token_and_invalidates_older_sessions(): void
    {
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'remember_token' => 'old-remember-token',
        ]);

        $this->actingAs($user)->withSession([
            '2fa_passed' => true,
            '2fa_state' => '',
        ])->get('/')->assertOk();

        $this->actingAs($user)->post('/beallitasok/2fa/init', [
            'current_password' => 'correct-horse-battery',
        ])->assertRedirect('/beallitasok')->assertSessionHas('totp_setup_secret');

        $secret = (string) session('totp_setup_secret');
        $this->assertNotSame('', $secret);

        $this->actingAs($user)->post('/beallitasok/2fa/enable', [
            'code' => Totp::code($secret),
        ])->assertRedirect('/beallitasok')->assertSessionHas('success');

        $fresh = $user->fresh();
        $this->assertTrue($fresh->hasTwoFactor());
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
        $this->assertSame($fresh->twoFactorSessionState(), session('2fa_state'));
        $this->actingAs($fresh)->get('/')->assertOk();

        // A korábbi munkamenet állapota már nem egyezik az aktuális 2FA állapottal,
        // ezért teljes belépés kell.
        $this->actingAs($fresh)->withSession([
            '2fa_passed' => true,
            '2fa_state' => 'stale-state',
        ])->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }
}
