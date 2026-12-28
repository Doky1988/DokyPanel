@extends('layouts.app')
@section('title', 'Weboldalak')
@section('subtitle', $sites->count().' weboldal · '.$sites->where('enabled', true)->count().' aktív')

@php
    use App\Support\Format;
    $palette = ['sa-teal', 'sa-blue', 'sa-violet', 'sa-amber'];
@endphp

@section('content')
@php
    $openNewSite = $errors->any()
        || old('domain') !== null
        || old('php_version') !== null
        || old('aliases') !== null
        || old('ssl') !== null;
@endphp

@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@endif
@if (! empty($syncWarning))
    <div class="alert" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>HTTPS állapot szinkronizálása:</strong> {{ $syncWarning }}</div>
    </div>
@endif

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Összes weboldal</span><span class="icon-chip teal"><svg class="ic"><use href="#i-globe"></use></svg></span></div>
        <div class="kpi-value">{{ $sites->count() }}</div>
        <div class="kpi-foot">{{ $sites->where('enabled', true)->count() }} aktív · {{ $sites->where('enabled', false)->count() }} letiltva</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Alias domainek</span><span class="icon-chip blue"><svg class="ic"><use href="#i-dns"></use></svg></span></div>
        <div class="kpi-value">{{ $sites->sum(fn ($s) => count($s->aliases ?? [])) }}</div>
        <div class="kpi-foot">weboldalakhoz rendelt további domainek</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Elérhető PHP verziók</span><span class="icon-chip violet"><svg class="ic"><use href="#i-zap"></use></svg></span></div>
        <div class="kpi-value">2</div>
        <div class="kpi-foot">PHP 8.4 és PHP 8.5 (saját FPM pool oldalanként)</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">HTTPS-sel védett oldalak</span><span class="icon-chip amber"><svg class="ic"><use href="#i-shield-check"></use></svg></span></div>
        <div class="kpi-value">{{ $sites->where('ssl', true)->count() }}</div>
        <div class="kpi-foot">Let’s Encrypt tanúsítvánnyal</div>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-globe"></use></svg>Weboldalak</div>
            <div class="card-sub">Minden weboldal saját rendszerfelhasználóval, PHP-FPM pool-lal és Apache virtuális hoszttal fut</div>
        </div>
        <div class="grow"></div>
        <button type="button" class="btn primary" data-sheet-open="site-new" aria-haspopup="dialog" aria-controls="site-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új weboldal
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Domain</th><th>PHP</th><th>Tanúsítvány</th><th>Státusz</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($sites as $site)
                    @php $cert = $certMap->get($site->domain); @endphp
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar {{ $palette[$site->id % 4] }}">{{ mb_strtoupper(mb_substr($site->domain, 0, 1)) }}</span>
                                <div>
                                    <div class="domain-name">{{ $site->domain }} @if (! $site->enabled) <span class="badge gray">letiltva</span> @endif</div>
                                    <div class="domain-path">{{ $site->docroot() }}@if (! empty($site->aliases)) · alias: {{ implode(', ', $site->aliases) }}@endif</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="PHP"><span class="badge {{ $site->php_version === '8.5' ? 'violet' : 'gray' }}">PHP {{ $site->php_version }}</span></td>
                        <td data-label="Tanúsítvány">
                            @if ($site->ssl && $cert)
                                <span class="badge {{ $cert['days_left'] < 15 ? 'amber' : 'green' }}"><svg class="ic"><use href="#i-lock"></use></svg>Let’s Encrypt · {{ $cert['days_left'] }} nap</span>
                            @elseif ($site->ssl)
                                <span class="badge green"><svg class="ic"><use href="#i-lock"></use></svg>Let’s Encrypt</span>
                            @else
                                <span class="badge gray">Nincs (HTTP)</span>
                            @endif
                        </td>
                        <td data-label="Státusz">
                            <span class="badge {{ $site->enabled ? 'green' : 'amber' }}"><span class="dot"></span>{{ $site->enabled ? 'Aktív' : 'Letiltva' }}</span>
                        </td>
                        <td data-label="">
                            <div class="row-actions">
                                @if ($site->enabled)
                                    <a class="icon-action" href="http{{ $site->ssl ? 's' : '' }}://{{ $site->domain }}/" target="_blank" rel="noopener" title="Weboldal megnyitása" aria-label="Weboldal megnyitása"><svg class="ic"><use href="#i-external"></use></svg></a>
                                @endif
                                @if ($site->enabled && ! $site->ssl)
                                    <form method="POST" action="{{ route('sites.ssl', $site) }}" class="inline-form">
                                        @csrf
                                        <button class="icon-action" type="submit" title="Let's Encrypt SSL igénylése" aria-label="SSL igénylése"><svg class="ic"><use href="#i-shield-check"></use></svg></button>
                                    </form>
                                @endif
                                <a class="icon-action" href="{{ route('sites.edit', $site) }}" title="Szerkesztés" aria-label="Szerkesztés"><svg class="ic"><use href="#i-gear"></use></svg></a>
                                <form method="POST" action="{{ route('sites.destroy', $site) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $site->domain }} weboldalt, a hozzá tartozó felhasználót, könyvtárat, FTP fiókokat és tanúsítványt? Ez nem visszavonható.">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            <div class="note">Még nincs weboldal. Hozd létre az elsőt az „Új weboldal” gombbal: a DNS A rekordnak a szerverre kell mutatnia, hogy a Let’s Encrypt tanúsítvány elkészülhessen.</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ $sites->count() }} weboldal</span>
        <span>PHP-FPM · saját user · Let’s Encrypt</span>
    </div>
</div>

<x-sheet id="site-new" title="Új weboldal" subtitle="Weboldal létrehozása saját PHP-FPM pool-lal és rendszerfelhasználóval" icon="i-globe" :open="$openNewSite">
    <form method="POST" action="{{ route('sites.store') }}" data-submit-once autocomplete="off">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="domain">Domain</label>
                <input id="domain" name="domain" type="text" class="input" value="{{ old('domain') }}" placeholder="pelda.hu" required maxlength="253" autocapitalize="off" spellcheck="false" data-sheet-autofocus>
                @error('domain') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">Csak ASCII domainnév (nemzetközi domainnél a punycode alak). A domain A rekordjának erre a szerverre kell mutatnia @if ($serverIp) ({{ $serverIp }})@endif.</span>
            </div>
            <div class="field">
                <label for="php_version">PHP verzió</label>
                <select id="php_version" name="php_version" class="input">
                    <option value="8.4" @selected(old('php_version', '8.4') === '8.4')>PHP 8.4</option>
                    <option value="8.5" @selected(old('php_version') === '8.5')>PHP 8.5</option>
                </select>
                @error('php_version') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">Minden weboldal külön PHP-FPM pool-ban, saját rendszerfelhasználóval fut.</span>
            </div>
            <div class="field field-wide">
                <label for="aliases">Alias domainek (opcionális)</label>
                <textarea id="aliases" name="aliases" class="input" rows="3" placeholder="www.pelda.hu&#10;pelda2.hu" spellcheck="false">{{ old('aliases') }}</textarea>
                @error('aliases') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">Soronként vagy vesszővel elválasztva. Az aliasokra is külön A rekord szükséges a szerverre, ha HTTPS-t is szeretnél rájuk.</span>
            </div>
        </div>
        <div class="field">
            <label class="check"><input type="checkbox" name="ssl" value="1" @checked(old('ssl'))> Let’s Encrypt tanúsítvány igénylése most</label>
            <span class="hint">Csak akkor indul, ha a domain (és az aliasok) A rekordja már erre a szerverre mutat. Ha a DNS még nem áll készen, az oldal HTTP-n jön létre, és később a szerkesztőben igényelhető az SSL.</span>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Weboldal létrehozása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
    </form>
</x-sheet>
@endsection
