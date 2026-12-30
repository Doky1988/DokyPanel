@php
    use App\Support\SupportAccess;

    $support = is_array($support ?? null) ? $support : [];
    $connected = ! empty($support['connected']);
    $connections = is_array($support['connections'] ?? null) ? $support['connections'] : [];
    $first = $connections[0] ?? null;
    $remaining = SupportAccess::remainingSeconds($support);
    $modeLabel = SupportAccess::modeLabel($support['mode'] ?? null);
@endphp
<div class="support-banner {{ $connected ? 'live' : 'open' }}" role="alert" data-support-banner>
    <svg class="ic"><use href="#i-shield"></use></svg>
    <div class="support-banner-text">
        @if ($connected)
            <strong>Aktív támogatási kapcsolat</strong>
            <span>{{ $support['user'] ?? 'dokypanel-support' }} · {{ ($first['remote_host'] ?? '') !== '' ? $first['remote_host'] : 'helyi kapcsolat' }} · belépés {{ SupportAccess::formatTime($first['login_at'] ?? null) }}</span>
        @else
            <strong>Támogatási hozzáférés nyitva</strong>
            <span>{{ $modeLabel }} · nincs aktív kapcsolat</span>
        @endif
        <span>· hátralévő idő: <strong class="mono" data-support-countdown data-seconds="{{ $remaining }}">{{ SupportAccess::countdown($remaining) }}</strong></span>
    </div>
    <div class="support-banner-actions">
        <a class="btn sm" href="{{ route('settings.index', ['tab' => 'tamogatas']) }}">Részletek</a>
        <form method="POST" action="{{ route('settings.support.stop') }}">
            @csrf
            <input type="hidden" name="tab" value="tamogatas">
            <button type="submit" class="btn sm danger"><svg class="ic"><use href="#i-stop"></use></svg>Megszakítás</button>
        </form>
    </div>
</div>
