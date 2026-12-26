<?php

namespace App\Support;

class Format
{
    public static function bytes(int|float|null $bytes, int $precision = 1): string
    {
        $bytes = (float) ($bytes ?? 0);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        if ($i === 0) {
            return number_format($bytes, 0, ',', ' ').' B';
        }

        return number_format($bytes, $precision, ',', ' ').' '.$units[$i];
    }

    public static function rate(float $bytesPerSecond): string
    {
        return self::bytes($bytesPerSecond, 1).'/s';
    }

    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.' másodperc';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $mins = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($days > 0) {
            $parts[] = $days.' nap';
        }
        if ($hours > 0) {
            $parts[] = $hours.' óra';
        }
        if ($days === 0 && $mins > 0) {
            $parts[] = $mins.' perc';
        }

        return implode(' ', $parts) ?: '0 perc';
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            'login.success' => 'Sikeres bejelentkezés',
            'login.failed' => 'Sikertelen bejelentkezés',
            'login.2fa_failed' => 'Sikertelen kétfaktoros kód',
            'logout' => 'Kijelentkezés',
            'service.start' => 'Szolgáltatás indítása',
            'service.stop' => 'Szolgáltatás leállítása',
            'service.restart' => 'Szolgáltatás újraindítása',
            'service.reload' => 'Szolgáltatás újratöltése',
            'settings.password_changed' => 'Jelszó megváltoztatva',
            'settings.email_changed' => 'Belépési e-mail cím megváltoztatva',
            'settings.2fa_enabled' => 'Kétfaktoros hitelesítés bekapcsolva',
            'settings.2fa_disabled' => 'Kétfaktoros hitelesítés kikapcsolva',
            'settings.recovery_codes_regenerated' => 'Helyreállítási kódok újragenerálva',
            default => $action,
        };
    }

    public static function actionIcon(string $action): string
    {
        return match (true) {
            str_starts_with($action, 'login') => 'i-key',
            $action === 'logout' => 'i-logout',
            str_starts_with($action, 'service.') => 'i-zap',
            str_starts_with($action, 'settings.') => 'i-sliders',
            str_starts_with($action, 'site.') => 'i-globe',
            str_starts_with($action, 'mail.') => 'i-mail',
            str_starts_with($action, 'dns.') => 'i-dns',
            str_starts_with($action, 'db.') => 'i-database',
            str_starts_with($action, 'ftp.') => 'i-folder',
            default => 'i-activity',
        };
    }

    public static function actionTone(string $action): string
    {
        return match (true) {
            $action === 'login.failed', $action === 'login.2fa_failed' => 'rose',
            str_starts_with($action, 'settings.') => 'violet',
            str_starts_with($action, 'service.') => 'blue',
            $action === 'login.success' => 'green',
            default => 'teal',
        };
    }
}
