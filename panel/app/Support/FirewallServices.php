<?php

namespace App\Support;

class FirewallServices
{
    /**
     * Human-readable service name and description for a firewall rule.
     *
     * @param  array<string, mixed>  $rule
     * @return array{name: string, desc: string, known: bool}
     */
    public static function describe(array $rule, int $sshPort): array
    {
        $to = trim((string) ($rule['to'] ?? ''));
        $to = trim((string) preg_replace('/\s*\(v6\)\s*$/', '', $to));

        $port = trim((string) ($rule['port'] ?? ''));
        $proto = strtolower(trim((string) ($rule['proto'] ?? '')));
        if ($port === '' && preg_match('/^(\d{1,5}(?::\d{1,5})?)(?:\/(tcp|udp))?$/', $to, $m)) {
            $port = $m[1];
            $proto = $m[2] ?? $proto;
        }

        if ($port !== '' && $proto === 'tcp' && $port === (string) $sshPort) {
            return self::label('SSH', 'távoli szerverkezelés');
        }

        $known = [
            '21/tcp' => ['FTP', 'fájlátvitel (ProFTPD)'],
            '40110:40210/tcp' => ['FTP passzív', 'az FTP adatkapcsolatai (ProFTPD)'],
            '80/tcp' => ['Weboldalak (HTTP)', 'weboldalak kiszolgálása'],
            '443/tcp' => ['Weboldalak / panel / webmail (HTTPS)', 'titkosított webforgalom'],
            '53/tcp' => ['DNS', 'névfeloldás (BIND)'],
            '53/udp' => ['DNS', 'névfeloldás (BIND)'],
            '25/tcp' => ['E-mail fogadás (SMTP)', 'levelek fogadása más levelezőszerverektől'],
            '465/tcp' => ['E-mail küldés (SMTPS)', 'titkosított levélküldés'],
            '587/tcp' => ['E-mail küldés (SMTP + STARTTLS)', 'levelezők beküldése titkosítással'],
            '110/tcp' => ['POP3', 'levelek letöltése'],
            '143/tcp' => ['IMAP', 'levelek kezelése a szerveren'],
            '993/tcp' => ['IMAPS', 'titkosított IMAP'],
            '995/tcp' => ['POP3S', 'titkosított POP3'],
        ];

        $key = $port.'/'.$proto;
        if ($port !== '' && isset($known[$key])) {
            return self::label($known[$key][0], $known[$key][1]);
        }

        return ['name' => 'Saját szabály', 'desc' => 'nem tartozik ismert szolgáltatáshoz', 'known' => false];
    }

    /**
     * @return array{name: string, desc: string, known: bool}
     */
    private static function label(string $name, string $desc): array
    {
        return ['name' => $name, 'desc' => $desc, 'known' => true];
    }
}
