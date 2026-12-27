<?php

namespace App\Http\Controllers;

use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\MailMailbox;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\DomainRules;
use App\Support\MailDns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MailDomainController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $domains = MailDomain::withCount(['mailboxes', 'aliases'])->orderBy('domain')->get();

        $queue = null;
        try {
            $queue = (int) ($agent->mailStatus()['queue'] ?? 0);
        } catch (AgentException $e) {
            // shown as unavailable
        }

        return view('mail.index', compact('domains', 'queue'));
    }

    public function create(AgentClient $agent): View
    {
        $serverIp = '';
        try {
            $serverIp = (string) ($agent->statusCached()['host']['public_ipv4'] ?? '');
        } catch (AgentException $e) {
        }

        return view('mail.create', [
            'sites' => \App\Models\Site::orderBy('domain')->pluck('domain'),
            'mailHost' => 'mail.'.config('dokypanel.server_hostname'),
            'serverIp' => $serverIp,
        ]);
    }

    public function store(Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate(['domain' => ['required', 'string', 'max:253']]);
        $domain = DomainRules::normalize($data['domain']);

        if (! DomainRules::isValid($domain)) {
            throw ValidationException::withMessages(['domain' => 'Érvénytelen domainnév: '.$domain]);
        }
        if (DomainRules::isReserved($domain)) {
            throw ValidationException::withMessages(['domain' => 'Ez a domain a panel vagy a rendszer számára van fenntartva: '.$domain]);
        }
        if (MailDomain::where('domain', $domain)->exists()) {
            throw ValidationException::withMessages(['domain' => 'Ehhez a domainhez már létezik levelezési beállítás.']);
        }

        try {
            $result = $agent->applyMailDomain($domain);
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A levelezési domain létrehozása sikertelen: '.$e->getMessage());
        }

        $mailDomain = MailDomain::create([
            'domain' => $domain,
            'dkim_selector' => (string) ($result['selector'] ?? 'dkim'),
            'dkim_public' => (string) ($result['dkim_record'] ?? ''),
            'active' => true,
        ]);

        AuditLogger::log('mail.domain.create', $domain);

        [$synced, $syncMessage] = $this->syncToZone($mailDomain, $agent);

        $message = 'A(z) '.$domain.' levelezési domain létrejött, a DKIM kulcs elkészült.';
        if ($synced) {
            $message .= ' '.$syncMessage;
        }

        return redirect()->route('mail.show', $mailDomain)
            ->with('success', $message)
            ->with('warning', $synced ? null : 'A saját BIND zóna nem frissült: '.$syncMessage.' A szükséges rekordokat a lenti lista mutatja.');
    }

    public function show(MailDomain $mailDomain, AgentClient $agent): View
    {
        $mailDomain->load(['mailboxes', 'aliases']);

        $serverIp = '';
        try {
            $serverIp = (string) ($agent->statusCached()['host']['public_ipv4'] ?? '');
        } catch (AgentException $e) {
        }

        $checks = MailDns::check($mailDomain, $serverIp);
        $records = MailDns::requiredRecords($mailDomain);
        $zone = DnsZone::where('domain', $mailDomain->domain)->first();

        // Csak akkor ajánljuk a BIND zóna frissítését a nyilvános DNS-re, ha a domain
        // névkiszolgálói tényleg a szerver BIND-jére mutatnak (különben pl. Hetzner DNS).
        $publicNs = MailDns::publicNameservers($mailDomain->domain) ?? [];
        $bindNs = $zone ? array_map('strtolower', $zone->nameservers()) : [];
        $useBind = $zone !== null && count($publicNs) > 0 && count(array_diff($publicNs, $bindNs)) === 0;

        return view('mail.show', [
            'domain' => $mailDomain,
            'checks' => $checks,
            'records' => $records,
            'zone' => $zone,
            'useBind' => $useBind,
            'publicNs' => $publicNs,
            'serverIp' => $serverIp,
            'webmailUrl' => 'https://'.config('dokypanel.server_hostname').'',
        ]);
    }

    public function syncDns(MailDomain $mailDomain, AgentClient $agent): RedirectResponse
    {
        [$ok, $message] = $this->syncToZone($mailDomain, $agent);
        AuditLogger::log('mail.dns.sync', $mailDomain->domain, $message);

        return back()->with($ok ? 'success' : 'error', $message);
    }

    public function destroy(MailDomain $mailDomain, AgentClient $agent): RedirectResponse
    {
        if ($mailDomain->mailboxes()->count() > 0) {
            return back()->with('error', 'Előbb töröld a domainhez tartozó postafiókokat.');
        }

        $domain = $mailDomain->domain;

        try {
            $agent->deleteMailDomain($mailDomain->domain);
        } catch (AgentException $e) {
            return back()->with('error', 'A törlés sikertelen: '.$e->getMessage());
        }

        $mailDomain->delete();
        AuditLogger::log('mail.domain.delete', $domain);

        return redirect()->route('mail.index')->with('success', 'A(z) '.$domain.' levelezési domain törölve (DKIM kulcs, Rspamd bejegyzés, levéltár).');
    }

    /**
     * Add the mail records (MX, SPF, DMARC, DKIM) to the domain's BIND zone when the
     * domain is managed by the built-in DNS module. Existing records are not duplicated.
     *
     * @return array{0: bool, 1: string}
     */
    private function syncToZone(MailDomain $d, AgentClient $agent): array
    {
        $zone = DnsZone::where('domain', $d->domain)->first();
        if (! $zone) {
            return [false, 'a(z) '.$d->domain.' domainhez nincs BIND zóna a panelen (külső DNS-szolgáltatót használsz)'];
        }
        if (empty($d->dkim_public)) {
            return [false, 'a DKIM rekord még nem készült el'];
        }

        $existing = $zone->records()->get();
        $has = fn (string $name, array $types) => $existing->contains(fn (DnsRecord $r) => $r->name === $name && in_array($r->type, $types, true));
        $dmarc = collect(MailDns::requiredRecords($d))->firstWhere('name', '_dmarc.'.$d->domain)['value'] ?? 'v=DMARC1; p=none';

        $toCreate = [];
        $dkimExisting = $existing->first(fn (DnsRecord $r) => $r->name === $d->dkimName() && in_array($r->type, ['TXT', 'DKIM'], true));

        if (! $has('@', ['MX'])) {
            $toCreate[] = ['name' => '@', 'type' => 'MX', 'content' => $d->mailHost(), 'ttl' => 300, 'priority' => 10];
        }
        if (! $existing->contains(fn (DnsRecord $r) => $r->name === '@' && in_array($r->type, ['TXT', 'SPF'], true) && stripos($r->content, 'v=spf1') === 0)) {
            $toCreate[] = ['name' => '@', 'type' => 'SPF', 'content' => 'v=spf1 mx -all', 'ttl' => 300, 'priority' => null];
        }
        if (! $has('_dmarc', ['TXT', 'DMARC'])) {
            $toCreate[] = ['name' => '_dmarc', 'type' => 'DMARC', 'content' => $dmarc, 'ttl' => 300, 'priority' => null];
        }
        $dkimChanged = false;
        if (! $dkimExisting) {
            $toCreate[] = ['name' => $d->dkimName(), 'type' => 'DKIM', 'content' => $d->dkim_public, 'ttl' => 300, 'priority' => null];
        } elseif ($dkimExisting->content !== $d->dkim_public) {
            $dkimChanged = true;
        }

        if (! $toCreate && ! $dkimChanged) {
            return [true, 'A BIND zóna már tartalmazza a szükséges levelezési rekordokat.'];
        }

        // Build the full record list for the agent (with the updated DKIM record).
        $proposed = [];
        foreach ($existing as $r) {
            $content = ($dkimChanged && $r->id === $dkimExisting->id) ? $d->dkim_public : $r->content;
            $proposed[] = ['name' => $r->name, 'type' => $r->type, 'content' => $content, 'ttl' => (int) $r->ttl, 'priority' => $r->priority];
        }
        foreach ($toCreate as $rec) {
            $proposed[] = $rec;
        }

        try {
            $agent->applyZone($zone->domain, $proposed, $zone->nameservers());
        } catch (AgentException $e) {
            return [false, $e->getMessage()];
        }

        if ($dkimChanged) {
            $dkimExisting->update(['content' => $d->dkim_public]);
        }
        foreach ($toCreate as $rec) {
            $zone->records()->create($rec);
        }

        return [true, 'A BIND zóna frissült a levelezési rekordokkal (MX, SPF, DMARC, DKIM).'];
    }
}
