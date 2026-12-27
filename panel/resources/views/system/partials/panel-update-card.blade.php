<div class="upd-app {{ ! empty($panel['update_available']) && empty($panel['running']) ? 'has-update' : '' }}" data-panel-update-card>
    <div class="upd-app-head">
        <div class="upd-app-name"><span class="upd-app-ic"><svg class="ic"><use href="#i-gear"></use></svg></span>DokyPanel</div>
        @if ($panelError)
            <span class="badge gray">Nem kérdezhető le</span>
        @elseif ($panel)
            @if (! empty($panel['running']))
                <span class="badge blue">Frissítés folyamatban…</span>
            @elseif (! empty($panel['update_available']))
                <span class="badge amber">Új verzió érhető el: v{{ $panel['latest'] }}</span>
            @elseif (! empty($panel['reachable']))
                <span class="badge green"><span class="dot"></span>Naprakész</span>
            @else
                <span class="badge gray">Nem ellenőrizhető</span>
            @endif
        @else
            <span class="badge gray">Nem elérhető</span>
        @endif
    </div>
    @if ($panelError)
        <p class="upd-app-error">A DokyPanel frissítési állapota nem kérdezhető le: {{ $panelError }}</p>
    @elseif ($panel)
        <div class="upd-versions">
            <div class="upd-ver">
                <span>Telepített verzió</span>
                <strong class="mono">v{{ ($panel['installed'] ?? '') !== '' ? $panel['installed'] : '—' }}</strong>
            </div>
            <div class="upd-ver">
                <span>Legújabb kiadás</span>
                @if (empty($panel['reachable']))
                    <strong class="upd-unreachable">nem ellenőrizhető</strong>
                @else
                    <strong class="mono">v{{ $panel['latest'] ?? '—' }}</strong>
                @endif
            </div>
        </div>
        <div class="upd-app-foot">
            @if (! empty($panel['update_available']) && empty($panel['running']))
                <form method="POST" action="{{ route('system.panel.update') }}" class="inline-form" data-submit-once data-confirm="Biztosan frissíted a DokyPanelt (v{{ $panel['installed'] ?? '?' }} → v{{ $panel['latest'] }})? A frissítés előtt fájl-, agent- és adatbázis-mentés készül; ha az ellenőrzés hibát jelez, a régi verzió automatikusan visszaáll.">
                    @csrf
                    <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>Panel frissítése (v{{ $panel['latest'] }})</button>
                </form>
            @endif
            <form method="POST" action="{{ route('system.update_check') }}" class="inline-form" data-async-panel-check>
                @csrf
                <button type="submit" class="btn"><svg class="ic"><use href="#i-refresh"></use></svg>Frissítés keresése</button>
            </form>
            <div class="alert upd-app-alert" data-panel-check-feedback role="status" hidden></div>
            @if (! empty($panel['state']['error']))
                <div class="alert error upd-app-alert" role="alert">
                    <svg class="ic"><use href="#i-alert"></use></svg>
                    <div><strong>A legutóbbi panel-frissítés sikertelen:</strong> {{ $panel['state']['error'] }}@if (! empty($panel['state']['rolled_back'])) · a korábbi verzió visszaállítva @endif</div>
                </div>
            @endif
            <details class="upd-details">
                <summary>Mi történik frissítéskor?</summary>
                <p>A DokyPanel a nyilvános GitHub kiadásokból (vX.Y.Z tagek) frissül. A frissítés előtt fájl-, agent- és adatbázis-mentés készül; hiba esetén automatikus visszaállítás történik. A szerver nem indul újra magától.</p>
            </details>
        </div>
    @else
        <p class="upd-app-error">A DokyPanel frissítési állapota nem érhető el.</p>
    @endif
</div>
