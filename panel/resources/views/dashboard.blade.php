@extends('layouts.app')
@section('title', 'Áttekintés')
@section('subtitle', ($status['host']['hostname'] ?? gethostname()).' · '.($status['host']['os'] ?? 'DokyPanel'))

@php
    use App\Support\Format;

    $ringDash = function (float $pct): string {
        $c = 263.89;
        return number_format(max(0, min(100, $pct)) / 100 * $c, 1, '.', '');
    };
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
<div class="page-head">
    <div>
        <h2 class="hello">Jó napot, {{ auth()->user()->name }}!</h2>
        @if ($status)
            <p class="hello-sub">
                @if ($activeServices === $totalServices)
                    Minden szolgáltatás fut. A szerver {{ Format::duration((int) ($status['host']['uptime'] ?? 0)) }} üzemel megszakítás nélkül.
                @else
                    {{ $totalServices - $activeServices }} szolgáltatás nem fut. Nézd meg a Szolgáltatások oldalt.
                @endif
            </p>
        @else
            <p class="hello-sub">A szerver állapota jelenleg nem érhető el.</p>
        @endif
    </div>
    <div class="actions">
        <a class="btn" href="{{ route('module', 'levelezes') }}"><svg class="ic"><use href="#i-mail"></use></svg>Új postafiók</a>
        <a class="btn primary" href="{{ route('module', 'weboldalak') }}"><svg class="ic"><use href="#i-plus"></use></svg>Új weboldal</a>
    </div>
</div>

@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }} Ellenőrizd a <span class="mono">dokypanel-agent</span> szolgáltatást.</div>
    </div>
@endif

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Weboldalak</span><span class="icon-chip teal"><svg class="ic"><use href="#i-globe"></use></svg></span></div>
        <div class="kpi-value">{{ $kpi['sites'] }}</div>
        <div class="kpi-foot">Az M1 mérföldkőben érhető el</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Postafiókok</span><span class="icon-chip blue"><svg class="ic"><use href="#i-mail"></use></svg></span></div>
        <div class="kpi-value">{{ $kpi['mailboxes'] }}</div>
        <div class="kpi-foot">Az M2 mérföldkőben érhető el</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Adatbázisok</span><span class="icon-chip violet"><svg class="ic"><use href="#i-database"></use></svg></span></div>
        <div class="kpi-value">{{ $kpi['databases'] }}</div>
        <div class="kpi-foot">Az M1 mérföldkőben érhető el</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Tanúsítványok</span><span class="icon-chip amber"><svg class="ic"><use href="#i-shield-check"></use></svg></span></div>
        <div class="kpi-value">{{ $kpi['certs'] }}</div>
        @php $worst = $certs->first(); @endphp
        <div class="kpi-foot">
            @if ($worst)
                @if ($worst['days_left'] < 15)
                    <span class="trend-warn">Lejáró</span> · {{ $worst['name'] }}
                @else
                    Legkorábbi lejárat: {{ $worst['days_left'] }} nap
                @endif
            @else
                Let&rsquo;s Encrypt tanúsítványok
            @endif
        </div>
    </div>
</div>

<div class="grid-main">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">Rendszer terhelés</div>
                <div class="card-sub">{{ $status ? 'Élő állapot · '.date('H:i:s', strtotime($status['host']['time'] ?? 'now')) : 'Nincs adat' }}</div>
            </div>
            @if ($status)
                <span class="badge green"><span class="dot"></span>Stabil</span>
            @endif
        </div>
        <div class="card-body">
            @if ($status)
                <div class="metrics-row">
                    <div class="gauge">
                        <div class="ring">
                            <svg viewBox="0 0 104 104">
                                <circle cx="52" cy="52" r="42" fill="none" stroke="#eef2f7" stroke-width="9"></circle>
                                <circle cx="52" cy="52" r="42" fill="none" stroke="#14b8a6" stroke-width="9" stroke-linecap="round" stroke-dasharray="{{ $ringDash((float) $status['cpu_percent']) }} 263.9" transform="rotate(-90 52 52)"></circle>
                            </svg>
                            <div class="ring-val">{{ number_format((float) $status['cpu_percent'], 0) }}%</div>
                        </div>
                        <div class="gauge-label"><b>CPU</b><br>{{ $status['host']['cpus'] }} vCPU · {{ number_format((float) ($status['host']['load'][0] ?? 0), 1, ',', ' ') }} terhelés</div>
                    </div>
                    <div class="gauge">
                        <div class="ring">
                            <svg viewBox="0 0 104 104">
                                <circle cx="52" cy="52" r="42" fill="none" stroke="#eef2f7" stroke-width="9"></circle>
                                <circle cx="52" cy="52" r="42" fill="none" stroke="#3b82f6" stroke-width="9" stroke-linecap="round" stroke-dasharray="{{ $ringDash((float) $status['memory']['percent']) }} 263.9" transform="rotate(-90 52 52)"></circle>
                            </svg>
                            <div class="ring-val">{{ number_format((float) $status['memory']['percent'], 0) }}%</div>
                        </div>
                        <div class="gauge-label"><b>RAM</b><br>{{ Format::bytes($status['memory']['used']) }} / {{ Format::bytes($status['memory']['total']) }}</div>
                    </div>
                    <div class="gauge">
                        <div class="ring">
                            <svg viewBox="0 0 104 104">
                                <circle cx="52" cy="52" r="42" fill="none" stroke="#eef2f7" stroke-width="9"></circle>
                                <circle cx="52" cy="52" r="42" fill="none" stroke="#8b5cf6" stroke-width="9" stroke-linecap="round" stroke-dasharray="{{ $ringDash((float) $status['disk']['percent']) }} 263.9" transform="rotate(-90 52 52)"></circle>
                            </svg>
                            <div class="ring-val">{{ number_format((float) $status['disk']['percent'], 0) }}%</div>
                        </div>
                        <div class="gauge-label"><b>Lemez</b><br>{{ Format::bytes($status['disk']['used']) }} / {{ Format::bytes($status['disk']['total']) }}</div>
                    </div>
                    <div class="chart-wrap">
                        <div class="chart-head">
                            <span class="chart-title">Hálózati forgalom (24 óra)</span>
                            <div class="legend">
                                <span><i style="background:#0d9488"></i>Bejövő</span>
                                <span><i style="background:#99f6e4"></i>Kimenő</span>
                            </div>
                        </div>
                        @if ($chart['samples'] >= 2)
                            <svg viewBox="0 0 560 160" style="width:100%;height:auto;display:block" role="img" aria-label="Hálózati forgalom grafikon">
                                <defs>
                                    <linearGradient id="gA" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0" stop-color="#14b8a6" stop-opacity=".28"></stop>
                                        <stop offset="1" stop-color="#14b8a6" stop-opacity="0"></stop>
                                    </linearGradient>
                                </defs>
                                <path d="M0 30H560M0 70H560M0 110H560M0 150H560" stroke="#eef2f7" stroke-width="1"></path>
                                @if ($chart['rxArea'] !== '')
                                    <path d="{{ $chart['rxArea'] }}" fill="url(#gA)"></path>
                                @endif
                                <polyline points="{{ $chart['txLine'] }}" fill="none" stroke="#99f6e4" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"></polyline>
                                <polyline points="{{ $chart['rxLine'] }}" fill="none" stroke="#0d9488" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"></polyline>
                                @if ($chart['lastRx'])
                                    <circle cx="{{ $chart['lastRx'][0] }}" cy="{{ $chart['lastRx'][1] }}" r="4.5" fill="#0d9488" stroke="#fff" stroke-width="2.5"></circle>
                                @endif
                            </svg>
                            <div class="chart-x">
                                @foreach ($chart['labels'] as $label)
                                    <span>{{ $label }}</span>
                                @endforeach
                            </div>
                        @else
                            <div class="note" style="padding:18px 0">
                                A forgalmi adatgyűjtés elindult (5 percenkénti minta). Néhány minta után itt jelenik meg a 24 órás grafikon.
                            </div>
                        @endif
                    </div>
                </div>
            @else
                <div class="note">A rendszerállapot nem érhető el, amíg az agent nem válaszol.</div>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">Szolgáltatások</div>
                <div class="card-sub">{{ $activeServices }} / {{ $totalServices }} aktív</div>
            </div>
            <a class="link" href="{{ route('services.index') }}">Kezelés <svg class="ic" style="width:13px;height:13px"><use href="#i-arrow"></use></svg></a>
        </div>
        <div class="card-body" style="padding-top:8px">
            @forelse (($status['services'] ?? []) as $svc)
                <div class="svc">
                    <span class="svc-ic"><svg class="ic"><use href="#{{ $svcIcons[$svc['name']] ?? 'i-server' }}"></use></svg></span>
                    <div>
                        <div class="svc-name">{{ $svc['label'] }}</div>
                        <div class="svc-role">{{ $svc['role'] }}@if (! empty($svc['version'])) · {{ $svc['version'] }}@endif</div>
                    </div>
                    <span class="svc-status {{ $svc['active'] ? '' : 'down' }}">
                        <span class="status-dot {{ $svc['active'] ? '' : 'down' }}"></span>{{ $stateLabel($svc) }}
                    </span>
                </div>
            @empty
                <div class="note">Nincs elérhető szolgáltatáslista.</div>
            @endforelse
        </div>
    </div>
</div>

<div class="grid-main">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">Legutóbbi műveletek</div>
                <div class="card-sub">Automatikus napló</div>
            </div>
            <a class="link" href="{{ route('audit.index') }}">Összes napló</a>
        </div>
        <div class="card-body" style="padding-top:6px">
            @forelse ($activities as $log)
                <div class="activity">
                    <span class="act-ic icon-chip {{ Format::actionTone($log->action) }}"><svg class="ic"><use href="#{{ Format::actionIcon($log->action) }}"></use></svg></span>
                    <div>
                        <div class="act-text">{{ Format::actionLabel($log->action) }}@if ($log->subject) <span>{{ $log->subject }}</span>@endif</div>
                        <div class="act-time">{{ $log->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}@if ($log->details) · {{ $log->details }}@endif</div>
                    </div>
                </div>
            @empty
                <div class="note">Még nincs rögzített művelet. A bejelentkezések és a szolgáltatás-műveletek itt jelennek meg.</div>
            @endforelse
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">Tanúsítványok</div>
                <div class="card-sub">Let&rsquo;s Encrypt · automatikus megújítás</div>
            </div>
            <a class="link" href="{{ route('module', 'tanusitvanyok') }}">Kezelés <svg class="ic" style="width:13px;height:13px"><use href="#i-arrow"></use></svg></a>
        </div>
        <div class="card-body" style="padding-top:8px">
            @forelse ($certs as $cert)
                <div class="cert">
                    <div class="cert-top">
                        <span>{{ $cert['name'] }}</span>
                        <span class="cert-days {{ $cert['days_left'] < 15 ? 'warn' : '' }}">{{ $cert['days_left'] }} nap{{ $cert['days_left'] < 15 ? ' · figyelem' : '' }}</span>
                    </div>
                    <div class="bar {{ $cert['days_left'] < 15 ? 'warn' : '' }}"><span style="width:{{ max(3, min(100, (int) round($cert['days_left'] / 90 * 100))) }}%"></span></div>
                </div>
            @empty
                <div class="note">Még nincs regisztrált tanúsítvány.</div>
            @endforelse
        </div>
    </div>
</div>
@endsection
