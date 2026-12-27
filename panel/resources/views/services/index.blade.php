@extends('layouts.app')
@section('title', 'Szolgáltatások')
@section('subtitle', 'Rendszerszolgáltatások kezelése (systemd)')

@php
    $svcIcons = [
        'apache2' => 'i-globe', 'named' => 'i-dns', 'mariadb' => 'i-database', 'proftpd' => 'i-folder',
        'postfix' => 'i-mail', 'dovecot' => 'i-archive', 'rspamd' => 'i-shield', 'clamav-daemon' => 'i-shield-check',
        'redis-server' => 'i-zap',
    ];
    $stateLabel = fn (array $s) => $s['active'] ? 'Aktív' : match ($s['state'] ?? '') {
        'inactive' => 'Leállítva', 'failed' => 'Hiba', 'not-found' => 'Nincs telepítve', 'activating' => 'Indul', default => 'Ismeretlen',
    };
@endphp

@section('content')
@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@endif

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-server"></use></svg>Szolgáltatások</div>
            <div class="card-sub">Indítás, leállítás, újraindítás és konfiguráció-újratöltés</div>
        </div>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Szolgáltatás</th><th>Verzió</th><th>Állapot</th><th>Induláskor</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($services as $svc)
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-teal"><svg class="ic"><use href="#{{ $svcIcons[$svc['name']] ?? 'i-server' }}"></use></svg></span>
                                <div>
                                    <div class="domain-name">{{ $svc['label'] }}</div>
                                    <div class="domain-path">{{ $svc['name'] }} · {{ $svc['role'] }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Verzió"><span class="badge gray">{{ $svc['version'] ?: '—' }}</span></td>
                        <td data-label="Állapot">
                            <span class="badge {{ $svc['active'] ? 'green' : (($svc['state'] ?? '') === 'failed' ? 'red' : 'amber') }}">
                                <span class="dot"></span>{{ $stateLabel($svc) }}
                            </span>
                        </td>
                        <td data-label="Induláskor">
                            @if (($svc['enabled'] ?? '') === 'enabled')
                                <span class="badge green">Engedélyezve</span>
                            @elseif (($svc['enabled'] ?? '') === 'disabled')
                                <span class="badge gray">Letiltva</span>
                            @else
                                <span class="badge gray">{{ $svc['enabled'] ?: '—' }}</span>
                            @endif
                        </td>
                        <td data-label="">
                            <div class="svc-row-actions">
                                @if (! $svc['active'] && ($svc['state'] ?? '') !== 'not-found')
                                    <form method="POST" action="{{ route('services.action', [$svc['name'], 'start']) }}" class="inline-form">
                                        @csrf
                                        <button class="btn sm" type="submit" title="Indítás"><svg class="ic"><use href="#i-play"></use></svg>Indítás</button>
                                    </form>
                                @endif
                                @if ($svc['active'])
                                    <form method="POST" action="{{ route('services.action', [$svc['name'], 'restart']) }}" class="inline-form" data-confirm="Biztosan újraindítod a(z) {{ $svc['label'] }} szolgáltatást?">
                                        @csrf
                                        <button class="btn sm" type="submit" title="Újraindítás"><svg class="ic"><use href="#i-reload"></use></svg>Újraindítás</button>
                                    </form>
                                    <form method="POST" action="{{ route('services.action', [$svc['name'], 'reload']) }}" class="inline-form">
                                        @csrf
                                        <button class="btn sm" type="submit" title="Konfiguráció újratöltése"><svg class="ic"><use href="#i-refresh"></use></svg>Újratöltés</button>
                                    </form>
                                    <form method="POST" action="{{ route('services.action', [$svc['name'], 'stop']) }}" class="inline-form" data-confirm="Biztosan leállítod a(z) {{ $svc['label'] }} szolgáltatást?">
                                        @csrf
                                        <button class="btn sm danger" type="submit" title="Leállítás"><svg class="ic"><use href="#i-stop"></use></svg>Leállítás</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="muted">Nincs megjeleníthető szolgáltatás.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
<p class="note">A műveletek a DokyPanel agenten keresztül, root jogosultsággal futnak, és naplóba kerülnek.</p>
@endsection
