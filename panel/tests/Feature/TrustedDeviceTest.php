<?php

namespace Tests\Feature;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\Totp;
use App\Support\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TrustedDeviceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: string}
     */
    private function twoFactorUser(): array
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
        ]);

        return [$user, $secret];
    }

    private function loginWithTwoFactor(User $user, string $secret, bool $remember): TestResponse
    {
        $payload = [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
        ];
        if ($remember) {
            $payload['remember'] = '1';
        }
        $this->post('/login', $payload)->assertRedirect('/two-factor');

        return $this->post('/two-factor', ['code' => Totp::code($secret)]);
    }

    private function expireSession(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    private function createDevice(User $user, string $suffix = 'a'): TrustedDevice
    {
        return $user->trustedDevices()->create([
            'token_hash' => hash('sha256', str_repeat($suffix, 64)),
            'two_factor_state' => $user->twoFactorSessionState(),
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36',
            'last_used_at' => now(),
            'expires_at' => now()->addDays(TrustedDevices::lifetimeDays()),
        ]);
    }

    public function test_remembered_two_factor_login_creates_trusted_device_with_shared_expiry(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
            'remember' => '1',
        ])->assertRedirect('/two-factor');

        // A jelszó után, de a 2FA előtt még nincs megbízható eszköz.
        $this->assertDatabaseCount('trusted_devices', 0);

        $response = $this->post('/two-factor', ['code' => Totp::code($secret)]);
        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('trusted_devices', 1);

        $device = TrustedDevice::firstOrFail();
        $this->assertSame($user->id, $device->user_id);
        $this->assertSame($user->twoFactorSessionState(), $device->two_factor_state);
        $this->assertTrue($device->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->assertNotNull($device->last_used_at);

        $trusted = $response->getCookie(TrustedDevices::COOKIE);
        $this->assertNotNull($trusted);
        $this->assertTrue($trusted->isHttpOnly());
        $this->assertSame('lax', $trusted->getSameSite());
        $this->assertStringContainsString('|', $trusted->getValue());
        $this->assertNotSame($device->token_hash, $trusted->getValue());
        $this->assertEqualsWithDelta(
            $device->expires_at->timestamp,
            $trusted->getExpiresTime(),
            120
        );

        $recallerName = Auth::guard('web')->getRecallerName();
        $recaller = $response->getCookie($recallerName);
        $this->assertNotNull($recaller);
        $this->assertEqualsWithDelta(
            $device->expires_at->timestamp,
            $recaller->getExpiresTime(),
            120
        );

        $this->expireSession();
        $this->withCookie($recallerName, $recaller->getValue())
            ->withCookie(TrustedDevices::COOKIE, $trusted->getValue())
            ->get('/')
            ->assertOk()
            ->assertSee('Jó napot');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login.trusted_device',
            'subject' => $user->email,
        ]);
    }

    public function test_without_remember_no_trusted_device_is_created(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $response = $this->loginWithTwoFactor($user, $secret, false);
        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertNull($response->getCookie(TrustedDevices::COOKIE));
    }

    public function test_remembered_login_without_trusted_cookie_requires_full_login_and_clears_cookies(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $response = $this->loginWithTwoFactor($user, $secret, true);
        $recallerName = Auth::guard('web')->getRecallerName();
        $recaller = $response->getCookie($recallerName);
        $this->assertNotNull($recaller);
        TrustedDevice::query()->delete();

        $this->expireSession();
        $denied = $this->withCookie($recallerName, $recaller->getValue())
            ->get('/');
        $denied->assertRedirect('/login');
        $denied->assertCookieExpired($recallerName);
        $denied->assertCookieExpired(TrustedDevices::COOKIE);
        $this->assertGuest();

        // 2FA-t külön nem lehet befejezni: a teljes belépés szükséges.
        $this->withCookie($recallerName, $recaller->getValue())
            ->post('/two-factor', ['code' => Totp::code($secret)])
            ->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_expired_trusted_device_is_deleted_and_does_not_skip_2fa(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $response = $this->loginWithTwoFactor($user, $secret, true);
        $recallerName = Auth::guard('web')->getRecallerName();
        $recaller = $response->getCookie($recallerName);
        $trusted = $response->getCookie(TrustedDevices::COOKIE);
        TrustedDevice::query()->update(['expires_at' => now()->subMinute()]);

        $this->expireSession();
        $denied = $this->withCookie($recallerName, $recaller->getValue())
            ->withCookie(TrustedDevices::COOKIE, $trusted->getValue())
            ->get('/');
        $denied->assertRedirect('/login');
        $denied->assertCookieExpired(TrustedDevices::COOKIE);
        $denied->assertCookieExpired($recallerName);
        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertGuest();
    }

    public function test_tampered_trusted_token_is_rejected_and_forces_full_login(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $response = $this->loginWithTwoFactor($user, $secret, true);
        $recallerName = Auth::guard('web')->getRecallerName();
        $recaller = $response->getCookie($recallerName);
        $trusted = $response->getCookie(TrustedDevices::COOKIE);
        $parts = explode('|', $trusted->getValue(), 2);
        $tampered = $parts[0].'|'.str_repeat('b', 64);

        $this->expireSession();
        $this->withCookie($recallerName, $recaller->getValue())
            ->withCookie(TrustedDevices::COOKIE, $tampered)
            ->get('/')
            ->assertRedirect('/login');
        $this->assertGuest();
        $this->assertDatabaseCount('trusted_devices', 0);
    }

    public function test_trusted_token_rotates_on_each_use_without_extending_expiry_and_old_token_is_replayed_rejected(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $response = $this->loginWithTwoFactor($user, $secret, true);
        $recallerName = Auth::guard('web')->getRecallerName();
        $recaller = $response->getCookie($recallerName);
        $firstTrusted = $response->getCookie(TrustedDevices::COOKIE);
        $device = TrustedDevice::firstOrFail();
        $expiresAt = $device->expires_at->timestamp;

        $this->expireSession();
        $restored = $this->withCookie($recallerName, $recaller->getValue())
            ->withCookie(TrustedDevices::COOKIE, $firstTrusted->getValue())
            ->get('/');
        $restored->assertOk();
        $rotated = $restored->getCookie(TrustedDevices::COOKIE);
        $this->assertNotNull($rotated);
        $this->assertNotSame($firstTrusted->getValue(), $rotated->getValue());
        $this->assertEqualsWithDelta($expiresAt, $rotated->getExpiresTime(), 120);
        $this->assertEqualsWithDelta($expiresAt, $device->fresh()->expires_at->timestamp, 5);

        // A régi token párja már nem használható újra.
        $this->expireSession();
        $this->withCookie($recallerName, $recaller->getValue())
            ->withCookie(TrustedDevices::COOKIE, $firstTrusted->getValue())
            ->get('/')
            ->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_settings_lists_current_trusted_device_and_lets_user_revoke_it(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36');
        $response = $this->loginWithTwoFactor($user, $secret, true);
        $trusted = $response->getCookie(TrustedDevices::COOKIE);
        $device = TrustedDevice::firstOrFail();
        $this->withCookie(TrustedDevices::COOKIE, $trusted->getValue());

        $this->get('/beallitasok')->assertOk()
            ->assertSee('Megbízható eszközök')
            ->assertSee('Ez az eszköz')
            ->assertSee('Chrome · Windows')
            ->assertSee('Visszavonás')
            ->assertSee(route('settings.trusted_devices.revoke', $device), false);

        $revoked = $this->delete('/beallitasok/2fa/eszkozok/'.$device->id);
        $revoked->assertRedirect('/beallitasok')->assertSessionHas('success');
        $revoked->assertCookieExpired(TrustedDevices::COOKIE);
        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settings.trusted_device.revoked',
            'subject' => $user->email,
        ]);
    }

    public function test_revoke_all_trusted_devices_and_cannot_revoke_other_users_device(): void
    {
        [$user, $secret] = $this->twoFactorUser();
        $other = User::factory()->create([
            'totp_secret' => Totp::generateSecret(),
            'totp_enabled_at' => now(),
        ]);

        $first = $this->createDevice($user, 'a');
        $second = $this->createDevice($user, 'b');
        $otherDevice = $this->createDevice($other, 'c');

        $this->actingAs($user)->withSession([
            '2fa_passed' => true,
            '2fa_state' => $user->twoFactorSessionState(),
        ])->delete('/beallitasok/2fa/eszkozok/'.$otherDevice->id)
            ->assertNotFound();

        $this->assertDatabaseHas('trusted_devices', ['id' => $otherDevice->id]);
        $this->assertDatabaseHas('trusted_devices', ['id' => $first->id]);
        $this->assertDatabaseHas('trusted_devices', ['id' => $second->id]);

        $this->delete('/beallitasok/2fa/eszkozok')
            ->assertRedirect('/beallitasok')
            ->assertSessionHas('success');
        $this->assertDatabaseCount('trusted_devices', 1);
        $this->assertDatabaseHas('trusted_devices', ['id' => $otherDevice->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settings.trusted_devices.revoked_all',
            'subject' => $user->email,
        ]);
    }

    public function test_password_change_and_two_factor_changes_revoke_trusted_devices(): void
    {
        [$user, $secret] = $this->twoFactorUser();
        $device = $this->createDevice($user);
        $session = ['2fa_passed' => true, '2fa_state' => $user->twoFactorSessionState()];

        $this->actingAs($user)->withSession($session)->post('/beallitasok/jelszo', [
            'current_password' => 'correct-horse-battery',
            'password' => 'New-correct-horse-123',
            'password_confirmation' => 'New-correct-horse-123',
        ])->assertRedirect('/beallitasok')->assertSessionHas('success');
        $this->assertDatabaseMissing('trusted_devices', ['id' => $device->id]);

        $fresh = $user->fresh();
        $this->createDevice($fresh, 'b');
        $this->actingAs($fresh)->withSession($session)->post('/beallitasok/2fa/recovery', [
            'current_password' => 'New-correct-horse-123',
        ])->assertRedirect('/beallitasok')->assertSessionHas('success');
        $this->assertDatabaseCount('trusted_devices', 0);

        $this->createDevice($fresh, 'c');
        $this->actingAs($fresh)->withSession($session)->post('/beallitasok/2fa/disable', [
            'current_password' => 'New-correct-horse-123',
        ])->assertRedirect('/beallitasok')->assertSessionHas('success');
        $this->assertDatabaseCount('trusted_devices', 0);
    }

    public function test_logout_and_admin_cli_reset_revoke_trusted_devices(): void
    {
        [$user, $secret] = $this->twoFactorUser();
        $this->createDevice($user);

        $this->actingAs($user)->withSession([
            '2fa_passed' => true,
            '2fa_state' => $user->twoFactorSessionState(),
        ])->post('/logout')->assertRedirect('/login');
        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertGuest();

        $this->createDevice($user, 'b');
        $this->artisan('dokypanel:admin', [
            '--email' => $user->email,
            '--reset' => true,
            '--password' => 'brand-new-password-123',
        ])->assertSuccessful();
        $this->assertDatabaseCount('trusted_devices', 0);
    }

    public function test_trusted_device_is_invalidated_when_two_factor_secret_changes(): void
    {
        [$user, $secret] = $this->twoFactorUser();

        $response = $this->loginWithTwoFactor($user, $secret, true);
        $recallerName = Auth::guard('web')->getRecallerName();
        $recaller = $response->getCookie($recallerName);
        $trusted = $response->getCookie(TrustedDevices::COOKIE);

        $user->forceFill([
            'totp_secret' => Totp::generateSecret(),
        ])->save();

        // A megváltozott 2FA állapot miatt a megbízható eszköz nem használható.
        $this->expireSession();
        $this->withCookie($recallerName, $recaller->getValue())
            ->withCookie(TrustedDevices::COOKIE, $trusted->getValue())
            ->get('/')
            ->assertRedirect('/login');
        $this->assertGuest();
        $this->assertDatabaseCount('trusted_devices', 0);
    }
}
