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
