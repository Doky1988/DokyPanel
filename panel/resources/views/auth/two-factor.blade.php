@extends('layouts.guest')
@section('title', 'Kétfaktoros hitelesítés')

@section('content')
<div class="auth-card">
    <div class="auth-brand">
        <div class="brand-mark">@include('partials.logo-mark', ['id' => 'dp-logo-2fa'])</div>
        <div>
            <div class="brand-name">DokyPanel</div>
            <div class="brand-sub">Server Control</div>
        </div>
    </div>
    <h1 class="auth-title">Kétfaktoros hitelesítés</h1>
    <p class="auth-sub">Írd be a hitelesítő alkalmazásban megjelenő 6 jegyű kódot, vagy egy helyreállítási kódot (pl. ABCD-EFGH).</p>
    <p class="note mt-0">Sikeres kód után, ha az „emlékezz rám” be volt pipálva, ez az eszköz {{ config('dokypanel.trusted_device_days') }} napig megbízható marad.</p>

    @if ($errors->any())
        <div class="auth-error" role="alert">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('two-factor.verify') }}" data-submit-once>
        @csrf
        <div class="field">
            <label for="code">Hitelesítő kód</label>
            <input id="code" name="code" type="text" class="input code-input" inputmode="text" autocomplete="one-time-code" autofocus required maxlength="20" placeholder="000000">
        </div>
        <button type="submit" class="btn primary btn-block">Ellenőrzés</button>
    </form>
    <div class="auth-foot">
        <a class="link" href="{{ route('login') }}">Vissza a bejelentkezéshez</a>
    </div>
</div>
@endsection
