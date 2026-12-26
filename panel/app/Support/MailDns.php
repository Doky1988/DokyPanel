<?php

namespace App\Support;

use App\Models\MailDomain;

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
        $mailHost = strtolower($d->mailHost());
        $hostname = strtolower((string) config('dokypanel.server_hostname'));

        // MX: the domain's MX target points to our mail host.
        $mxOk = false;
        foreach (@dns_get_record($d->domain, DNS_MX) ?: [] as $r) {
            if (strtolower(rtrim((string) ($r['target'] ?? ''), '.')) === $mailHost) {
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
        $ptrName = $serverIp !== '' ? (string) @gethostbyaddr($serverIp) : '';
        $ptrOk = $ptrName !== '' && strtolower(rtrim($ptrName, '.')) === $hostname;

        return ['mx' => $mxOk, 'spf' => $spfOk, 'dmarc' => $dmarcOk, 'dkim' => $dkimOk, 'ptr' => $ptrOk];
    }

    /**
     * @return list<string>
     */
    private static function txt(string $name): array
    {
        $out = [];
        foreach (@dns_get_record($name, DNS_TXT) ?: [] as $r) {
            $out[] = (string) ($r['txt'] ?? '');
        }

        return $out;
    }
}
