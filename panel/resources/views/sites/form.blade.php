@extends('layouts.app')
@section('title', $site->domain)
@section('subtitle', 'Weboldal beállításai')

@section('content')
<div class="crumbs">
    <a href="{{ route('sites.index') }}">Weboldalak</a><span>›</span><span>{{ $site->domain }}</span>
</div>

<div class="grid-main top">
    <div class="stack">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Alapbeállítások</div>
                    <div class="card-sub">A domain nem módosítható; módosításhoz töröld és hozd létre újra az oldalt</div>
                </div>
                <span class="icon-chip teal"><svg class="ic"><use href="#i-globe"></use></svg></span>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('sites.update', $site) }}" data-submit-once>
                    @csrf
                    @method('PUT')
                    <div class="form-grid">
                        <div class="field">
                            <label for="domain">Domain</label>
                            <input id="domain" type="text" class="input" value="{{ $site->domain }}" disabled>
                            <span class="hint">Csak ASCII domainnév (nemzetközi domainnél a punycode alak). A domain A rekordjának erre a szerverre kell mutatnia @if ($serverIp) ({{ $serverIp }})@endif.</span>
                        </div>
                        <div class="field">
                            <label for="php_version">PHP verzió</label>
                            <select id="php_version" name="php_version" class="input">
                                <option value="8.4" @selected(old('php_version', $site->php_version) === '8.4')>PHP 8.4</option>
                                <option value="8.5" @selected(old('php_version', $site->php_version) === '8.5')>PHP 8.5</option>
                            </select>
                            @error('php_version') <span class="error-text">{{ $message }}</span> @enderror
                            <span class="hint">Minden weboldal külön PHP-FPM pool-ban, saját rendszerfelhasználóval fut.</span>
                        </div>
                    </div>
                    <div class="field">
                        <label for="aliases">Alias domainek (opcionális)</label>
                        <textarea id="aliases" name="aliases" class="input" rows="3" placeholder="www.pelda.hu&#10;pelda2.hu" spellcheck="false">{{ old('aliases', implode("\n", $site->aliases ?? [])) }}</textarea>
                        @error('aliases') <span class="error-text">{{ $message }}</span> @enderror
                        <span class="hint">Soronként vagy vesszővel elválasztva. Az aliasokra is külön A rekord szükséges a szerverre, ha HTTPS-t is szeretnél rájuk.</span>
                    </div>
                    <div class="field">
                        <label class="check"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $site->enabled))> Weboldal aktív (engedélyezve)</label>
                        <span class="hint">Letiltva a weboldal nem érhető el, de a fájlok, az adatbázisok és a beállítások megmaradnak.</span>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn primary">Változások mentése</button>
                        <a class="btn" href="{{ route('sites.index') }}">Mégse</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="card danger-zone">
            <div class="card-head">
                <div>
                    <div class="card-title"><svg class="ic"><use href="#i-alert"></use></svg>Weboldal törlése</div>
                    <div class="card-sub">Törli a vhostot, a PHP-FPM poolt, a rendszerfelhasználót, a könyvtárat ({{ $site->home() }}), az FTP fiókokat és a tanúsítványt.</div>
                </div>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('sites.destroy', $site) }}" data-confirm="Biztosan törlöd a(z) {{ $site->domain }} weboldalt? Ez nem visszavonható." data-submit-once>
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn danger">Weboldal törlése</button>
                </form>
            </div>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Rendszeradatok</div>
                    <div class="card-sub">A weboldal technikai részletei</div>
                </div>
                <span class="icon-chip blue"><svg class="ic"><use href="#i-server"></use></svg></span>
            </div>
            <div class="card-body tight">
                <div class="kv"><span class="k">Rendszerfelhasználó</span><span class="v mono">{{ $site->user }}</span></div>
                <div class="kv"><span class="k">Könyvtár</span><span class="v mono break">{{ $site->home() }}</span></div>
                <div class="kv"><span class="k">DocumentRoot</span><span class="v mono break">{{ $site->docroot() }}</span></div>
                <div class="kv"><span class="k">PHP-FPM socket</span><span class="v mono break">/run/php/dokypanel-site-{{ $site->id }}.sock</span></div>
                <div class="kv"><span class="k">Létrehozva</span><span class="v">{{ $site->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</span></div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title"><svg class="ic"><use href="#i-shield-check"></use></svg>HTTPS / Let’s Encrypt</div>
                    <div class="card-sub">{{ $site->ssl ? 'A tanúsítvány aktív, automatikusan megújul' : 'A weboldal jelenleg csak HTTP-n érhető el' }}</div>
                </div>
                <span class="badge {{ $site->ssl ? 'green' : 'gray' }}"><span class="dot"></span>{{ $site->ssl ? 'HTTPS aktív' : 'Nincs SSL' }}</span>
            </div>
            <div class="card-body">
                <p class="note mt-0">
                    A tanúsítvány igényléséhez a(z) <strong>{{ $site->domain }}</strong>@if (! empty($site->aliases)) és az aliasok ({{ implode(', ', $site->aliases) }})@endif A rekordjának erre a szerverre @if ($serverIp) ({{ $serverIp }})@endif kell mutatnia.
                    A kiállítás után a HTTP forgalom automatikusan HTTPS-re irányítódik.
                </p>
                <form method="POST" action="{{ route('sites.ssl', $site) }}" data-submit-once>
                    @csrf
                    <button type="submit" class="btn {{ $site->ssl ? '' : 'primary' }}">
                        <svg class="ic"><use href="#i-shield-check"></use></svg>{{ $site->ssl ? 'Tanúsítvány újragenerálása / ellenőrzése' : 'Let’s Encrypt SSL igénylése' }}
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
