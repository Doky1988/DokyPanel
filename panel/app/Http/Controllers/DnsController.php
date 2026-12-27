<?php

namespace App\Http\Controllers;

use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\DomainRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DnsController extends Controller
{
    public function index(): View
    {
        return view('dns.index', [
            'zones' => DnsZone::withCount('records')->orderBy('domain')->get(),
        ]);
    }

    public function create(): View
    {
        return view('dns.form');
    }

    public function store(Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate(['domain' => ['required', 'string', 'max:253']]);
        $domain = DomainRules::normalize($data['domain']);

        if (! DomainRules::isValid($domain)) {
            throw ValidationException::withMessages(['domain' => 'Érvénytelen domainnév: '.$domain]);
        }
        if (in_array($domain, DomainRules::reservedHosts(), true)) {
            throw ValidationException::withMessages(['domain' => 'Ez a hosztnév a panel vagy a rendszer számára van fenntartva.']);
        }
        if (DnsZone::where('domain', $domain)->exists()) {
            throw ValidationException::withMessages(['domain' => 'Ehhez a domainhez már létezik zóna.']);
        }

        try {
            $status = $agent->statusCached();
            $ip = (string) ($status['host']['public_ipv4'] ?? '');
        } catch (AgentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
        if ($ip === '') {
            return back()->withInput()->with('error', 'Nem sikerült meghatározni a szerver nyilvános IPv4 címét.');
        }

        $zone = DnsZone::create(['domain' => $domain]);
        $records = $this->defaultRecords($domain, $ip);

        try {
            $agent->applyZone($zone->domain, $records, $zone->nameservers());
        } catch (AgentException $e) {
            $zone->delete();

            return back()->withInput()->with('error', 'A zóna létrehozása sikertelen: '.$e->getMessage());
        }

        foreach ($records as $record) {
            $zone->records()->create($record);
        }

        AuditLogger::log('dns.zone.create', $domain);

        return redirect()->route('dns.show', $zone)->with('success',
            'A(z) '.$domain.' zóna létrejött a BIND-ben. A névkiszolgálók: '.implode(', ', $zone->nameservers()).'. A domain regisztrátoránál (glue rekordokkal) ezeket kell beállítani.');
    }

    public function show(DnsZone $zone): View
    {
        $zone->load('records');

        return view('dns.show', ['zone' => $zone]);
    }

    public function storeRecord(Request $request, DnsZone $zone, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:253'],
            'type' => ['required', Rule::in(DnsRecord::TYPES)],
            'content' => ['required', 'string', 'max:2048'],
            'ttl' => ['nullable', 'integer', 'min:30', 'max:86400'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $new = [
            'name' => strtolower(trim($data['name'])),
            'type' => strtoupper($data['type']),
            'content' => trim($data['content']),
            'ttl' => (int) ($data['ttl'] ?? 300),
            'priority' => isset($data['priority']) && $data['priority'] !== '' ? (int) $data['priority'] : null,
        ];

        $existing = $zone->records()->get()->all();
        $proposed = array_merge($zone->agentRecords($existing), [$new]);

        try {
            $agent->applyZone($zone->domain, $proposed, $zone->nameservers());
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A rekord nem lett hozzáadva: '.$e->getMessage());
        }

        $zone->records()->create($new);
        AuditLogger::log('dns.record.create', $zone->domain, $new['type'].' '.$new['name']);

        return redirect()->route('dns.show', $zone)->with('success', 'A rekord hozzáadva, a zóna újratöltve.');
    }

    public function destroyRecord(DnsZone $zone, DnsRecord $record, AgentClient $agent): RedirectResponse
    {
        abort_unless($record->zone_id === $zone->id, 404);

        $remaining = collect($zone->records()->get())->reject(fn (DnsRecord $r) => $r->id === $record->id)->values()->all();

        try {
            $agent->applyZone($zone->domain, $zone->agentRecords($remaining), $zone->nameservers());
        } catch (AgentException $e) {
            return back()->with('error', 'A rekord törlése sikertelen: '.$e->getMessage());
        }

        $record->delete();
        AuditLogger::log('dns.record.delete', $zone->domain, $record->type.' '.$record->name);

        return redirect()->route('dns.show', $zone)->with('success', 'A rekord törölve, a zóna újratöltve.');
    }

    public function destroy(DnsZone $zone, AgentClient $agent): RedirectResponse
    {
        $domain = $zone->domain;

        try {
            $agent->deleteZone($zone->domain);
        } catch (AgentException $e) {
            return back()->with('error', 'A zóna törlése sikertelen: '.$e->getMessage());
        }

        $zone->delete();
        AuditLogger::log('dns.zone.delete', $domain);

        return redirect()->route('dns.index')->with('success', 'A(z) '.$domain.' zóna törölve a BIND-ből.');
    }

    /**
     * @return list<array{name: string, type: string, content: string, ttl: int, priority: ?int}>
     */
    private function defaultRecords(string $domain, string $ip): array
    {
        return [
            ['name' => 'ns1', 'type' => 'A', 'content' => $ip, 'ttl' => 300, 'priority' => null],
            ['name' => 'ns2', 'type' => 'A', 'content' => $ip, 'ttl' => 300, 'priority' => null],
            ['name' => '@', 'type' => 'NS', 'content' => 'ns1.'.$domain, 'ttl' => 300, 'priority' => null],
            ['name' => '@', 'type' => 'NS', 'content' => 'ns2.'.$domain, 'ttl' => 300, 'priority' => null],
            ['name' => '@', 'type' => 'A', 'content' => $ip, 'ttl' => 300, 'priority' => null],
            ['name' => 'www', 'type' => 'A', 'content' => $ip, 'ttl' => 300, 'priority' => null],
            ['name' => 'mail', 'type' => 'A', 'content' => $ip, 'ttl' => 300, 'priority' => null],
            ['name' => '@', 'type' => 'MX', 'content' => 'mail.'.$domain, 'ttl' => 300, 'priority' => 10],
        ];
    }
}
