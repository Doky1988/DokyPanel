<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class CertController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $certs = [];
        $error = null;
        try {
            $certs = $agent->certs()['certs'] ?? [];
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        usort($certs, fn ($a, $b) => $a['days_left'] <=> $b['days_left']);

        $siteDomains = Site::query()->pluck('domain')
            ->map(fn ($domain) => strtolower((string) $domain))
            ->all();
        $panelHost = strtolower((string) config('dokypanel.panel_host'));
        $serverHostname = strtolower((string) config('dokypanel.server_hostname'));
        $mailHost = 'mail.'.$serverHostname;

        foreach ($certs as &$cert) {
            $name = strtolower((string) ($cert['name'] ?? ''));
            $cert['display_name'] = (string) ($cert['name'] ?? '');
            $cert['display_context'] = null;
            if ($name === 'dokypanel-ftp') {
                $cert['display_name'] = 'ProFTPD (FTPS)';
                $cert['display_context'] = (string) (($cert['domains'][0] ?? null) ?: ($cert['name'] ?? ''));
            } elseif ($name !== '' && $name === $panelHost) {
                $cert['display_name'] = 'DokyPanel';
                $cert['display_context'] = (string) $cert['name'];
            } elseif ($name !== '' && $name === $mailHost) {
                $cert['display_name'] = 'Levelező szerver / webmail';
                $cert['display_context'] = (string) $cert['name'];
            } elseif ($name !== '' && in_array($name, $siteDomains, true)) {
                $cert['display_context'] = 'Weboldal';
            } elseif ($name !== '' && $name === $serverHostname) {
                $cert['display_name'] = 'Szerver hosztnév';
                $cert['display_context'] = (string) $cert['name'];
            }
        }
        unset($cert);

        return view('certs.index', ['certs' => $certs, 'agentError' => $error]);
    }

    public function renew(string $name, AgentClient $agent): RedirectResponse
    {
        // Certbot renew for one certificate (cert-name == website domain, or the panel host).
        $aliases = Site::where('domain', $name)->first()?->aliases ?? [];
        $certName = null;
        $domain = $name;
        if ($name === 'dokypanel-ftp') {
            // A ProFTPD FTPS szolgáltatástanúsítványa a szerver hosztnévre szól, de
            // külön cert-name alatt él, hogy ne ütközzön a weboldal tanúsítványával.
            $certName = 'dokypanel-ftp';
            $domain = (string) config('dokypanel.server_hostname');
            $aliases = [];
        }
        try {
            $res = $agent->issueCert($domain, $aliases, $certName);
            $ok = ! empty($res['ok']);
        } catch (AgentException $e) {
            return back()->with('error', $e->getMessage());
        }

        AuditLogger::log('cert.renew', $name, $ok ? 'Sikeres' : 'Sikertelen');
        if ($ok) {
            AgentClient::forgetTopbarCache();
        }

        $label = $name === 'dokypanel-ftp' ? 'A ProFTPD FTPS tanúsítványa' : 'A(z) '.$name.' tanúsítványa';

        return $ok
            ? back()->with('success', $label.' érvényes és naprakész (ha lejárt volna, megújult).')
            : back()->with('warning', 'A tanúsítvány megújítása most nem sikerült: '.($res['error'] ?? 'ismeretlen hiba'));
    }
}
