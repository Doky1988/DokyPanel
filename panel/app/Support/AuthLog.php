<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Fail2ban-barát napló a panel sikertelen hitelesítési kísérleteihez.
 * Jelszó, 2FA kód vagy session adat soha nem kerül a fájlba.
 */
class AuthLog
{
    public static function loginFailed(Request $request, string $email): void
    {
        self::write('failed', $request, $email);
    }

    public static function twoFactorFailed(Request $request, string $email): void
    {
        self::write('2fa_failed', $request, $email);
    }

    private static function write(string $reason, Request $request, string $email): void
    {
        $path = (string) config('dokypanel.auth_log', '/var/log/dokypanel/auth.log');
        if ($path === '') {
            return;
        }

        $email = preg_replace('/\s+/', '', $email) ?? '';
        $email = mb_substr($email, 0, 190);
        $ip = str_replace(["\r", "\n"], '', (string) $request->ip());
        $line = now()->format('Y-m-d H:i:s').' auth.'.$reason.' ip='.$ip.' email='.$email."\n";

        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }
}
