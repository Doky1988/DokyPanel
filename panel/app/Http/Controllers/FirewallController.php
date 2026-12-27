<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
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

        return view('firewall.index', [
            'rules' => $rules,
            'enabled' => $enabled,
            'sshPort' => $sshPort,
            'agentError' => $error,
        ]);
    }

    public function store(Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:allow,limit,deny'],
            'port' => ['required', 'string', 'max:20'],
            'proto' => ['required', 'in:tcp,udp'],
            'from' => ['nullable', 'string', 'max:100'],
        ]);

        $port = trim($data['port']);
        if (! preg_match('/^\d{1,5}(:\d{1,5})?$/', $port)) {
            throw ValidationException::withMessages(['port' => 'A port vagy porttartomány formátuma: 443 vagy 40110:40210.']);
        }
        $from = trim((string) ($data['from'] ?? ''));

        try {
            $agent->firewallAdd($data['action'], $port, $data['proto'], $from);
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A szabály nem került hozzáadásra: '.$e->getMessage());
        }

        $desc = $data['action'].' '.$port.'/'.$data['proto'].($from !== '' ? ' innen: '.$from : '');
        AuditLogger::log('firewall.add', $desc);

        return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály hozzáadva: '.$desc.'.');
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

        return view('firewall.edit', [
            'rule' => $rule,
            'sshPort' => (int) ($res['ssh_port'] ?? 22),
        ]);
    }

    public function update(int $number, Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:allow,limit,deny'],
            'port' => ['required', 'string', 'max:20'],
            'proto' => ['required', 'in:tcp,udp'],
            'from' => ['nullable', 'string', 'max:100'],
        ]);

        $port = trim($data['port']);
        if (! preg_match('/^\d{1,5}(:\d{1,5})?$/', $port)) {
            throw ValidationException::withMessages(['port' => 'A port vagy porttartomány formátuma: 443 vagy 40110:40210.']);
        }
        $from = trim((string) ($data['from'] ?? ''));

        $oldDesc = '';
        try {
            $list = $agent->firewallList();
            $old = collect($list['rules'] ?? [])->firstWhere('number', $number);
            if ($old) {
                $oldDesc = $old['to'].' '.$old['action'].' '.$old['from'];
            }
        } catch (AgentException $e) {
            // az agent hibáját a módosítás hívása úgyis jelzi
        }

        try {
            $res = $agent->firewallUpdate($number, $data['action'], $port, $data['proto'], $from);
        } catch (AgentException $e) {
            return back()->withInput()->with('error', 'A szabály módosítása sikertelen: '.$e->getMessage());
        }

        if (! empty($res['unchanged'])) {
            return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály nem változott.');
        }

        $desc = $data['action'].' '.$port.'/'.$data['proto'].($from !== '' ? ' innen: '.$from : '');
        AuditLogger::log('firewall.update', ($oldDesc !== '' ? $oldDesc.' → ' : '').$desc);

        return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály módosítva: '.$desc.'.');
    }

    public function destroy(int $number, AgentClient $agent): RedirectResponse
    {
        $res = [];
        try {
            $res = $agent->firewallList();
            $agent->firewallDelete($number);
        } catch (AgentException $e) {
            return back()->with('error', 'A szabály nem törölhető: '.$e->getMessage());
        }

        $target = collect($res['rules'] ?? [])->firstWhere('number', $number);
        $desc = $target ? ($target['to'].' '.$target['action'].' '.$target['from']) : ('#'.$number);
        AuditLogger::log('firewall.delete', $desc);

        return redirect()->route('firewall.index')->with('success', 'A tűzfalszabály törölve: '.$desc.'.');
    }
}
