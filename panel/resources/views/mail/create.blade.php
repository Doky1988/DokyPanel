@extends('layouts.app')
@section('title', 'Új levelezési domain')
@section('subtitle', 'Levelezési domain és DKIM kulcs létrehozása')

@section('content')
<div class="crumbs">
    <a href="{{ route('mail.index') }}">Levelezés</a><span>›</span><span>Új levelezési domain</span>
</div>

<div class="card" style="max-width:820px">
    <div class="card-head">
        <div>
            <div class="card-title">Levelezési domain</div>
            <div class="card-sub">A domainhez DKIM kulcs (2048 bit) generálódik, és a panel összeállítja a szükséges DNS rekordokat</div>
        </div>
        <span class="icon-chip blue"><svg class="ic"><use href="#i-mail"></use></svg></span>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('mail.store') }}" data-submit-once autocomplete="off">
            @csrf
            <div class="field">
                <label for="domain">Domain</label>
                <input id="domain" name="domain" type="text" class="input" value="{{ old('domain') }}" placeholder="pelda.hu" required maxlength="253" autocapitalize="off" spellcheck="false" autofocus>
                @error('domain') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">A weboldal domainje és a levelezési domain lehet ugyanaz (pl. example.com). A domain MX rekordjának a <span class="mono">{{ $mailHost }}</span> hosztra kell mutatnia @if ($serverIp) (A rekord: {{ $serverIp }})@endif.</span>
            </div>
            @if ($sites->isNotEmpty())
                <div class="field">
                    <span class="label">Weboldalak a szerveren</span>
                    <span class="hint">Már létező weboldalak: {{ $sites->implode(', ') }}. Ha ezek egyikét használod, a domain már a szerverre mutat – csak az MX és a TXT rekordokat kell felvenni.</span>
                </div>
            @endif
            <div class="alert info" style="margin-bottom:16px">
                <svg class="ic"><use href="#i-alert"></use></svg>
                <div>
                    A létrehozás után a domain adatlapján látod a <strong>DNS ellenőrzést</strong> és a felvenni szükséges rekordokat (MX, SPF, DKIM, DMARC) a másolás gombbal.
                    Ha a domain a panel BIND zónáiban van, azokat a panel automatikusan be is írja; külső DNS-nél (pl. Hetzner) neked kell felvenned.
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn primary">Domain létrehozása</button>
                <a class="btn" href="{{ route('mail.index') }}">Mégse</a>
            </div>
        </form>
    </div>
</div>
@endsection
