<?php

namespace App\Support;

use App\Models\MailDomain;
use Illuminate\Support\Facades\Cache;

class MailDns
{
    /**
     * DNS records a mail domain needs on the public DNS provider.
     *
     * @return list<array{type: string, name: string, value: string, priority?: int}>
     */
    public static function requiredRecords(MailDomain $d): array
    {
        $dmarcRua = (string) config('dokypanel.dmarc_rua', '');
        $dmarc = 'v=DMARC1; p=none;'.($dmarcRua !== '' ? ' rua=mailto:'.$dmarcRua : '');

        return [
            ['type' => 'MX', 'name' => $d->domain, 'value' => $d->mailHost(), 'priority' => 10],
            ['type' => 'TXT', 'name' => $d->domain, 'value' => 'v=spf1 mx -all'],
            ['type' => 'TXT', 'name' => '_dmarc.'.$d->domain, 'value' => $dmarc],
            ['type' => 'TXT', 'name' => $d->dkimName().'.'.$d->domain, 'value' => (string) $d->dkim_public],
        ];
    }

    /**
     * Verify the public DNS of a mail domain (and PTR of the server IP).
     *
     * @return array{mx: bool, spf: bool, dmarc: bool, dkim: bool, ptr: bool}
     */
    public static function check(MailDomain $d, string $serverIp): array
    {
        $cacheKey = 'dokypanel.maildns.'.($d->id ?? 'new').'.'.strtolower($d->domain).'.'.$serverIp;

        return Cache::remember($cacheKey, 300, fn (): array => self::checkUncached($d, $serverIp));
    }

    /**
     * @return array{mx: bool, spf: bool, dmarc: bool, dkim: bool, ptr: bool}
     */
    private static function checkUncached(MailDomain $d, string $serverIp): array
    {
        $mailHost = strtolower($d->mailHost());
        $hostname = strtolower((string) config('dokypanel.server_hostname'));

        // MX: the domain's MX target points to our mail host.
        $mxOk = false;
        foreach (self::parseMxLines(self::dig($d->domain, 'MX') ?? []) as $target) {
            if ($target === $mailHost) {
                $mxOk = true;
            }
        }

        // SPF in any TXT record of the domain.
        $spfOk = false;
        foreach (self::txt($d->domain) as $txt) {
            if (stripos($txt, 'v=spf1') === 0) {
                $spfOk = true;
            }
        }

        // DMARC record.
        $dmarcOk = false;
        foreach (self::txt('_dmarc.'.$d->domain) as $txt) {
            if (stripos($txt, 'v=DMARC1') === 0) {
                $dmarcOk = true;
            }
        }

        // DKIM: the published public key matches the panel's stored key.
        $dkimOk = false;
        $pub = (string) $d->dkim_public;
        if (preg_match('/p=([A-Za-z0-9+\/=]+)/', $pub, $m)) {
            $keyProbe = substr($m[1], 0, 48);
            foreach (self::txt($d->dkimName().'.'.$d->domain) as $txt) {
                $flat = preg_replace('/\s+/', '', $txt) ?? '';
                if (stripos($flat, 'v=DKIM1') !== false && str_contains($flat, 'p='.$keyProbe)) {
                    $dkimOk = true;
                }
            }
        }

        // PTR of the server IPv4 must match the server hostname (HELO name).
        // Prefer a public DNS lookup (dig) so /etc/hosts entries cannot mask it.
        $ptrName = $serverIp !== '' ? self::reverseName($serverIp) : '';
        $ptrOk = $ptrName !== '' && $ptrName === $hostname;

        return ['mx' => $mxOk, 'spf' => $spfOk, 'dmarc' => $dmarcOk, 'dkim' => $dkimOk, 'ptr' => $ptrOk];
    }

    /**
     * Reverse lookup of an IPv4 address via public DNS. No local fallback, so a
     * missing dig answer is reported as unknown instead of a loopback guess.
     */
    private static function reverseName(string $ip): string
    {
        $ip = trim($ip);
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return '';
        }
        $arpa = implode('.', array_reverse(explode('.', $ip))).'.in-addr.arpa';
        $lines = self::dig($arpa, 'PTR');
        if ($lines === null) {
            return '';
        }

        return strtolower(rtrim(trim((string) ($lines[0] ?? '')), '.'));
    }

    /**
     * Public nameservers of a domain (sorted, lowercase, without trailing dot).
     * Returns null when the public lookup failed.
     *
     * @return list<string>|null
     */
    public static function publicNameservers(string $domain): ?array
    {
        $lines = self::dig($domain, 'NS');
        if ($lines === null) {
            return null;
        }

        $out = [];
        foreach ($lines as $line) {
            $host = strtolower(rtrim(trim($line), '.'));
            if ($host !== '') {
                $out[] = $host;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * Run `dig +short` against public resolvers. Returns the output lines, or
     * null when dig could not be executed/answered by any resolver.
     *
     * @return list<string>|null
     */
    public static function dig(string $name, string $type): ?array
    {
        return PublicDns::dig($name, $type);
    }

    /**
     * Parse `dig +short ... MX` output lines into lowercase MX targets.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function parseMxLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) < 2) {
                continue;
            }
            $target = strtolower(rtrim((string) end($parts), '.'));
            if ($target !== '') {
                $out[] = $target;
            }
        }

        return $out;
    }

    /**
     * Parse `dig +short ... TXT` output lines. Multiple quoted chunks of one record are
     * concatenated (long DKIM keys); quotes are removed.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function parseTxtLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $s = trim($line);
            if ($s === '') {
                continue;
            }
            $s = preg_replace('/"\s*"/', '', $s) ?? $s;
            $s = str_replace('"', '', $s);
            $out[] = trim($s);
        }

        return $out;
    }

    /**
     * TXT records of a name via public DNS (dig). No local fallback.
     *
     * @return list<string>
     */
    private static function txt(string $name): array
    {
        return self::parseTxtLines(self::dig($name, 'TXT') ?? []);
    }
}
