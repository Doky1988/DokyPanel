<?php

namespace App\Http\Controllers;

use App\Models\FirewallLabel;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\FirewallServices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class FirewallController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $rules = [];
        $enabled = false;
        $sshPort = 22;
        $error = null;

        try {
            $res = $agent->firewallList();
            $rules = $res['rules'] ?? [];
            $enabled = (bool) ($res['enabled'] ?? false);
            $sshPort = (int) ($res['ssh_port'] ?? 22);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        $labels = FirewallLabel::pluck('label', 'rule_key');
        $rows = $this->groupRules($rules);
        foreach ($rows as &$row) {
            $key = $this->ruleKey($row['to'], $row['action'], $row['from']);
            $custom = $labels[$key] ?? null;
            $service = FirewallServices::describe($row, $sshPort);
            if ($custom !== null && $custom !== '') {
                $service['name'] = $custom;
                $service['custom'] = true;
                if (! $service['known']) {
                    $service['desc'] = 'saját megnevezés';
                }
            } else {
                $service['custom'] = false;
            }
            $row['service'] = $service;
        }
        unset($row);

        return view('firewall.index', [
            'rules' => $rows,
            'enabled' => $enabled,
            'sshPort' => $sshPort,
            'agentError' => $error,
        ]);
    }

    /**
     * Az UFW az IPv4-es és IPv6-os szabályokat külön tárolja; a megjelenítéshez
     * a két sort (azonos cél, művelet és forrás) egy sorba vonjuk össze.
     *
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    private function groupRules(array $rules): array
    {
        $groups = [];
        foreach ($rules as $r) {
            $rawTo = (string) ($r['to'] ?? '');
            $rawFrom = (string) ($r['from'] ?? '');
            $to = $this->stripV6($rawTo);
            $from = $this->stripV6($rawFrom);
            $ipv6 = ! empty($r['ipv6']) || str_contains($rawTo, '(v6)') || str_contains($rawFrom, '(v6)');
            $key = $to.'|'.strtoupper((string) ($r['action'] ?? '')).'|'.$from;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'number' => (int) ($r['number'] ?? 0),
                    'numbers' => [],
                    'to' => $to,
                    'action' => (string) ($r['action'] ?? ''),
                    'from' => $from,
                    'protected' => ! empty($r['protected']),
                    'editable' => ! empty($r['editable']),
                    'mode' => (string) ($r['mode'] ?? ''),
                    'port' => (string) ($r['port'] ?? ''),
                    'proto' => (string) ($r['proto'] ?? ''),
                    'source' => (string) ($r['source'] ?? ''),
                    'ipv4' => false,
                    'ipv6' => false,
                ];
            }

            $g = &$groups[$key];
            $g['numbers'][] = (int) ($r['number'] ?? 0);
            if ($ipv6) {
                $g['ipv6'] = true;
            } else {
                $g['ipv4'] = true;
            }
            $g['protected'] = $g['protected'] || ! empty($r['protected']);
            $g['editable'] = $g['editable'] && ! empty($r['editable']);
            unset($g);
        }

        return array_values($groups);
    }

    private function stripV6(string $value): string
    {
        return trim((string) preg_replace('/\s*\(v6\)\s*$/', '', trim($value)));
    }

    private function normalizeSource(string $value): string
    {
        $value = trim($value);

        return str_contains($value, ':') ? strtolower($value) : $value;
    }

    private function ruleKey(string $to, string $action, string $from): string
    {
        $action = trim((string) preg_replace('/\s+/', ' ', strtoupper(trim($action))));

        return $this->stripV6($to).'|'.$action.'|'.$this->normalizeSource($this->stripV6($from));
    }

    private function keyFromParts(string $port, string $proto, string $mode, string $from): string
    {
        $fromBase = $from !== '' ? $this->normalizeSource($from) : 'Anywhere';

        return $port.'/'.$proto.'|'.strtoupper(trim($mode)).' IN|'.$fromBase;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
     */
    private function validatedRule(Request $request): array
    {
        $data = $request->validate([
            'action' => ['required', 'in:allow,limit,deny'],
            'port' => ['required', 'string', 'max:20'],
            'proto' => ['required', 'in:tcp,udp'],
            'from' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:80'],
        ], [
            'name.max' => 'A szolgáltatás neve legfeljebb 80 karakter lehet.',
        ]);

        $port = trim($data['port']);
        if (! preg_match('/^\d{1,5}(:\d{1,5})?$/', $port)) {
            throw ValidationException::withMessages(['port' => 'A port vagy porttartomány formátuma: 443 vagy 40110:40210.']);
        }

        return [
            (string) $data['action'],
            $port,
            (string) $data['proto'],
            trim((string) ($data['from'] ?? '')),
            trim((string) ($data['name'] ?? '')),
        ];
    }

    public function store(Request $request, AgentClient $agent): RedirectResponse
    {
        [$action, $port, $proto, $from, $name] = $this->validatedRule($request);

        try {
            $agent->firewallAdd($action, $port, $proto, $from);
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A szabály nem került hozzáadásra: '.$e->getMessage());
        }

        $key = $this->keyFromParts($port, $proto, $action, $from);
        if ($name !== '') {
            FirewallLabel::updateOrCreate(['rule_key' => $key], ['label' => $name]);
        } else {
            FirewallLabel::where('rule_key', $key)->delete();
        }

        $desc = $action.' '.$port.'/'.$proto.($from !== '' ? ' innen: '.$from : '');
        AuditLogger::log('firewall.add', $desc.($name !== '' ? ' · név: '.$name : ''));

        return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály hozzáadva: '.$desc.($name !== '' ? ' (név: '.$name.')' : '').'.');
    }

    public function edit(int $number, AgentClient $agent): View|RedirectResponse
    {
        try {
            $res = $agent->firewallList();
        } catch (AgentException $e) {
            return redirect()->route('firewall.index')->with('error', 'A DokyPanel agent nem érhető el: '.$e->getMessage());
        }

        $rules = $res['rules'] ?? [];
        $rule = collect($rules)->firstWhere('number', $number);
        if (! $rule) {
            return redirect()->route('firewall.index')->with('error', 'A szabály nem található (lehet, hogy közben módosult a lista).');
        }
        if (! empty($rule['protected'])) {
            return redirect()->route('firewall.index')->with('error', 'Az SSH hozzáférést védő szabály nem szerkeszthető.');
        }
        if (empty($rule['editable'])) {
            return redirect()->route('firewall.index')->with('error', 'Ez a szabály a panelen nem szerkeszthető (csak port/protokoll alapú bejövő szabály).');
        }

        $sshPort = (int) ($res['ssh_port'] ?? 22);
        $key = $this->ruleKey((string) $rule['to'], (string) $rule['action'], (string) $rule['from']);
        $customName = FirewallLabel::where('rule_key', $key)->value('label');

        return view('firewall.edit', [
            'rule' => $rule,
            'sshPort' => $sshPort,
            'service' => FirewallServices::describe($rule, $sshPort),
            'customName' => $customName,
        ]);
    }

    public function update(int $number, Request $request, AgentClient $agent): RedirectResponse
    {
        [$action, $port, $proto, $from, $name] = $this->validatedRule($request);

        $oldDesc = '';
        $oldKey = null;
        $oldCustom = null;
        $oldAutoName = '';
        $sshPort = 22;
        try {
            $list = $agent->firewallList();
            $sshPort = (int) ($list['ssh_port'] ?? 22);
            $old = collect($list['rules'] ?? [])->firstWhere('number', $number);
            if ($old) {
                $oldDesc = $old['to'].' '.$old['action'].' '.$old['from'];
                $oldKey = $this->ruleKey((string) $old['to'], (string) $old['action'], (string) $old['from']);
                $oldCustom = FirewallLabel::where('rule_key', $oldKey)->value('label');
                $oldAutoName = FirewallServices::describe($old, $sshPort)['name'];
            }
        } catch (AgentException $e) {
            // az agent hibáját a módosítás hívása úgyis jelzi
        }

        try {
            $res = $agent->firewallUpdate($number, $action, $port, $proto, $from);
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A szabály módosítása sikertelen: '.$e->getMessage());
        }

        $ruleChanged = empty($res['unchanged']);

        $newKey = $this->keyFromParts($port, $proto, $action, $from);
        $newAutoName = FirewallServices::describe(['port' => $port, 'proto' => $proto], $sshPort)['name'];
        $newCustom = ($name === '' || $name === $newAutoName) ? null : $name;

        // A saját név követi a szabályt: régi kulcs törlése, új kulcson mentés.
        $labelChanged = false;
        if ($oldKey !== null && $oldKey !== $newKey && $oldCustom !== null) {
            FirewallLabel::where('rule_key', $oldKey)->delete();
            $labelChanged = true;
        }
        $existing = FirewallLabel::where('rule_key', $newKey)->value('label');
        if ($newCustom === null) {
            if ($existing !== null) {
                FirewallLabel::where('rule_key', $newKey)->delete();
                $labelChanged = true;
            }
        } else {
            if ($oldKey === null || $oldKey !== $newKey) {
                if ($existing !== $newCustom) {
                    $labelChanged = true;
                }
            } else {
                $labelChanged = ($oldCustom !== $newCustom);
            }
            FirewallLabel::updateOrCreate(['rule_key' => $newKey], ['label' => $newCustom]);
        }

        if (! $ruleChanged && ! $labelChanged) {
            return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály nem változott.');
        }

        $desc = $action.' '.$port.'/'.$proto.($from !== '' ? ' innen: '.$from : '');
        if ($ruleChanged) {
            $subject = ($oldDesc !== '' ? $oldDesc.' → ' : '').$desc;
            if ($labelChanged) {
                $subject .= ' · szolgáltatás neve: '.($newCustom ?? 'automatikus');
            }
            AuditLogger::log('firewall.update', $subject);

            return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály módosítva: '.$desc.'.');
        }

        $oldDisplay = $oldCustom ?? $oldAutoName;
        $newDisplay = $newCustom ?? $newAutoName;
        AuditLogger::log('firewall.update', 'szolgáltatás neve: '.$oldDisplay.' → '.$newDisplay);

        if ($newCustom !== null) {
            return redirect()->route('firewall.index')->with('success', 'A szolgáltatás neve módosítva: „'.$newCustom.'”.');
        }

        return redirect()->route('firewall.index')->with('success', 'A szolgáltatás neve visszaállítva az automatikusra: '.$newAutoName.'.');
    }

    public function destroy(int $number, AgentClient $agent): RedirectResponse
    {
        $res = [];
        $oldKey = null;
        try {
            $res = $agent->firewallList();
            $agent->firewallDelete($number);
        } catch (AgentException $e) {
            return back()->with('error', 'A szabály nem törölhető: '.$e->getMessage());
        }

        $target = collect($res['rules'] ?? [])->firstWhere('number', $number);
        if ($target) {
            $oldKey = $this->ruleKey((string) $target['to'], (string) $target['action'], (string) $target['from']);
            FirewallLabel::where('rule_key', $oldKey)->delete();
        }
        $desc = $target ? ($target['to'].' '.$target['action'].' '.$target['from']) : ('#'.$number);
        AuditLogger::log('firewall.delete', $desc);

        return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály törölve: '.$desc.'.');
    }
}
