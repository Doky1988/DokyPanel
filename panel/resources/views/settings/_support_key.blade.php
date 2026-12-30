@php
    use App\Support\SupportAccess;

    $support = is_array($support ?? null) ? $support : null;
    $mode = (string) ($support['mode'] ?? '');
    $remaining = SupportAccess::remainingSeconds($support);
@endphp
<div class="card support-key-card" data-support-key-card>
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-key"></use></svg>Egyszeri privát kulcs</div>
            <div class="card-sub">Másold át a támogatónak az alábbi csomagot. Az oldal elhagyása után többé nem jeleníthető meg.</div>
        </div>
        <span class="badge amber"><span class="dot"></span>Csak most látható</span>
    </div>
    <div class="card-body">
        <div class="support-key-summary">
            <span><strong>Mód:</strong> {{ SupportAccess::modeLabel($mode) }}</span>
            <span><strong>Lejár:</strong> {{ SupportAccess::formatDateTime($support['expires_at'] ?? null) }}</span>
            <span><strong>Hátralévő:</strong> <strong class="mono" data-support-countdown data-seconds="{{ $remaining }}">{{ SupportAccess::countdown($remaining) }}</strong></span>
        </div>

        @if ($mode === 'fix')
            <p class="note mt-0"><strong>Javítási mód:</strong> a <span class="mono">dokypanel-support</span> felhasználó ideiglenesen jelszó nélküli, teljes sudo hozzáféréssel rendelkezik. A munkamenet végén ez automatikusan törlődik.</p>
        @endif

        <div class="alert" role="alert">
            <svg class="ic"><use href="#i-alert"></use></svg>
            <div><strong>Fontos:</strong> a privát kulcs csak ezen a válaszon látható, nem kerül mentésre a szerveren. Ha elnavigálsz vagy frissítesz, új kulcsot kell generálni. Megszakítás vagy lejárat után a kulcs érvénytelen.</div>
        </div>

        <div class="support-package-head">
            <span class="label">Teljes csatlakozási csomag</span>
            <button type="button" class="btn primary" data-copy="support-package"><svg class="ic"><use href="#i-copy"></use></svg>Csomag másolása</button>
        </div>
        <pre class="support-package" id="support-package" tabindex="0">{{ $supportPackage }}</pre>
        <p class="note mt-2 mb-0">Mentsd el a kulcsot <span class="mono">dokypanel-support.key</span> néven, majd állítsd be a jogosultságot: <span class="mono">chmod 600 dokypanel-support.key</span>. A csomagban lévő gazdaqsort mentsd <span class="mono">dokypanel-support_known_hosts</span> néven ugyanabba a mappába: a megadott <span class="mono">ssh</span> parancs csak ezt a rögzített hostkulcsot fogadja el.</p>
        <div class="btn-row">
            <a class="btn" href="{{ route('settings.index', ['tab' => 'tamogatas']) }}"><svg class="ic"><use href="#i-sliders"></use></svg>Beállítások és állapot</a>
        </div>
    </div>
</div>
