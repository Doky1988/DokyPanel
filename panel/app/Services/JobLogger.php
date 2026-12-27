<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Writes the audit log entry of a finished agent maintenance job exactly once
 * (the panel observes jobs via the status endpoint or any page load).
 */
class JobLogger
{
    public static function finished(array $job): void
    {
        $id = (string) ($job['id'] ?? '');
        if ($id === '') {
            return;
        }
        if (! Cache::add('update_job_logged_'.$id, true, 86400)) {
            return;
        }

        // A háttérfeladat befejezése után a következő oldalkérés már friss
        // szolgáltatás- és alkalmazásadatokat kapjon.
        AgentClient::forgetAgentCaches();

        $kind = (string) ($job['kind'] ?? '');
        $ok = ! empty($job['ok']);
        $details = is_array($job['details'] ?? null) ? $job['details'] : [];

        if ($kind === 'phpmyadmin') {
            if ($ok) {
                AuditLogger::log('system.phpmyadmin.update', 'Kész', sprintf(
                    'phpMyAdmin %s → %s (mentés: %s)',
                    (string) ($details['previous'] ?? '?'),
                    (string) ($details['installed'] ?? '?'),
                    basename((string) ($details['backup'] ?? '-'))
                ));
            } else {
                AuditLogger::log('system.phpmyadmin.update', 'Hiba', mb_substr((string) ($job['error'] ?? 'ismeretlen hiba'), 0, 500));
            }

            return;
        }

        if ($kind === 'panel') {
            if ($ok) {
                AuditLogger::log('system.panel.update', 'Kész', sprintf(
                    'DokyPanel v%s → v%s (mentés: %s)',
                    (string) ($details['previous'] ?? '?'),
                    (string) ($details['installed'] ?? '?'),
                    basename((string) ($details['backup'] ?? '-'))
                ));
            } else {
                AuditLogger::log('system.panel.update', 'Hiba', mb_substr((string) ($job['error'] ?? 'ismeretlen hiba'), 0, 500));
            }

            return;
        }

        if ($kind === 'roundcube') {
            if ($ok) {
                AuditLogger::log('system.roundcube.update', 'Kész', sprintf(
                    'Roundcube %s → %s (mentés: %s, adatbázis-mentés: %s)',
                    (string) ($details['previous'] ?? '?'),
                    (string) ($details['installed'] ?? '?'),
                    basename((string) ($details['backup'] ?? '-')),
                    basename((string) ($details['db_backup'] ?? '-'))
                ));
            } else {
                AuditLogger::log('system.roundcube.update', 'Hiba', mb_substr((string) ($job['error'] ?? 'ismeretlen hiba'), 0, 500));
            }

            return;
        }

        if ($kind === 'maintenance') {
            $runOk = ! empty($details['ok']);
            $problems = array_map('strval', (array) ($details['problems'] ?? []));
            $parts = [];
            if (! empty($details['backup'])) {
                $parts[] = 'Biztonsági mentés: '.$details['backup'];
            }
            $line = implode(' · ', $parts);
            if ($runOk) {
                $line .= ($line !== '' ? ' · ' : '').sprintf('%d csomag frissítve', (int) ($details['upgraded_count'] ?? 0));
                if (! empty($details['phpmyadmin']['changed'])) {
                    $line .= sprintf(' · phpMyAdmin %s → %s', (string) ($details['phpmyadmin']['previous'] ?? '?'), (string) ($details['phpmyadmin']['installed'] ?? '?'));
                }
                if (! empty($details['roundcube']['changed'])) {
                    $line .= sprintf(' · Roundcube %s → %s', (string) ($details['roundcube']['previous'] ?? '?'), (string) ($details['roundcube']['installed'] ?? '?'));
                }
                if ($problems) {
                    $line .= ' · probléma: '.implode('; ', $problems);
                }
                $subject = $problems ? 'Figyelmeztetés' : 'Kész';
            } else {
                $subject = 'Hiba';
                $line .= ($line !== '' ? ' · ' : '').(string) ($details['error'] ?? $job['error'] ?? 'ismeretlen hiba');
            }
            AuditLogger::log('system.maintenance.run', $subject, mb_substr($line, 0, 1000));

            return;
        }

        // Csomagfrissítés (kind: updates)
        $backup = Cache::get('update_job_backup_'.$id);
        $prefix = is_string($backup) && $backup !== '' ? 'Biztonsági mentés: '.$backup.' · ' : '';

        if ($ok) {
            $health = is_array($details['health'] ?? null) ? $details['health'] : [];
            $healthy = ! empty($health['ok']);
            $problems = implode('; ', array_map('strval', (array) ($health['problems'] ?? [])));
            $line = $prefix.sprintf(
                '%d csomag frissítve, %d új csomag; ellenőrzés: %s',
                (int) ($details['upgraded_count'] ?? 0),
                (int) ($details['added_count'] ?? 0),
                $healthy ? 'rendben' : 'probléma: '.$problems
            );
            AuditLogger::log('system.updates.apply', 'Kész', mb_substr($line, 0, 1000));
        } else {
            AuditLogger::log('system.updates.apply', 'Hiba', mb_substr($prefix.(string) ($job['error'] ?? 'ismeretlen hiba'), 0, 1000));
        }
    }
}
