@extends('layouts.guest')
@section('title', 'Bejelentkezés')

@section('content')
<div class="auth-card">
    <div class="auth-brand">
        <div class="brand-mark">@include('partials.logo-mark', ['id' => 'dp-logo-auth'])</div>
        <div>
            <div class="brand-name">DokyPanel</div>
            <div class="brand-sub">Server Control</div>
        </div>
    </div>
    <h1 class="auth-title">Bejelentkezés</h1>
    <p class="auth-sub">Jelentkezz be a szerver kezelőfelületére.</p>

    @if ($errors->any())
        <div class="auth-error" role="alert">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('login.attempt') }}" data-submit-once>
        @csrf
        <div class="field">
            <label for="email">E-mail cím</label>
            <input id="email" name="email" type="email" class="input" value="{{ old('email') }}" autocomplete="username" autofocus required maxlength="190">
        </div>
        <div class="field">
            <label for="password">Jelszó</label>
            <input id="password" name="password" type="password" class="input" autocomplete="current-password" required maxlength="200">
        </div>
        <div class="field">
            <label class="check"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Maradjak bejelentkezve ezen az eszközön</label>
            <div class="hint">2FA esetén ezen az eszközön {{ config('dokypanel.trusted_device_days') }} napig nem kérünk kódot.</div>
        </div>
        <button type="submit" class="btn primary btn-block">Bejelentkezés</button>
    </form>
    <div class="auth-foot">
        DokyPanel v{{ config('dokypanel.version') }} · {{ config('dokypanel.panel_host') }}<br>
        Csak jogosult felhasználók számára.
    </div>
</div>
@endsection
