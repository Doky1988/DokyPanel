@extends('layouts.app')
@section('title', 'Adatbázisok')
@section('subtitle', $databases->count().' adatbázis · MariaDB 11.8 · phpMyAdmin 5.2.3')

@section('content')
@php
    $openNewDatabase = $errors->any()
        || old('name') !== null
        || old('username') !== null
        || old('password') !== null;
@endphp

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Adatbázisok</span><span class="icon-chip violet"><svg class="ic"><use href="#i-database"></use></svg></span></div>
        <div class="kpi-value">{{ $databases->count() }}</div>
        <div class="kpi-foot">utf8mb4 · InnoDB</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Felhasználók</span><span class="icon-chip blue"><svg class="ic"><use href="#i-user"></use></svg></span></div>
        <div class="kpi-value">{{ $databases->count() }}</div>
        <div class="kpi-foot">csak a saját adatbázisához fér hozzá</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Kezelés</span><span class="icon-chip teal"><svg class="ic"><use href="#i-sliders"></use></svg></span></div>
        <div class="kpi-value is-text">phpMyAdmin</div>
        <div class="kpi-foot">5.2.3 · egyszeri bejelentkezéssel a panelből</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Elérés</span><span class="icon-chip green"><svg class="ic"><use href="#i-lock"></use></svg></span></div>
        <div class="kpi-value is-text">local</div>
        <div class="kpi-foot">a MariaDB csak a szerverről érhető el</div>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-database"></use></svg>Adatbázisok</div>
            <div class="card-sub">Adatbázis + saját felhasználó, teljes jogosultsággal a saját adatbázisra</div>
        </div>
        <div class="grow"></div>
        <a class="btn" href="{{ route('phpmyadmin.sso') }}" target="_blank" rel="noopener"><svg class="ic"><use href="#i-external"></use></svg>phpMyAdmin megnyitása</a>
        <button type="button" class="btn primary" data-sheet-open="database-new" aria-haspopup="dialog" aria-controls="database-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új adatbázis
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Adatbázis</th><th>Felhasználó</th><th>Létrehozva</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($databases as $database)
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-violet"><svg class="ic"><use href="#i-database"></use></svg></span>
                                <div>
                                    <div class="domain-name mono">{{ $database->name }}</div>
                                    <div class="domain-path">utf8mb4_unicode_ci</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Felhasználó"><span class="badge gray mono">{{ $database->username }}</span></td>
                        <td data-label="Létrehozva">{{ $database->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</td>
                        <td data-label="">
                            <div class="row-actions">
                                <a class="icon-action" href="{{ route('databases.dump', $database) }}" title="SQL mentés letöltése" aria-label="SQL mentés letöltése"><svg class="ic"><use href="#i-archive"></use></svg></a>
                                <form method="POST" action="{{ route('databases.destroy', $database) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $database->name }} adatbázist és a hozzá tartozó felhasználót? Minden adat elvész, ez nem visszavonható.">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4"><div class="note">Még nincs adatbázis. Az „Új adatbázis” gombbal hozhatsz létre egyet; a phpMyAdminba a fenti gombbal, külön jelszó nélkül léphetsz be.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ $databases->count() }} adatbázis</span>
        <span>SQL mentés: mariadb-dump (routines, triggers, events)</span>
    </div>
</div>
<p class="note">A phpMyAdmin a panel alatt, a <span class="mono">/phpmyadmin</span> útvonalon érhető el, és csak bejelentkezett panel-adminisztrátorként nyitható meg (egyszeri bejelentkezéssel). A jelszavak titkosítva tárolódnak, és létrehozáskor egyszer jelennek meg.</p>

<x-sheet id="database-new" title="Új adatbázis" subtitle="MariaDB adatbázis és felhasználó létrehozása" icon="i-database" :open="$openNewDatabase">
    <form method="POST" action="{{ route('databases.store') }}" data-submit-once autocomplete="off">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="name">Adatbázis neve</label>
                <input id="name" name="name" type="text" class="input mono" value="{{ old('name') }}" placeholder="weboldal_db" required maxlength="32" autocapitalize="off" spellcheck="false" data-sheet-autofocus>
                @error('name') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">Kisbetű, szám, alulvonás; 2-32 karakter, betűvel kezdődik.</span>
            </div>
            <div class="field">
                <label for="username">Felhasználónév</label>
                <input id="username" name="username" type="text" class="input mono" value="{{ old('username') }}" placeholder="weboldal_user" required maxlength="32" autocapitalize="off" spellcheck="false">
                @error('username') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">Ugyanazok a szabályok, mint az adatbázis nevére.</span>
            </div>
            <div class="field field-wide">
                <label for="password">Jelszó (opcionális)</label>
                <input id="password" name="password" type="text" class="input mono" value="{{ old('password') }}" placeholder="Ha üresen hagyod, generálunk egy erős jelszót" maxlength="64" autocomplete="new-password" spellcheck="false">
                @error('password') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">10-64 karakter; szóköz, idézőjel, pontosvessző, backslash és backtick nélkül. A jelszó csak létrehozáskor jelenik meg egyszer.</span>
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Adatbázis létrehozása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
    </form>
</x-sheet>
@endsection
