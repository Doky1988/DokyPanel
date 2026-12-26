@extends('layouts.app')
@section('title', 'Új DNS zóna')
@section('subtitle', 'BIND zóna létrehozása')

@section('content')
<div class="crumbs">
    <a href="{{ route('dns.index') }}">DNS zónák</a><span>›</span><span>Új zóna</span>
</div>

<div class="card" style="max-width:760px">
    <div class="card-head">
        <div>
            <div class="card-title">Új zóna</div>
            <div class="card-sub">A zóna a szerver BIND-jében jön létre, alap rekordokkal</div>
        </div>
        <span class="icon-chip teal"><svg class="ic"><use href="#i-dns"></use></svg></span>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('dns.store') }}" data-submit-once autocomplete="off">
            @csrf
            <div class="field">
                <label for="domain">Domain</label>
                <input id="domain" name="domain" type="text" class="input" value="{{ old('domain') }}" placeholder="pelda.hu" required maxlength="253" autocapitalize="off" spellcheck="false" autofocus>
                @error('domain') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">A létrehozott alap rekordok: ns1 és ns2 (A), @ NS ns1/ns2, @ A és www A a szerver IP-jével, mail A, valamint @ MX 10 mail.domain.</span>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn primary">Zóna létrehozása</button>
                <a class="btn" href="{{ route('dns.index') }}">Mégse</a>
            </div>
        </form>
    </div>
</div>
@endsection
