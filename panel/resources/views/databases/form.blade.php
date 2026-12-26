@extends('layouts.app')
@section('title', 'Új adatbázis')
@section('subtitle', 'MariaDB adatbázis és felhasználó létrehozása')

@section('content')
<div class="crumbs">
    <a href="{{ route('databases.index') }}">Adatbázisok</a><span>›</span><span>Új adatbázis</span>
</div>

<div class="card" style="max-width:760px">
    <div class="card-head">
        <div>
            <div class="card-title">Adatbázis adatai</div>
            <div class="card-sub">A felhasználó teljes jogosultságot kap a saját adatbázisára (localhost)</div>
        </div>
        <span class="icon-chip violet"><svg class="ic"><use href="#i-database"></use></svg></span>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('databases.store') }}" data-submit-once autocomplete="off">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="name">Adatbázis neve</label>
                    <input id="name" name="name" type="text" class="input mono" value="{{ old('name') }}" placeholder="weboldal_db" required maxlength="32" autocapitalize="off" spellcheck="false" autofocus>
                    @error('name') <span class="error-text">{{ $message }}</span> @enderror
                    <span class="hint">Kisbetű, szám, alulvonás; 2-32 karakter, betűvel kezdődik.</span>
                </div>
                <div class="field">
                    <label for="username">Felhasználónév</label>
                    <input id="username" name="username" type="text" class="input mono" value="{{ old('username') }}" placeholder="weboldal_user" required maxlength="32" autocapitalize="off" spellcheck="false">
                    @error('username') <span class="error-text">{{ $message }}</span> @enderror
                    <span class="hint">Ugyanazok a szabályok, mint az adatbázis nevére.</span>
                </div>
            </div>
            <div class="field">
                <label for="password">Jelszó (opcionális)</label>
                <input id="password" name="password" type="text" class="input mono" value="{{ old('password') }}" placeholder="Ha üresen hagyod, generálunk egy erős jelszót" maxlength="64" autocomplete="new-password" spellcheck="false">
                @error('password') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">10-64 karakter; szóköz, idézőjel, pontosvessző, backslash és backtick nélkül. A jelszó csak létrehozáskor jelenik meg egyszer.</span>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn primary">Adatbázis létrehozása</button>
                <a class="btn" href="{{ route('databases.index') }}">Mégse</a>
            </div>
        </form>
    </div>
</div>
@endsection
