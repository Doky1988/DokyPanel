@extends('layouts.app')
@section('title', 'Naplók')
@section('subtitle', 'Rendszernaplók · '.($sources[$source] ?? $source))

@section('content')
@include('partials.log-tabs')

@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@endif

<div class="card table-card">
    <div class="toolbar">
        <form method="GET" action="{{ route('logs.system') }}" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
            <div class="field" style="margin-bottom:0">
                <label for="forras">Napló</label>
                <select id="forras" name="forras" class="input" style="min-width:240px">
                    @foreach ($sources as $key => $label)
                        <option value="{{ $key }}" @selected($source === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field" style="margin-bottom:0">
                <label for="sor">Utolsó sorok</label>
                <select id="sor" name="sor" class="input" style="width:110px">
                    @foreach ([50, 100, 200, 300, 500] as $n)
                        <option value="{{ $n }}" @selected($lines === $n)>{{ $n }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn primary"><svg class="ic"><use href="#i-refresh"></use></svg>Betöltés</button>
        </form>
        <div class="grow"></div>
        <span class="badge gray">{{ $sources[$source] ?? $source }}</span>
        @if ($time)
            <span class="badge green">Frissítve: {{ \Illuminate\Support\Carbon::parse($time)->timezone('Europe/Budapest')->format('H:i:s') }}</span>
        @endif
    </div>
    <pre class="log-pre" aria-label="Napló tartalma">{{ $content !== '' ? $content : 'A napló üres, vagy még nem készült bejegyzés.' }}</pre>
    <div class="table-foot">
        <span>Utolsó {{ $lines }} sor</span>
        <span>A napló csak olvasható, a panel nem módosítja a naplófájlokat</span>
    </div>
</div>
<p class="note">A rendszernaplók a szolgáltatások saját naplóiból (fájl vagy systemd journal) származnak, és csak bejelentkezett adminisztrátor látja őket. A saját műveleteid (bejelentkezés, szolgáltatás- és beállításmódosítások) a „Műveletek naplója” fülön találhatók.</p>
@endsection
