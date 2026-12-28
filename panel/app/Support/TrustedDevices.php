<?php

namespace App\Support;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class TrustedDevices
{
    public const COOKIE = 'dokypanel_trusted_device';

    public static function lifetimeDays(): int
    {
        return max(1, (int) config('dokypanel.trusted_device_days', 30));
    }

    public static function lifetimeMinutes(): int
    {
        return self::lifetimeDays() * 24 * 60;
    }

    public static function issue(User $user, Request $request): TrustedDevice
    {
        $user->trustedDevices()->where('expires_at', '<=', now())->delete();

        $plainToken = bin2hex(random_bytes(32));
        $expiresAt = now()->addDays(self::lifetimeDays());
        $device = $user->trustedDevices()->create([
            'token_hash' => hash('sha256', $plainToken),
            'two_factor_state' => $user->twoFactorSessionState(),
            'user_agent' => self::userAgent($request),
            'last_used_at' => now(),
            'expires_at' => $expiresAt,
        ]);

        self::queueCookie($device->id.'|'.$plainToken, $expiresAt);

        return $device;
    }

    public static function validate(Request $request, User $user): ?TrustedDevice
    {
        $parsed = self::parseCookie($request);
        if ($parsed === null) {
            if ($request->cookies->has(self::COOKIE)) {
                self::forgetCookie();
            }

            return null;
        }

        [$id, $plainToken] = $parsed;
        $device = $user->trustedDevices()->whereKey($id)->first();
        if ($device === null) {
            self::forgetCookie();

            return null;
        }

        if ($device->expires_at === null
            || $device->expires_at->isPast()
            || ! hash_equals((string) $device->token_hash, hash('sha256', $plainToken))
            || ! hash_equals((string) $device->two_factor_state, $user->twoFactorSessionState())) {
            $device->delete();
            self::forgetCookie();

            return null;
        }

        // Minden használatkor új token kerül a sütibe, a lejárat változatlan
        // marad. Így egy korábban ellopott token a következő használat után
        // már nem érvényes, és a fix 30 napos ablak sem hosszabbodik.
        $newToken = bin2hex(random_bytes(32));
        $expiresAt = $device->expires_at->copy();
        $device->forceFill([
            'token_hash' => hash('sha256', $newToken),
            'last_used_at' => now(),
        ])->save();
        self::queueCookie($device->id.'|'.$newToken, $expiresAt);

        return $device;
    }

    /**
     * Teljes kijelentkezés: a munkamenet, az emlékező süti és a megbízható
     * eszköz sütije is törlődik. Hiba esetén sem maradhat fél-állapot.
     */
    public static function logoutBrowser(Request $request, ?User $user = null): void
    {
        $guard = Auth::guard('web');
        Cookie::queue(Cookie::forget(
            $guard->getRecallerName(),
            (string) config('session.path', '/'),
            config('session.domain')
        ));
        self::forgetCookie();
        $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public static function current(Request $request, User $user): ?TrustedDevice
    {
        $parsed = self::parseCookie($request);
        if ($parsed === null) {
            return null;
        }

        [$id, $plainToken] = $parsed;
        $device = $user->trustedDevices()->whereKey($id)->first();
        if ($device === null
            || $device->expires_at === null
            || $device->expires_at->isPast()
            || ! hash_equals((string) $device->token_hash, hash('sha256', $plainToken))
            || ! hash_equals((string) $device->two_factor_state, $user->twoFactorSessionState())) {
            return null;
        }

        return $device;
    }

    public static function currentId(Request $request, User $user): ?int
    {
        return self::current($request, $user)?->id;
    }

    public static function pruneExpired(User $user): void
    {
        $user->trustedDevices()->where('expires_at', '<=', now())->delete();
    }

    public static function revokeAll(User $user): void
    {
        $user->trustedDevices()->delete();
        self::forgetCookie();
    }

    public static function forgetCookie(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE, '/'));
    }

    /**
     * @return array{0: int, 1: string}|null
     */
    private static function parseCookie(Request $request): ?array
    {
        $raw = $request->cookie(self::COOKIE);
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $parts = explode('|', $raw, 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[0]) || ! preg_match('/^[a-f0-9]{64}$/', $parts[1])) {
            return null;
        }

        return [(int) $parts[0], $parts[1]];
    }

    private static function queueCookie(string $value, Carbon $expiresAt): void
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($expiresAt, false) / 60));
        Cookie::queue(Cookie::make(
            self::COOKIE,
            $value,
            $minutes,
            '/',
            config('session.domain'),
            config('session.secure'),
            true,
            false,
            config('session.same_site', 'lax')
        ));
    }

    private static function userAgent(Request $request): ?string
    {
        $ua = trim((string) $request->userAgent());
        if ($ua === '') {
            return null;
        }

        return mb_substr($ua, 0, 255);
    }
}
