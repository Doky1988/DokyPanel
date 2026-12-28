@php
    use App\Support\SupportAccess;

    $details = SupportAccess::connectionDetails(is_array($support ?? null) ? $support : null);
@endphp
<div class="card support-key-card" data-support-key-card>
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-key"></use></svg>Egyszeri privát kulcs és csatlakozási csomag</div>
            <div class="card-sub">Ezt a blokkot másold át a támogatónak. Az oldal elhagyása után a privát kulcs többé nem jeleníthető meg.</div>
        </div>
        <span class="badge amber"><span class="dot"></span>Csak most látható</span>
    </div>
    <div class="card-body">
        <div class="alert" role="alert">
            <svg class="ic"><use href="#i-alert"></use></svg>
            <div><strong>Fontos:</strong> a privát kulcs csak ezen a válaszon látható, nem kerül mentésre a szerveren. Ha elnavigálsz vagy frissítesz, új kulcsot kell generálni. A munkamenet megszakítása vagy lejárata után a kulcs érvénytelen.</div>
        </div>

        <div class="support-meta">
            <div class="kv"><span class="k">Szerver</span><span class="v mono">{{ $details['host'] }}</span></div>
            @if ($details['panel_host'] !== '' && $details['panel_host'] !== $details['host'])
                <div class="kv"><span class="k">Panel címe</span><span class="v mono">{{ $details['panel_host'] }}</span></div>
            @endif
            <div class="kv"><span class="k">Port</span><span class="v mono">{{ $details['port'] }}</span></div>
            <div class="kv"><span class="k">Felhasználó</span><span class="v mono">{{ $details['user'] }}</span></div>
            <div class="kv"><span class="k">Mód</span><span class="v">{{ $details['mode_label'] }}</span></div>
            <div class="kv"><span class="k">Hostkulcs ujjlenyomat</span><span class="v mono break-any">{{ $details['host_key_fingerprint'] ?: '—' }}@if ($details['host_key_type']) <span class="muted">({{ $details['host_key_type'] }})</span>@endif</span></div>
            <div class="kv"><span class="k">Lejár</span><span class="v">{{ SupportAccess::formatDateTime($details['expires_at']) }}</span></div>
            <div class="kv"><span class="k">SSH-parancs</span><span class="v mono break-any">{{ $details['command'] }}</span></div>
        </div>

        <div class="support-package-head">
            <span class="label">Teljes csatlakozási csomag</span>
            <button type="button" class="btn sm" data-copy="support-package"><svg class="ic"><use href="#i-copy"></use></svg>Csomag másolása</button>
        </div>
        <pre class="support-package" id="support-package" tabindex="0">{{ $supportPackage }}</pre>
        <p class="note mt-2 mb-0">Mentsd el a kulcsot <span class="mono">dokypanel-support.key</span> néven, majd állítsd be a jogosultságot: <span class="mono">chmod 600 dokypanel-support.key</span>. A megadott <span class="mono">ssh</span> parancs csak a megfelelő ujjlenyomatú szerverhez csatlakozik.</p>
    </div>
</div>
