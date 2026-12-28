<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Cache;

class SupportAudit
{
    private const END_ACTIONS = [
        'settings.support.stop',
        'settings.support.expire',
        'settings.support.closed',
    ];

    public static function logStart(array $support, int $hours, string $mode): void
    {
        $id = (string) ($support['id'] ?? '');
        $details = sprintf(
            'Mód: %s · Időtartam: %d óra · Lejárat: %s · Felhasználó: %s',
            SupportAccess::modeLabel($mode),
            $hours,
            SupportAccess::formatDateTime(isset($support['expires_at']) ? (string) $support['expires_at'] : null),
            (string) ($support['user'] ?? 'dokypanel-support')
        );
        if ($id !== '') {
            $details .= ' · Azonosító: '.$id;
        }
        AuditLogger::log('settings.support.start', SupportAccess::modeLabel($mode), mb_substr($details, 0, 1000));
    }

    public static function logEnded(array $ended, ?string $note = null): void
    {
        $id = (string) ($ended['id'] ?? '');
        if ($id === '') {
            return;
        }
        $key = self::cacheKey($id);
        if (Cache::has($key)) {
            return;
        }
        $lockKey = 'dokypanel.support.ending.'.$id;
        if (! Cache::add($lockKey, true, 60)) {
            return;
        }
        try {
            if (Cache::has($key)) {
                return;
            }
            $marker = 'Azonosító: '.$id;
            if (AuditLog::whereIn('action', self::END_ACTIONS)->where('details', 'like', '%'.$marker.'%')->exists()) {
                Cache::forever($key, true);

                return;
            }

            $reason = (string) ($ended['reason'] ?? '');
            [$action, $sentence] = match ($reason) {
                'expired' => ['settings.support.expire', 'A támogatási munkamenet lejárt és automatikusan lezárult.'],
                'startup' => ['settings.support.closed', 'Az agent újraindult, ezért a támogatási munkamenet automatikusan lezárult.'],
                default => ['settings.support.stop', $note ?? 'A támogatási munkamenet megszakadt.'],
            };
            if ($note !== null && $reason === 'stopped') {
                $sentence = $note;
            }

            $details = sprintf(
                'Mód: %s · Kezdete: %s · Lejárata: %s · Lezárva: %s · %s · %s',
                SupportAccess::modeLabel(isset($ended['mode']) ? (string) $ended['mode'] : null),
                SupportAccess::formatDateTime(isset($ended['started_at']) ? (string) $ended['started_at'] : null),
                SupportAccess::formatDateTime(isset($ended['expires_at']) ? (string) $ended['expires_at'] : null),
                SupportAccess::formatDateTime(isset($ended['ended_at']) ? (string) $ended['ended_at'] : null),
                $sentence,
                $marker
            );
            AuditLogger::log($action, SupportAccess::modeLabel(isset($ended['mode']) ? (string) $ended['mode'] : null), mb_substr($details, 0, 1000));
            Cache::forever($key, true);
        } finally {
            Cache::forget($lockKey);
        }
    }

    public static function syncLastEnded(?array $status): void
    {
        $ended = $status['last_ended'] ?? null;
        if (is_array($ended)) {
            self::logEnded($ended);
        }
    }

    private static function cacheKey(string $id): string
    {
        return 'dokypanel.support.ended.'.$id;
    }
}
