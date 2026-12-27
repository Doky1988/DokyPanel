@extends('layouts.app')
@section('title', 'FTP fiókok')
@section('subtitle', $users->count().' FTP fiók · ProFTPD · FTPS kötelező')

@section('content')
<div class="card table-card">
        <div class="toolbar">
            <div>
                <div class="card-title"><svg class="ic"><use href="#i-folder"></use></svg>FTP fiókok</div>
                <div class="card-sub">Virtuális felhasználók a weboldalak könyvtárába zárva (chroot), FTPS-sel</div>
            </div>
        </div>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr><th>Felhasználó</th><th>Weboldal</th><th>Státusz</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($users as $user)
                        <tr>
                            <td class="cell-main">
                                <div class="domain-cell">
                                    <span class="site-avatar sa-blue"><svg class="ic"><use href="#i-folder"></use></svg></span>
                                    <div>
                                        <div class="domain-name mono">{{ $user->username }}</div>
                                        <div class="domain-path">létrehozva: {{ $user->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</div>
                                    </div>
                                </div>
                            </td>
                            <td data-label="Weboldal">
                                <div class="cell-value">
                                    <div class="domain-name">{{ $user->site?->domain ?? '—' }}</div>
                                    <div class="domain-path">{!! str_replace('/', '/<wbr>', e($user->site?->home() ?? '')) !!}</div>
                                </div>
                            </td>
                            <td data-label="Státusz"><span class="badge {{ $user->active ? 'green' : 'amber' }}"><span class="dot"></span>{{ $user->active ? 'Aktív' : 'Letiltva' }}</span></td>
                            <td data-label="">
                                <div class="row-actions">
                                    <form method="POST" action="{{ route('ftp.update', $user) }}" class="inline-form">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="active" value="{{ $user->active ? '0' : '1' }}">
                                        <button class="icon-action" type="submit" title="{{ $user->active ? 'Letiltás' : 'Engedélyezés' }}" aria-label="{{ $user->active ? 'Letiltás' : 'Engedélyezés' }}"><svg class="ic"><use href="#i-{{ $user->active ? 'stop' : 'play' }}"></use></svg></button>
                                    </form>
                                    <form method="POST" action="{{ route('ftp.destroy', $user) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $user->username }} FTP fiókot?">
                                        @csrf
                                        @method('DELETE')
                                        <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4"><div class="note">Még nincs FTP fiók. Hozz létre egyet a jobb oldali űrlapon egy weboldalhoz.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="table-foot">
            <span>{{ $users->count() }} FTP fiók</span>
            <span>Kapcsolódás: FTPS (explicit AUTH TLS), port 21 · passzív portok: 40110–40210</span>
        </div>
    </div>

<div class="grid-half top">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">Új FTP fiók</div>
                <div class="card-sub">A fiók közvetlenül a kiválasztott weboldal <span class="mono">public/</span> mappájába van zárva (chroot)</div>
            </div>
            <span class="icon-chip teal"><svg class="ic"><use href="#i-folder"></use></svg></span>
        </div>
        <div class="card-body">
            @if ($sites->isEmpty())
                <div class="alert info"><svg class="ic"><use href="#i-alert"></use></svg><div>Előbb hozz létre egy weboldalt, hogy FTP fiókot adhass hozzá.</div></div>
            @else
                <form method="POST" action="{{ route('ftp.store') }}" data-submit-once autocomplete="off">
                    @csrf
                    <div class="field">
                        <label for="site_id">Weboldal</label>
                        <select id="site_id" name="site_id" class="input">
                            @foreach ($sites as $site)
                                <option value="{{ $site->id }}" @selected(old('site_id') == $site->id)>{{ $site->domain }}</option>
                            @endforeach
                        </select>
                        @error('site_id') <span class="error-text">{{ $message }}</span> @enderror
                    </div>
                    <div class="field">
                        <label for="username">FTP felhasználónév</label>
                        <input id="username" name="username" type="text" class="input mono" value="{{ old('username') }}" placeholder="felhasznalo" required maxlength="32" autocapitalize="off" spellcheck="false">
                        @error('username') <span class="error-text">{{ $message }}</span> @enderror
                        <span class="hint">3-32 karakter: kisbetű, szám, pont, alulvonás, kötőjel. A bejelentkezés csak ezzel a névvel történik (nem e-mail címmel).</span>
                    </div>
                    <div class="field">
                        <label for="password">Jelszó (opcionális)</label>
                        <input id="password" name="password" type="text" class="input mono" value="{{ old('password') }}" placeholder="Ha üresen hagyod, generálunk egyet" minlength="8" maxlength="64" autocomplete="new-password" spellcheck="false">
                        @error('password') <span class="error-text">{{ $message }}</span> @enderror
                        <span class="hint">Legalább 8 karakter. A jelszó csak létrehozáskor jelenik meg egyszer.</span>
                    </div>
                    <button type="submit" class="btn primary">FTP fiók létrehozása</button>
                </form>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">Kapcsolódás</div>
            <div class="card-sub">FTPS (explicit AUTH TLS) kötelező, titkosítatlan FTP nem engedélyezett</div>
        </div>
        <span class="icon-chip green"><svg class="ic"><use href="#i-lock"></use></svg></span>
    </div>
    <div class="card-body tight">
        <div class="kv"><span class="k">Szerver</span><span class="v mono">{{ config('dokypanel.server_hostname') }}</span></div>
        <div class="kv"><span class="k">Port</span><span class="v mono">21 (FTPS, AUTH TLS)</span></div>
        <div class="kv"><span class="k">Passzív portok</span><span class="v mono">40110–40210</span></div>
        <div class="kv"><span class="k">Titkosítás</span><span class="v">Kötelező (TLS 1.2 / 1.3)</span></div>
        <div class="kv"><span class="k">Tanúsítvány</span><span class="v">Let's Encrypt, automatikus megújítással</span></div>
        <div class="kv"><span class="k">Könyvtár</span><span class="v">az FTP fiók közvetlenül a weboldal <span class="mono">public/</span> mappájába lép be (<span class="mono">/var/www/&lt;domain&gt;/public</span>); a <span class="mono">logs/</span> mappa FTP-ről nem érhető el</span></div>
    </div>
</div>
</div>
@endsection
