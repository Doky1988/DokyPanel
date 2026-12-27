<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\DomainRules;
use App\Support\PublicDns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SiteController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $sites = Site::withCount('ftpUsers')->orderBy('domain')->get();

        $certMap = collect();
        $agentError = null;
        try {
            $certMap = collect($agent->certs()['certs'] ?? [])->keyBy('name');
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        // Ha a tanúsítvány már létezik, de a DB-ben a site ssl jelzője még false
        // (pl. régi/inkonzisztens állapot), szinkronizáljuk a HTTPS vhostot és a flaget.
        $syncWarning = null;
        foreach ($sites as $site) {
            if ($site->ssl) {
                continue;
            }
            $cert = $certMap->get($site->domain);
            if (! $cert || empty($cert['valid'])) {
                continue;
            }
            try {
                $result = $agent->applySite($site->agentPayload(true));
                $this->rememberUid($site, $result);
                $site->ssl = true;
                $site->save();
            } catch (AgentException $e) {
                $syncWarning = 'A(z) '.$site->domain.' HTTPS állapotának szinkronizálása sikertelen: '.$e->getMessage();
            }
        }

        return view('sites.index', compact('sites', 'certMap', 'agentError', 'syncWarning'));
    }

    public function create(AgentClient $agent): View
    {
        return view('sites.form', [
            'site' => new Site(['php_version' => '8.4', 'enabled' => true, 'aliases' => []]),
            'mode' => 'create',
            'serverIp' => $this->serverIp($agent),
        ]);
    }

    private function serverIp(AgentClient $agent): string
    {
        try {
            return (string) ($agent->statusCached()['host']['public_ipv4'] ?? '');
        } catch (AgentException $e) {
            return '';
        }
    }

    public function store(Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253'],
            'aliases' => ['nullable', 'string', 'max:2000'],
            'php_version' => ['required', Rule::in(['8.4', '8.5'])],
            'ssl' => ['nullable', 'boolean'],
        ]);

        $domain = DomainRules::normalize($data['domain']);
        $this->assertDomainUsable($domain, null, 'domain');

        $aliases = $this->parseAliases($data['aliases'] ?? '');
        $aliases = array_values(array_filter($aliases, fn ($a) => $a !== $domain));
        foreach ($aliases as $alias) {
            $this->assertDomainUsable($alias, null, 'aliases');
        }

        $site = Site::create([
            'domain' => $domain,
            'aliases' => $aliases,
            'php_version' => $data['php_version'],
            'user' => 'pending',
            'enabled' => true,
            'ssl' => false,
        ]);
        $site->user = 'web'.$site->id;
        $site->save();

        try {
            $result = $agent->applySite($site->agentPayload(false));
            $this->rememberUid($site, $result);
            $site->save();
        } catch (AgentException $e) {
            $site->delete();

            return back()->withInput()->with('error', 'A weboldal létrehozása sikertelen: '.$e->getMessage());
        }

        $warning = null;
        $message = 'A(z) '.$domain.' weboldal létrejött, a kezdőoldal a '.$site->docroot().' könyvtárban van.';

        if ($request->boolean('ssl')) {
            [$ok, $info] = $this->issueCertificate($site, $agent);
            if ($ok) {
                $message .= ' A Let\'s Encrypt tanúsítvány elkészült, az oldal HTTPS-en érhető el.';
            } else {
                $warning = $info;
            }
        }

        AuditLogger::log('site.create', $domain, 'PHP '.$site->php_version.($site->ssl ? ' · SSL' : ''));

        return redirect()->route('sites.index')->with('success', $message)->with('warning', $warning);
    }

    public function edit(Site $site, AgentClient $agent): View
    {
        return view('sites.form', ['site' => $site, 'mode' => 'edit', 'serverIp' => $this->serverIp($agent)]);
    }

    public function update(Request $request, Site $site, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'aliases' => ['nullable', 'string', 'max:2000'],
            'php_version' => ['required', Rule::in(['8.4', '8.5'])],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $oldAliases = $site->aliases ?? [];
        $aliases = $this->parseAliases($data['aliases'] ?? '');
        $aliases = array_values(array_filter($aliases, fn ($a) => $a !== $site->domain));
        foreach ($aliases as $alias) {
            $this->assertDomainUsable($alias, $site->id, 'aliases');
        }

        $site->fill([
            'aliases' => $aliases,
            'php_version' => $data['php_version'],
            'enabled' => $request->boolean('enabled'),
        ]);

        try {
            $result = $agent->applySite($site->agentPayload());
            $this->rememberUid($site, $result);
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A mentés sikertelen: '.$e->getMessage());
        }

        $site->save();
        AuditLogger::log('site.update', $site->domain, 'PHP '.$site->php_version.' · '.($site->enabled ? 'aktív' : 'letiltva'));

        $warning = null;
        if ($site->enabled && $site->ssl && $aliases != $oldAliases) {
            [$ok, $info] = $this->issueCertificate($site, $agent);
            if (! $ok) {
                $warning = 'Az alias domainek változtak, de a tanúsítvány nem lett újra kiállítva: '.$info;
            }
        }

        return redirect()->route('sites.index')->with('success', 'A(z) '.$site->domain.' weboldal beállításai mentve.')->with('warning', $warning);
    }

    public function issueSsl(Site $site, AgentClient $agent): RedirectResponse
    {
        if (! $site->enabled) {
            return back()->with('error', 'Előbb engedélyezd a weboldalt.');
        }
        [$ok, $info] = $this->issueCertificate($site, $agent);
        AuditLogger::log('site.ssl', $site->domain, $ok ? 'Sikeres' : $info);

        if ($ok) {
            return back()->with('success', 'A(z) '.$site->domain.' tanúsítványa elkészült és a HTTPS aktív.');
        }

        return back()->with('warning', $info);
    }

    public function destroy(Site $site, AgentClient $agent): RedirectResponse
    {
        $domain = $site->domain;

        try {
            $agent->deleteSite([
                'id' => $site->id,
                'domain' => $site->domain,
                'user' => $site->user,
                'php_version' => $site->php_version,
            ]);
        } catch (AgentException $e) {
            return back()->with('error', 'A törlés sikertelen: '.$e->getMessage());
        }

        $site->delete();
        AuditLogger::log('site.delete', $domain);

        return redirect()->route('sites.index')->with('success', 'A(z) '.$domain.' weboldal, a hozzá tartozó felhasználó és könyvtár törölve.');
    }

    /**
     * Request a Let's Encrypt certificate (if the DNS already points here) and
     * switch the vhost to HTTPS.
     *
     * @return array{0: bool, 1: string}
     */
    private function issueCertificate(Site $site, AgentClient $agent): array
    {
        try {
            $status = $agent->statusCached();
            $ip = (string) ($status['host']['public_ipv4'] ?? '');
        } catch (AgentException $e) {
            return [false, $e->getMessage()];
        }

        $names = array_merge([$site->domain], $site->aliases ?? []);
        $notReady = [];
        $lookupFailed = [];
        foreach ($names as $name) {
            $ips = PublicDns::aRecords($name);
            if ($ips === null) {
                $lookupFailed[] = $name;
                continue;
            }
            if ($ip === '' || ! in_array($ip, $ips, true)) {
                $notReady[] = $name;
            }
        }
        if ($lookupFailed) {
            return [false, 'A nyilvános DNS-lekérdezés nem érhető el ('.implode(', ', $lookupFailed).'), ezért a Let\'s Encrypt tanúsítvány most nem ellenőrizhető. Próbáld újra később.'];
        }
        if ($notReady) {
            return [false, 'A DNS még nem mutat erre a szerverre ('.implode(', ', $notReady).'), ezért a Let\'s Encrypt tanúsítvány nem kérhető. Ha a DNS már átállt, a weboldal szerkesztőjében igényeld újra.'];
        }

        try {
            $res = $agent->issueCert($site->domain, $site->aliases ?? []);
        } catch (AgentException $e) {
            return [false, $e->getMessage()];
        }
        if (empty($res['ok'])) {
            return [false, (string) ($res['error'] ?? 'A tanúsítvány igénylése sikertelen.')];
        }

        try {
            $agent->applySite($site->agentPayload(true));
        } catch (AgentException $e) {
            return [false, 'A tanúsítvány elkészült, de a HTTPS beállítása sikertelen: '.$e->getMessage()];
        }

        $site->ssl = true;
        $site->save();
        AgentClient::forgetTopbarCache();

        return [true, 'A tanúsítvány elkészült.'];
    }

    /**
     * @return list<string>
     */
    private function parseAliases(string $raw): array
    {
        $parts = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $alias = DomainRules::normalize($part);
            if (! DomainRules::isValid($alias)) {
                throw ValidationException::withMessages(['aliases' => 'Érvénytelen alias domain: '.$part]);
            }
            $out[$alias] = $alias;
        }

        return array_values($out);
    }

    /**
     * Persist the numeric uid/gid of the website's system user (needed for ProFTPD SQL auth).
     */
    private function rememberUid(Site $site, array $result): void
    {
        if (! empty($result['uid'])) {
            $site->uid = (int) $result['uid'];
            $site->gid = (int) ($result['gid'] ?? $result['uid']);
        }
    }

    private function assertDomainUsable(string $domain, ?int $ignoreSiteId, string $field): void
    {
        if (! DomainRules::isValid($domain)) {
            throw ValidationException::withMessages([$field => 'Érvénytelen domainnév: '.$domain.'. Csak ASCII domainnév használható (pl. example.com); nemzetközi domain esetén a punycode alakot add meg.']);
        }
        if (DomainRules::isReserved($domain)) {
            throw ValidationException::withMessages([$field => 'Ez a domain a panel vagy a rendszer számára van fenntartva: '.$domain]);
        }
        if (DomainRules::inUse($domain, $ignoreSiteId)) {
            throw ValidationException::withMessages([$field => 'Ez a domain vagy alias már használatban van: '.$domain]);
        }
    }
}
