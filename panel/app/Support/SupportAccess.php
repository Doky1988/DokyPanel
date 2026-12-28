<?php

namespace App\Support;

use Carbon\Carbon;
use Throwable;

class SupportAccess
{
    public const MODES = [
        'diagnostics' => 'Csak diagnosztika',
        'fix' => 'Javítás + sudo',
    ];

    public const DURATIONS = [1, 2, 4, 8, 12];

    public static function modeLabel(?string $mode): string
    {
        return self::MODES[(string) $mode] ?? ((string) $mode !== '' ? (string) $mode : '—');
    }

    public static function remainingSeconds(?array $support): int
    {
        if (! is_array($support)) {
            return 0;
        }
        if (isset($support['remaining_seconds'])) {
            return max(0, (int) $support['remaining_seconds']);
        }
        if (! empty($support['expires_at'])) {
            try {
                return max(0, Carbon::parse((string) $support['expires_at'])->timestamp - now()->timestamp);
            } catch (Throwable) {
                return 0;
            }
        }

        return 0;
    }

    public static function countdown(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    public static function formatDateTime(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return '—';
        }
        try {
            return Carbon::parse($iso)->timezone('Europe/Budapest')->format('Y. m. d. H:i:s');
        } catch (Throwable) {
            return $iso;
        }
    }

    public static function formatTime(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return '—';
        }
        try {
            return Carbon::parse($iso)->timezone('Europe/Budapest')->format('H:i:s');
        } catch (Throwable) {
            return $iso;
        }
    }

    public static function fingerprint(?array $support): string
    {
        $connections = [];
        foreach ((array) ($support['connections'] ?? []) as $conn) {
            if (! is_array($conn)) {
                continue;
            }
            $connections[] = implode('|', [
                (string) ($conn['session'] ?? ''),
                (string) ($conn['remote_host'] ?? ''),
                (string) ($conn['login_at'] ?? ''),
                (string) ($conn['state'] ?? ''),
                (string) ($conn['tty'] ?? ''),
            ]);
        }
        sort($connections);

        return sha1((string) json_encode([
            'active' => ! empty($support['active']),
            'id' => (string) ($support['id'] ?? ''),
            'mode' => (string) ($support['mode'] ?? ''),
            'started_at' => (string) ($support['started_at'] ?? ''),
            'expires_at' => (string) ($support['expires_at'] ?? ''),
            'connections' => $connections,
            'last_ended' => (string) ($support['last_ended']['id'] ?? ''),
            'cleanup_error' => (string) ($support['cleanup_error'] ?? ''),
        ]));
    }

    public static function serverHost(?array $support = null): string
    {
        $configured = trim((string) config('dokypanel.server_hostname', ''));
        if ($configured !== '') {
            return $configured;
        }

        return trim((string) ($support['hostname'] ?? ''));
    }

    public static function connectionDetails(?array $support): array
    {
        $support = is_array($support) ? $support : [];
        $host = self::serverHost($support);
        $panelHost = trim((string) config('dokypanel.panel_host', ''));
        $port = (int) ($support['ssh_port'] ?? 22);
        if ($port <= 0 || $port > 65535) {
            $port = 22;
        }
        $user = trim((string) ($support['user'] ?? 'dokypanel-support')) ?: 'dokypanel-support';
        $hostKeyType = (string) ($support['host_key_type'] ?? '');
        $hostKeyFingerprint = (string) ($support['host_key_fingerprint'] ?? '');
        $hostKeyPublic = trim((string) ($support['host_key_public'] ?? ''));
        $knownHostsLine = '';
        if ($host !== '' && $hostKeyPublic !== '' && preg_match('/^ssh-[a-z0-9-]+ [A-Za-z0-9+\/=]+$/', $hostKeyPublic)) {
            $hostToken = $port === 22 ? $host : '['.$host.']:'.$port;
            $knownHostsLine = $hostToken.' '.$hostKeyPublic;
        }
        $command = 'ssh -i dokypanel-support.key -o IdentitiesOnly=yes';
        if ($knownHostsLine !== '') {
            $command .= ' -o StrictHostKeyChecking=yes -o UserKnownHostsFile=dokypanel-support_known_hosts';
        }
        $command .= sprintf(' -p %d %s@%s', $port, $user, $host);

        return [
            'host' => $host,
            'panel_host' => $panelHost,
            'port' => $port,
            'user' => $user,
            'mode' => (string) ($support['mode'] ?? ''),
            'mode_label' => self::modeLabel($support['mode'] ?? null),
            'started_at' => $support['started_at'] ?? null,
            'expires_at' => $support['expires_at'] ?? null,
            'host_key_type' => $hostKeyType,
            'host_key_fingerprint' => $hostKeyFingerprint,
            'host_key_public' => $hostKeyPublic,
            'known_hosts_line' => $knownHostsLine,
            'command' => $command,
        ];
    }

    public static function connectionPackage(array $support, string $privateKey): string
    {
        $d = self::connectionDetails($support);
        $lines = ['Szerver: '.$d['host']];
        if ($d['panel_host'] !== '' && $d['panel_host'] !== $d['host']) {
            $lines[] = 'Panel: '.$d['panel_host'];
        }
        $lines[] = 'Port: '.$d['port'];
        $lines[] = 'Felhasználó: '.$d['user'];
        if ($d['host_key_fingerprint'] !== '') {
            $lines[] = 'Hostkulcs ujjlenyomat: '.$d['host_key_fingerprint']
                .($d['host_key_type'] !== '' ? ' ('.$d['host_key_type'].')' : '');
        }
        if ($d['known_hosts_line'] !== '') {
            $lines[] = 'Ismert gazda (mentsd dokypanel-support_known_hosts néven):';
            $lines[] = $d['known_hosts_line'];
        }
        $lines[] = 'Parancs: '.$d['command'];
        if ($d['mode'] !== '') {
            $lines[] = 'Mód: '.$d['mode_label'];
        }
        if (! empty($d['expires_at'])) {
            $lines[] = 'Lejár: '.self::formatDateTime((string) $d['expires_at']);
        }
        $lines[] = '';
        $lines[] = trim($privateKey);

        return implode("\n", $lines)."\n";
    }
}
