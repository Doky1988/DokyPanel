@extends('layouts.app')
@section('title', 'Tűzfal')
@section('subtitle', 'UFW · '.($enabled ? 'aktív' : 'inaktív').' · '.count($rules).' szabály · SSH port: '.$sshPort)

@section('content')
@php
    $openNewFirewall = $errors->any()
        || old('action') !== null
        || old('port') !== null
        || old('proto') !== null
        || old('from') !== null
        || old('name') !== null;
@endphp

@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@endif

<details class="help-details">
    <summary>
        <svg class="ic"><use href="#i-lock"></use></svg>
        <span class="help-details-title">Tűzfal súgó</span>
        <span class="help-details-sub">Az SSH port védett, a tűzfal a panelről nem kapcsolható ki.</span>
        <svg class="ic help-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
    </summary>
    <div class="help-details-body">
        A tűzfal a panelről nem kapcsolható ki, és az SSH portját (<strong>{{ $sshPort }}/tcp</strong>) mindenhonnan engedélyező szabály nem törölhető és nem szerkeszthető, illetve az SSH portjára nem vehető fel tiltó szabály – így nem lehet kizárni magunkat a szerverről. A fogaskerék gombbal a szabály szerkeszthető, és ott a szolgáltatás neve is átírható; a szerkesztés és a törlés az IPv4/IPv6 párt együtt kezeli. A táblázatban a párok egy sorban jelennek meg.
    </div>
</details>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-firewall"></use></svg>Tűzfalszabályok</div>
            <div class="card-sub">Bejövő forgalom szabályai (UFW, alapértelmezés: bejövő tiltva, kimenő engedélyezve)</div>
        </div>
        <div class="grow"></div>
        <span class="badge {{ $enabled ? 'green' : 'red' }}"><span class="dot"></span>{{ $enabled ? 'Tűzfal aktív' : 'Tűzfal inaktív' }}</span>
        <button type="button" class="btn primary" data-sheet-open="firewall-new" aria-haspopup="dialog" aria-controls="firewall-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új szabály
        </button>
    </div>
    <div class="table-scroll">
        <table class="table-wide">
            <thead>
                <tr><th>#</th><th>Port / cél</th><th>Szolgáltatás</th><th>Művelet</th><th>Forrás</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($rules as $r)
                    <tr>
                        <td class="mono muted cell-num" data-label="#">{{ $r['number'] }}</td>
                        <td data-label="Port / cél">
                            <span class="cell-value">
                                <span class="badge gray mono">{{ $r['to'] }}</span>
                                @if ($r['ipv4'] && $r['ipv6'])
                                    <span class="badge blue" title="A szabály IPv4-re és IPv6-ra is érvényes">IPv4 + IPv6</span>
                                @elseif ($r['ipv6'])
                                    <span class="badge blue">IPv6</span>
                                @else
                                    <span class="badge gray">IPv4</span>
                                @endif
                            </span>
                        </td>
                        <td data-label="Szolgáltatás">
                            <div><strong>{{ $r['service']['name'] }}</strong></div>
                            <div class="note">{{ $r['service']['desc'] }}</div>
                        </td>
                        <td data-label="Művelet">
                            <span class="badge {{ str_contains($r['action'], 'ALLOW') ? 'green' : (str_contains($r['action'], 'LIMIT') ? 'blue' : 'red') }}">{{ $r['action'] }}</span>
                        </td>
                        <td class="mono" data-label="Forrás">{{ $r['from'] }}</td>
                        <td data-label="">
                            <div class="row-actions">
                                @if (! empty($r['protected']))
                                    <span class="badge green" title="Az SSH hozzáférést védő szabály nem törölhető és nem szerkeszthető"><svg class="ic"><use href="#i-lock"></use></svg>Védett</span>
                                @else
                                    @if (! empty($r['editable']))
                                        <a class="icon-action" href="{{ route('firewall.edit', $r['number']) }}" title="Szabály szerkesztése" aria-label="Szabály szerkesztése"><svg class="ic"><use href="#i-gear"></use></svg></a>
                                    @endif
                                    <form method="POST" action="{{ route('firewall.destroy', $r['number']) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $r['to'] }} ({{ $r['action'] }}, {{ $r['from'] }}) szabályt?">
                                        @csrf
                                        @method('DELETE')
                                        <button class="icon-action" type="submit" title="Szabály törlése" aria-label="Szabály törlése"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="note">Nincs megjeleníthető szabály (vagy az agent nem érhető el).</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ count($rules) }} szabály (az IPv4/IPv6 párok egy sorban)</span>
        <span>A szabályok azonnal, újratöltés nélkül érvénybe lépnek</span>
    </div>
</div>

<x-sheet id="firewall-new" title="Új tűzfalszabály" subtitle="Port vagy porttartomány engedélyezése, korlátozása vagy tiltása" icon="i-firewall" :open="$openNewFirewall">
    <form method="POST" action="{{ route('firewall.store') }}" data-submit-once autocomplete="off">
        @csrf
        <div class="form-grid">
            <div class="field field-wide">
                <label for="action">Művelet</label>
                <select id="action" name="action" class="input">
                    <option value="allow" @selected(old('action', 'allow') === 'allow')>Engedélyezés (allow)</option>
                    <option value="limit" @selected(old('action') === 'limit')>Engedélyezés korlátozással (limit – brute-force védelem)</option>
                    <option value="deny" @selected(old('action') === 'deny')>Tiltás (deny)</option>
                </select>
                @error('action') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="port">Port vagy porttartomány</label>
                <input id="port" name="port" type="text" class="input mono" value="{{ old('port') }}" placeholder="pl. 8443 vagy 40110:40210" required maxlength="20" spellcheck="false" data-sheet-autofocus>
                @error('port') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="proto">Protokoll</label>
                <select id="proto" name="proto" class="input">
                    <option value="tcp" @selected(old('proto', 'tcp') === 'tcp')>TCP</option>
                    <option value="udp" @selected(old('proto') === 'udp')>UDP</option>
                </select>
                @error('proto') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field field-wide">
                <label for="from">Forrás (opcionális)</label>
                <input id="from" name="from" type="text" class="input mono" value="{{ old('from') }}" placeholder="pl. 203.0.113.7 vagy 203.0.113.0/24" maxlength="100" spellcheck="false">
                @error('from') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">Üresen hagyva mindenhonnan érvényes.</span>
            </div>
            <div class="field field-wide">
                <label for="name">Szolgáltatás neve (opcionális)</label>
                <input id="name" name="name" type="text" class="input" value="{{ old('name') }}" placeholder="pl. Saját portál – üresen: automatikus név" maxlength="80">
                <span class="note">Ez jelenik meg a táblázat Szolgáltatás oszlopában; később a szerkesztő oldalon is átírható.</span>
                @error('name') <span class="error-text">{{ $message }}</span> @enderror
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Szabály hozzáadása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
        <details class="help-details">
            <summary>
                <svg class="ic"><use href="#i-alert"></use></svg>
                <span class="help-details-title">Limit, tiltás és gyakori portok</span>
                <svg class="ic help-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
            </summary>
            <div class="help-details-body">
                <p><strong>limit:</strong> ha egy IP túl sok kapcsolatot nyit, ideiglenesen letiltja (pl. SSH vagy webes bejelentkezés). <strong>deny:</strong> tiltás; az SSH portjára ({{ $sshPort }}) nem engedélyezett. A forrás megadásával a szabály csak arról az IP-címről vagy hálózatról érvényes.</p>
                <p><strong>Gyakori portok:</strong> 22 SSH · 21 FTP · 40110:40210 FTP passzív · 53 DNS · 80 HTTP · 443 HTTPS · 25/465/587 levelezés küldés/fogadás · 110/143/993/995 POP3/IMAP.</p>
            </div>
        </details>
    </form>
</x-sheet>
@endsection
