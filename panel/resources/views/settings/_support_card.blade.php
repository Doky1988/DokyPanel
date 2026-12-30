@php
    use App\Support\SupportAccess;

    $support = is_array($support ?? null) ? $support : null;
    $supportError = $supportError ?? null;
    $active = ! empty($support['active']);
    $connected = ! empty($support['connected']);
    $mode = (string) ($support['mode'] ?? '');
    $remaining = $active ? SupportAccess::remainingSeconds($support) : 0;
    $connections = is_array($support['connections'] ?? null) ? $support['connections'] : [];
    $selectedMode = (string) old('mode', 'diagnostics');
    $selectedDuration = (string) old('duration_hours', '1');
    $details = SupportAccess::connectionDetails($support);
@endphp
<div class="card support-card {{ $active ? ($connected ? 'support-card-live' : 'support-card-open') : '' }}" id="tamogatas" data-support-card>
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-key"></use></svg>Támogatási hozzáférés</div>
            <div class="card-sub">Ideiglenes, egyszeri kulcsú SSH-hozzáférés hibakereséshez és javításhoz. Alapból ki van kapcsolva, és bármikor azonnal megszakítható.</div>
        </div>
        @if ($active)
            @if ($connected)
                <span class="badge red"><span class="dot"></span>Aktív kapcsolat</span>
            @else
                <span class="badge amber"><span class="dot"></span>Nyitva – nincs kapcsolat</span>
            @endif
        @else
            <span class="badge gray">Kikapcsolva</span>
        @endif
    </div>
    <div class="card-body">
        @if ($supportError)
            <div class="alert error" role="alert">
                <svg class="ic"><use href="#i-alert"></use></svg>
                <div><strong>A támogatási állapot nem kérdezhető le.</strong> {{ $supportError }}</div>
            </div>
        @endif

        @if ($active)
            <div class="alert {{ $connected ? 'error' : '' }}" role="status">
                <svg class="ic"><use href="#i-shield"></use></svg>
                <div>
                    @if ($connected)
                        <strong>Aktív támogatási kapcsolat van bejelentkezve.</strong>
                    @else
                        <strong>A támogatási hozzáférés nyitva van, de jelenleg nincs bejelentkezve senki.</strong>
                    @endif
                    Hátralévő idő: <strong class="mono" data-support-countdown data-seconds="{{ $remaining }}">{{ SupportAccess::countdown($remaining) }}</strong>
                </div>
            </div>

            <p class="support-active-meta">
                <span><strong>Mód:</strong> {{ SupportAccess::modeLabel($mode) }}</span>
                <span><strong>Lejár:</strong> {{ SupportAccess::formatDateTime($details['expires_at']) }}</span>
            </p>

            @if (! empty($support['cleanup_error']))
                <div class="alert error" role="alert">
                    <svg class="ic"><use href="#i-alert"></use></svg>
                    <div><strong>A támogatási hozzáférés lezárása nem fejeződött be.</strong> Az agent újrapróbálja; ha nem szűnik meg, próbáld újra a megszakítást. Részlet: {{ $support['cleanup_error'] }}</div>
                </div>
            @endif

            @if ($mode === 'fix')
                <p class="note mt-1"><strong>Javítási mód:</strong> a <span class="mono">dokypanel-support</span> felhasználó ideiglenesen jelszó nélküli, teljes sudo hozzáféréssel rendelkezik. A munkamenet végén ez automatikusan törlődik.</p>
            @endif

            <div class="support-connections">
                <div class="support-section-title"><svg class="ic"><use href="#i-terminal"></use></svg>Bejelentkezett kapcsolatok</div>
                @forelse ($connections as $connection)
                    @php
                        $connectionState = (string) ($connection['state'] ?? '');
                        $connectionStateLabel = match ($connectionState) {
                            'active' => 'aktív',
                            'online' => 'csatlakozva',
                            '' => 'kapcsolat',
                            default => $connectionState,
                        };
                    @endphp
                    <div class="support-connection">
                        <div>
                            <div class="support-connection-ip mono">{{ ($connection['remote_host'] ?? '') !== '' ? $connection['remote_host'] : 'helyi kapcsolat' }}</div>
                            <div class="note">Belépés: {{ SupportAccess::formatDateTime($connection['login_at'] ?? null) }}@if (! empty($connection['tty'])) · terminál: <span class="mono">{{ $connection['tty'] }}</span>@endif</div>
                        </div>
                        <span class="badge {{ $connectionState === 'active' ? 'red' : 'amber' }}"><span class="dot"></span>{{ $connectionStateLabel }}</span>
                    </div>
                @empty
                    <p class="note mt-1 mb-0">Jelenleg nincs aktív SSH-kapcsolat. Amint valaki belép a támogatási felhasználóval, itt néhány másodpercen belül megjelenik a forrás IP-je és a belépés ideje.</p>
                @endforelse
            </div>

            <div class="divider"></div>
            <form method="POST" action="{{ route('settings.support.stop') }}" class="support-stop-form">
                @csrf
                <input type="hidden" name="tab" value="tamogatas">
                <button type="submit" class="btn danger"><svg class="ic"><use href="#i-stop"></use></svg>Támogatás megszakítása</button>
                <span class="note">Azonnali visszavonás, jelszó nélkül.</span>
            </form>

            <details class="support-details">
                <summary>Kapcsolat részletei</summary>
                <div class="support-meta">
                    <div class="kv"><span class="k">Felhasználó</span><span class="v mono">{{ $details['user'] }}</span></div>
                    <div class="kv"><span class="k">Szerver és port</span><span class="v mono">{{ $details['host'] }}:{{ $details['port'] }}</span></div>
                    <div class="kv"><span class="k">Hostkulcs ujjlenyomat</span><span class="v mono break-any">{{ $details['host_key_fingerprint'] ?: '—' }}@if ($details['host_key_type']) <span class="muted">({{ $details['host_key_type'] }})</span>@endif</span></div>
                    <div class="kv"><span class="k">Indítva</span><span class="v">{{ SupportAccess::formatDateTime($details['started_at']) }}</span></div>
                </div>
                <p class="note mt-2 mb-0">Az azonnali megszakítás törli a kulcsot, a sudo-engedélyt és a napló-ACL-okat, majd kilépteti az aktív kapcsolatokat. Meghosszabbítás csak új munkamenet indításával lehetséges.</p>
            </details>
        @else
            <div class="alert info" role="status">
                <svg class="ic"><use href="#i-lock"></use></svg>
                <div><strong>A támogatási hozzáférés ki van kapcsolva.</strong> Nincs érvényes kulcs, sudo-engedély vagy aktív kapcsolat. Új munkamenetet az alábbi űrlapon indíthatsz.</div>
            </div>

            @if (! empty($support['last_ended']) && is_array($support['last_ended']))
                @php
                    $lastEnded = $support['last_ended'];
                    $endedLabel = match ((string) ($lastEnded['reason'] ?? '')) {
                        'expired' => 'lejárt',
                        'startup' => 'automatikusan lezárva (agent újraindult)',
                        default => 'megszakítva',
                    };
                @endphp
                <p class="note mt-2">Legutóbbi támogatási munkamenet: {{ SupportAccess::modeLabel($lastEnded['mode'] ?? null) }} · {{ $endedLabel }} · {{ SupportAccess::formatDateTime($lastEnded['ended_at'] ?? null) }}</p>
            @endif

            <form method="POST" action="{{ route('settings.support.start') }}" autocomplete="off" data-submit-once data-support-start-form>
                @csrf
                <input type="hidden" name="tab" value="tamogatas">
                <div class="field">
                    <span class="label">Mód</span>
                    <div class="support-options">
                        <label class="support-option">
                            <input type="radio" name="mode" value="diagnostics" @checked($selectedMode === 'diagnostics') data-support-mode>
                            <span>
                                <strong>Csak diagnosztika</strong>
                                <small>Olvashatod a naplókat és a rendszerállapotot (adm, systemd-journal csoport és ideiglenes olvasási ACL-ok). Nincs sudo, nem lehet módosítani.</small>
                            </span>
                        </label>
                        <label class="support-option support-option-fix">
                            <input type="radio" name="mode" value="fix" @checked($selectedMode === 'fix') data-support-mode>
                            <span>
                                <strong>Javítás + sudo</strong>
                                <small>Teljes, ideiglenes sudo hozzáférés a javításhoz. Csak indokolt esetben, rövid időre használd.</small>
                            </span>
                        </label>
                    </div>
                    @error('mode', 'support_start') <span class="error-text">{{ $message }}</span> @enderror
                </div>

                <div class="field support-fix-confirm" data-support-fix-confirm @if ($selectedMode !== 'fix') hidden @endif>
                    <label class="check">
                        <input type="checkbox" name="confirm_fix" value="1" @checked(old('confirm_fix')) data-support-fix-checkbox>
                        <span>Megértem, hogy a javítási mód ideiglenes, korlátlan sudo hozzáférést ad a támogatási felhasználónak a szerveren.</span>
                    </label>
                    @error('confirm_fix', 'support_start') <span class="error-text">{{ $message }}</span> @enderror
                </div>

                <div class="field">
                    <span class="label">Időtartam</span>
                    <div class="support-durations">
                        @foreach (SupportAccess::DURATIONS as $hours)
                            <label class="support-duration">
                                <input type="radio" name="duration_hours" value="{{ $hours }}" @checked($selectedDuration === (string) $hours)>
                                <span>{{ $hours }} óra</span>
                            </label>
                        @endforeach
                    </div>
                    @error('duration_hours', 'support_start') <span class="error-text">{{ $message }}</span> @enderror
                    <span class="hint">A munkamenet legfeljebb 12 óráig tart, és a lejárat után automatikusan megszűnik.</span>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="support_current_password">Jelenlegi jelszó</label>
                        <input id="support_current_password" name="current_password" type="password" class="input" autocomplete="current-password" required>
                        @error('current_password', 'support_start') <span class="error-text">{{ $message }}</span> @enderror
                        <span class="hint">Az indításhoz a jelenlegi panel-jelszavad megerősítése szükséges.</span>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn primary"><svg class="ic"><use href="#i-key"></use></svg>Hozzáférés indítása</button>
                </div>
                <p class="note mt-2 mb-0">Az agent egyszeri Ed25519 kulcspárt generál. A privát kulcs csak az indítás utáni oldalon, egyszer jelenik meg; nem kerül adatbázisba, naplóba vagy fájlba. A kulcs mellett a teljes SSH-parancsot és a szerver hostkulcs-ujjlenyomatát is megkapod.</p>
            </form>
        @endif
    </div>
</div>
