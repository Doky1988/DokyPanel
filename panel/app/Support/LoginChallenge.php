<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * A jelszó után létrejött, még 2FA-ra váró belépési folyamat.
 *
 * A challenge rövid ideig él, és a jelszó állapotához kötődik: ha a jelszó
 * közben megváltozik, a korábbi challenge már nem használható.
 */
class LoginChallenge
{
    public const TTL_SECONDS = 600;

    private const KEYS = [
        'login_user_id',
        'login_remember',
        'login_started_at',
        'login_password_state',
    ];

    public static function start(Request $request, User $user, bool $remember): void
    {
        $request->session()->put([
            'login_user_id' => $user->id,
            'login_remember' => $remember,
            'login_started_at' => now()->timestamp,
            'login_password_state' => self::passwordState($user),
        ]);
    }

    public static function pendingUser(Request $request): ?User
    {
        $userId = $request->session()->get('login_user_id');
        $startedAt = $request->session()->get('login_started_at');
        $state = $request->session()->get('login_password_state');
        if (! is_numeric($userId) || ! is_numeric($startedAt) || ! is_string($state) || $state === '') {
            self::clear($request);

            return null;
        }
        if ((int) $startedAt > now()->timestamp || now()->timestamp - (int) $startedAt > self::TTL_SECONDS) {
            self::clear($request);

            return null;
        }

        $user = User::find((int) $userId);
        if (! $user || ! hash_equals(self::passwordState($user), $state)) {
            self::clear($request);

            return null;
        }

        return $user;
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget(self::KEYS);
    }

    public static function passwordState(User $user): string
    {
        return hash_hmac('sha256', (string) $user->password, (string) config('app.key'));
    }
}
