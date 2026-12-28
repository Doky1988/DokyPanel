<?php

namespace App\Support;

use Carbon\CarbonInterface;

class Format
{
    /**
     * The next occurrence of a daily HH:MM time in the given timezone (null if invalid).
     */
    public static function nextDaily(string $time, string $tz = 'Europe/Budapest'): ?\Illuminate\Support\Carbon
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $m)) {
            return null;
        }
        $now = \Illuminate\Support\Carbon::now($tz);
        $next = $now->copy()->setTime((int) $m[1], (int) $m[2], 0);
        if ($next->lessThanOrEqualTo($now)) {
            $next->addDay();
        }

        return $next;
    }

    /**
     * Human readable relative time in Hungarian ("2 órával ezelőtt").
     * Uses whole, rounded units (the Carbon 3 diff methods return floats).
     */
    public static function ago(?CarbonInterface $time, ?CarbonInterface $now = null): string
    {
        if ($time === null) {
            return '—';
        }

        $diff = max(0, ($now ?? now())->getTimestamp() - $time->getTimestamp());

        if ($diff < 60) {
            return 'most';
        }
        $minutes = intdiv($diff, 60);
        if ($minutes < 60) {
            return $minutes.' perccel ezelőtt';
        }
        $hours = intdiv($diff, 3600);
        if ($hours < 24) {
            return $hours.' órával ezelőtt';
        }
        $days = intdiv($diff, 86400);
        if ($days < 30) {
            return $days.' nappal ezelőtt';
        }
        $months = intdiv($days, 30);
        if ($months < 12) {
            return $months.' hónappal ezelőtt';
        }

        return intdiv($days, 365).' évvel ezelőtt';
    }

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
            'login.trusted_device' => 'Belépés megbízható eszközről',
            'login.failed' => 'Sikertelen bejelentkezés',
            'login.2fa_failed' => 'Sikertelen kétfaktoros kód',
            'logout' => 'Kijelentkezés',
            'service.start' => 'Szolgáltatás indítása',
            'service.stop' => 'Szolgáltatás leállítása',
            'service.restart' => 'Szolgáltatás újraindítása',
            'service.reload' => 'Szolgáltatás újratöltése',
            'settings.password_changed' => 'Jelszó megváltoztatva',
            'settings.password_failed' => 'Sikertelen jelszóellenőrzés a beállításokban',
            'settings.email_changed' => 'Belépési e-mail cím megváltoztatva',
            'settings.2fa_enabled' => 'Kétfaktoros hitelesítés bekapcsolva',
            'settings.2fa_disabled' => 'Kétfaktoros hitelesítés kikapcsolva',
            'settings.recovery_codes_regenerated' => 'Helyreállítási kódok újragenerálva',
            'settings.trusted_device.revoked' => 'Megbízható eszköz visszavonva',
            'settings.trusted_devices.revoked_all' => 'Minden megbízható eszköz visszavonva',
            'settings.support.start' => 'Támogatási hozzáférés indítása',
            'settings.support.stop' => 'Támogatási hozzáférés megszakítása',
            'settings.support.expire' => 'Támogatási hozzáférés lejárta',
            'settings.support.closed' => 'Támogatási hozzáférés automatikus lezárása',
            'site.create' => 'Weboldal létrehozása',
            'site.update' => 'Weboldal módosítása',
            'site.delete' => 'Weboldal törlése',
            'site.ssl' => 'Weboldal tanúsítványának igénylése',
            'db.create' => 'Adatbázis létrehozása',
            'db.delete' => 'Adatbázis törlése',
            'db.password' => 'Adatbázis jelszó módosítása',
            'db.dump' => 'Adatbázis mentése (SQL dump)',
            'dns.zone.create' => 'DNS zóna létrehozása',
            'dns.zone.delete' => 'DNS zóna törlése',
            'dns.record.create' => 'DNS rekord létrehozása',
            'dns.record.delete' => 'DNS rekord törlése',
            'ftp.create' => 'FTP fiók létrehozása',
            'ftp.update' => 'FTP fiók módosítása',
            'ftp.delete' => 'FTP fiók törlése',
            'mail.domain.create' => 'Levelezési domain létrehozása',
            'mail.domain.delete' => 'Levelezési domain törlése',
            'mail.mailbox.create' => 'Postafiók létrehozása',
            'mail.mailbox.update' => 'Postafiók módosítása',
            'mail.mailbox.delete' => 'Postafiók törlése',
            'mail.alias.create' => 'E-mail alias létrehozása',
            'mail.alias.delete' => 'E-mail alias törlése',
            'mail.dns.sync' => 'Levelezési DNS zóna szinkronizálása',
            'backup.run' => 'Biztonsági mentés indítása',
            'backup.restore' => 'Biztonsági mentés visszaállítása',
            'backup.delete' => 'Biztonsági mentés törlése',
            'cert.renew' => 'Tanúsítvány megújítása',
            'phpmyadmin.open' => 'phpMyAdmin megnyitása',
            'system.updates.apply' => 'Csomagfrissítések telepítése',
            'system.phpmyadmin.update' => 'phpMyAdmin frissítése',
            'system.roundcube.update' => 'Roundcube frissítése',
            'system.panel.update' => 'DokyPanel frissítése',
            'system.update_check' => 'Frissítések keresése',
            'system.reboot' => 'Szerver újraindítása',
            'system.maintenance.config' => 'Karbantartási beállítások mentése',
            'system.maintenance.run' => 'Karbantartás futtatása',
            'firewall.add' => 'Tűzfalszabály hozzáadása',
            'firewall.update' => 'Tűzfalszabály módosítása',
            'firewall.delete' => 'Tűzfalszabály törlése',
            default => $action,
        };
    }

    public static function actionIcon(string $action): string
    {
        return match (true) {
            str_starts_with($action, 'login') => 'i-key',
            $action === 'logout' => 'i-logout',
            str_starts_with($action, 'settings.support.') => match ($action) {
                'settings.support.start' => 'i-key',
                'settings.support.expire' => 'i-clock',
                default => 'i-lock',
            },
            str_starts_with($action, 'service.') => 'i-zap',
            str_starts_with($action, 'system.') => 'i-refresh',
            str_starts_with($action, 'settings.') => 'i-sliders',
            str_starts_with($action, 'site.') => 'i-globe',
            str_starts_with($action, 'mail.') => 'i-mail',
            str_starts_with($action, 'firewall.') => 'i-firewall',
            str_starts_with($action, 'dns.') => 'i-dns',
            str_starts_with($action, 'db.') => 'i-database',
            str_starts_with($action, 'ftp.') => 'i-folder',
            str_starts_with($action, 'backup.') => 'i-archive',
            str_starts_with($action, 'cert.') => 'i-shield-check',
            str_starts_with($action, 'phpmyadmin.') => 'i-database',
            default => 'i-activity',
        };
    }

    public static function actionTone(string $action): string
    {
        return match (true) {
            $action === 'login.failed', $action === 'login.2fa_failed', $action === 'settings.password_failed' => 'rose',
            $action === 'settings.support.start' => 'amber',
            str_starts_with($action, 'settings.support.') => 'rose',
            str_starts_with($action, 'settings.') => 'violet',
            str_starts_with($action, 'backup.') => 'violet',
            str_starts_with($action, 'service.') => 'blue',
            $action === 'system.reboot' => 'amber',
            str_starts_with($action, 'system.') => 'blue',
            str_starts_with($action, 'phpmyadmin.') => 'blue',
            str_starts_with($action, 'cert.') => 'green',
            $action === 'login.success', $action === 'login.trusted_device' => 'green',
            default => 'teal',
        };
    }
}
