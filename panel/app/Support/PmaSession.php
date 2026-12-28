<?php

namespace App\Support;

use Illuminate\Support\Facades\Cookie;

class PmaSession
{
    public static function destroy(?string $id): void
    {
        if (! is_string($id) || ! preg_match('/^[a-f0-9]{32}$/', $id)) {
            return;
        }
        $dir = rtrim((string) config('dokypanel.pma_session_path', ''), '/');
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }
        $path = $dir.'/sess_'.$id;
        if (is_link($path) || ! is_file($path)) {
            return;
        }
        @unlink($path);
    }

    public static function forgetCookie(): void
    {
        Cookie::queue(Cookie::make(
            'dokypanel_pma',
            '',
            -1,
            '/phpmyadmin',
            config('session.domain'),
            true,
            true,
            false,
            'lax'
        ));
    }
}
