<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;

/**
 * Public DNS lookups for panel checks.
 *
 * Always asks public resolvers directly so /etc/hosts and the local
 * systemd-resolved stub cannot return the server's own hostname as 127.x.
 */
class PublicDns
{
    /** @var list<string> */
    public const PUBLIC_RESOLVERS = ['1.1.1.1', '9.9.9.9', '8.8.8.8'];

    /**
     * Run `dig +short` against public resolvers. Returns the output lines, or
     * null when dig could not be executed/answered by any resolver.
     *
     * @return list<string>|null
     */
    public static function dig(string $name, string $type): ?array
    {
        $type = strtoupper($type);
        if (! in_array($type, ['A', 'AAAA', 'MX', 'TXT', 'NS', 'CNAME', 'PTR'], true)
            || ! preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
            return null;
        }

        $anySuccess = false;
        foreach (self::PUBLIC_RESOLVERS as $resolver) {
            try {
                $res = Process::timeout(6)->run(['dig', '+short', '+time=3', '+tries=1', '@'.$resolver, $name, $type]);
            } catch (\Throwable $e) {
                continue;
            }
            if (! $res->successful()) {
                continue;
            }
            $anySuccess = true;
            $lines = preg_split('/\R/', $res->output()) ?: [];
            $lines = array_values(array_filter(array_map('trim', $lines), fn ($line) => $line !== ''));
            if ($lines !== []) {
                return $lines;
            }
        }

        return $anySuccess ? [] : null;
    }

    /**
     * Public IPv4 A records of a hostname, or null when the lookup failed.
     *
     * @return list<string>|null
     */
    public static function aRecords(string $name): ?array
    {
        $lines = self::dig($name, 'A');
        if ($lines === null) {
            return null;
        }

        return array_values(array_unique(array_filter(
            $lines,
            fn ($line) => filter_var($line, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        )));
    }
}
