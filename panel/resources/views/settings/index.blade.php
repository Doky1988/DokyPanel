@extends('layouts.app')
@section('title', 'Beállítások')
@section('subtitle', 'Fiók, biztonság és rendszerinformáció')

@section('content')
@if ($newRecoveryCodes)
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title"><svg class="ic"><use href="#i-key"></use></svg>Helyreállítási kódok</div>
                <div class="card-sub">Minden kód csak egyszer használható. Most jegyezd fel őket – később már nem jelennek meg újra.</div>
            </div>
        </div>
        <div class="card-body">
            <div class="recovery">
                @foreach ($newRecoveryCodes as $code)
                    <code>{{ $code }}</code>
                @endforeach
            </div>
            <p class="note">Ha elveszíted a hitelesítő eszközt, ezekkel a kódokkal tudsz bejelentkezni. Minden kód csak egyszer használható.</p>
        </div>
    </div>
@endif

@php
    use App\Support\SupportAccess;
    $supportFingerprint = $supportFingerprint ?? SupportAccess::fingerprint($support ?? null);
    $trustedDevices = $trustedDevices ?? collect();
    $currentTrustedDeviceId = $currentTrustedDeviceId ?? null;
    $tabLabels = [
        'fiok' => 'Fiók',
        'biztonsag' => 'Biztonság',
        'alkalmazas' => 'Alkalmazás',
        'rendszer' => 'Rendszer',
        'tamogatas' => 'Támogatás',
    ];
    $activeTab = $activeTab ?? 'fiok';
    if (! array_key_exists($activeTab, $tabLabels)) {
        $activeTab = 'fiok';
    }
    if ($errors->getBag('email_form')->any() || $errors->getBag('password_form')->any()) {
        $activeTab = 'fiok';
    } elseif ($setup
        || $errors->getBag('totp_init')->any()
        || $errors->getBag('totp_enable')->any()
        || $errors->getBag('totp_disable')->any()
        || $errors->getBag('totp_recovery')->any()) {
        $activeTab = 'biztonsag';
    } elseif ($errors->getBag('support_start')->any()) {
        $activeTab = 'tamogatas';
    } elseif ($newRecoveryCodes) {
        $activeTab = 'biztonsag';
    }
@endphp

<nav class="settings-tabs" aria-label="Beállítások szekciói">
    @foreach ($tabLabels as $tabKey => $tabLabel)
        <a class="settings-tab {{ $activeTab === $tabKey ? 'active' : '' }}"
           data-settings-tab="{{ $tabKey }}"
           href="{{ route('settings.index', ['tab' => $tabKey]) }}"
           @if ($activeTab === $tabKey) aria-current="page" @endif>{{ $tabLabel }}</a>
    @endforeach
</nav>

<section id="settings-fiok" class="settings-panel" data-settings-panel="fiok" @if ($activeTab !== 'fiok') hidden @endif>
    <div class="settings-grid">
        <div class="stack">
            <div class="card">
                <div class="card-head">
                    <div>
                        <div class="card-title">Fiók adatai</div>
                        <div class="card-sub">Az egyetlen adminisztrátori fiók</div>
                    </div>
                    <span class="icon-chip teal"><svg class="ic"><use href="#i-user"></use></svg></span>
                </div>
                <div class="card-body tight">
                    <div class="kv"><span class="k">Név</span><span class="v">{{ $user->name }}</span></div>
                    <div class="kv"><span class="k">E-mail cím</span><span class="v">{{ $user->email }}</span></div>
                    <div class="kv"><span class="k">Utolsó belépés</span><span class="v">{{ $user->last_login_at ? $user->last_login_at->timezone('Europe/Budapest')->format('Y. m. d. H:i:s') : '—' }}</span></div>
                    <div class="kv"><span class="k">Utolsó belépés IP-je</span><span class="v mono">{{ $user->last_login_ip ?: '—' }}</span></div>
                </div>
            </div>

            <details class="card fold-card" @if ($errors->getBag('email_form')->any()) open @endif>
                <summary>
                    <div class="fold-main">
                        <div class="card-title">Belépési e-mail cím módosítása</div>
                        <div class="card-sub">Ezzel az e-mail címmel jelentkezel be a panelre; később értesítési címként is használjuk</div>
                    </div>
                    <div class="fold-side">
                        <span class="icon-chip teal"><svg class="ic"><use href="#i-mail"></use></svg></span>
                        <svg class="ic fold-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
                    </div>
                </summary>
                <div class="card-body">
                    <form method="POST" action="{{ route('settings.email') }}" data-submit-once autocomplete="off">
                        @csrf
                        <input type="hidden" name="tab" value="fiok">
                        <div class="form-grid">
                            <div class="field">
                                <label for="new_email">Új e-mail cím</label>
                                <input id="new_email" name="email" type="email" class="input" value="{{ old('email', $user->email) }}" autocomplete="username" required maxlength="190">
                                @error('email', 'email_form') <span class="error-text">{{ $message }}</span> @enderror
                            </div>
                            <div class="field">
                                <label for="email_current_password">Jelenlegi jelszó</label>
                                <input id="email_current_password" name="current_password" type="password" class="input" autocomplete="current-password" required>
                                @error('current_password', 'email_form') <span class="error-text">{{ $message }}</span> @enderror
                            </div>
                        </div>
                        <button type="submit" class="btn primary">E-mail cím módosítása</button>
                    </form>
                </div>
            </details>

            <details class="card fold-card" @if ($errors->getBag('password_form')->any()) open @endif>
                <summary>
                    <div class="fold-main">
                        <div class="card-title">Jelszó megváltoztatása</div>
                        <div class="card-sub">Legalább 12 karakter, kis- és nagybetű, szám</div>
                    </div>
                    <div class="fold-side">
                        <span class="icon-chip blue"><svg class="ic"><use href="#i-key"></use></svg></span>
                        <svg class="ic fold-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
                    </div>
                </summary>
                <div class="card-body">
                    <form method="POST" action="{{ route('settings.password') }}" data-submit-once autocomplete="off">
                        @csrf
                        <input type="hidden" name="tab" value="fiok">
                        <div class="field">
                            <label for="current_password">Jelenlegi jelszó</label>
                            <input id="current_password" name="current_password" type="password" class="input" autocomplete="current-password" required>
                            @error('current_password', 'password_form') <span class="error-text">{{ $message }}</span> @enderror
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="password">Új jelszó</label>
                                <input id="password" name="password" type="password" class="input" autocomplete="new-password" required minlength="12">
                                @error('password', 'password_form') <span class="error-text">{{ $message }}</span> @enderror
                            </div>
                            <div class="field">
                                <label for="password_confirmation">Új jelszó újra</label>
                                <input id="password_confirmation" name="password_confirmation" type="password" class="input" autocomplete="new-password" required minlength="12">
                            </div>
                        </div>
                        <button type="submit" class="btn primary">Jelszó megváltoztatása</button>
                    </form>
                </div>
            </details>
        </div>

        <div class="stack">
            <div class="card">
                <div class="card-head">
                    <div>
                        <div class="card-title">Munkamenet</div>
                        <div class="card-sub">Biztonságos kilépés</div>
                    </div>
                    <span class="icon-chip rose"><svg class="ic"><use href="#i-logout"></use></svg></span>
                </div>
                <div class="card-body">
                    <p class="note mt-0">Ha nem a saját gépeden dolgozol, jelentkezz ki a munkamenet végén.</p>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="btn">Kijelentkezés</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

<section id="settings-biztonsag" class="settings-panel" data-settings-panel="biztonsag" @if ($activeTab !== 'biztonsag') hidden @endif>
    <div class="{{ $user->hasTwoFactor() ? 'settings-grid' : '' }}">
        <div class="stack">
            <div class="card">
                <div class="card-head">
                    <div>
                        <div class="card-title"><svg class="ic"><use href="#i-lock"></use></svg>Kétfaktoros hitelesítés (2FA)</div>
                        <div class="card-sub">Hitelesítő alkalmazás (TOTP), pl. Google Authenticator, Aegis, Bitwarden</div>
                    </div>
                    <span class="badge {{ $user->hasTwoFactor() ? 'green' : 'gray' }}"><span class="dot"></span>{{ $user->hasTwoFactor() ? 'Bekapcsolva' : 'Kikapcsolva' }}</span>
                </div>
                <div class="card-body">
                    @if ($setup)
                        <div class="form-grid lg">
                            <div>
                                <p class="note mt-0">1. Olvasd be a QR-kódot a hitelesítő alkalmazásba, vagy add meg kézzel a titkot.</p>
                                <div class="qr-box">{!! $setup['qr'] !!}</div>
                                <div class="secret mt-2">
                                    <span id="totp-secret">{{ $setup['secret'] }}</span>
                                    <button type="button" class="icon-action" data-copy="totp-secret" title="Titok másolása" aria-label="Titok másolása"><svg class="ic"><use href="#i-copy"></use></svg></button>
                                </div>
                            </div>
                            <div>
                                <p class="note mt-0">2. Írd be az alkalmazásban megjelenő 6 jegyű kódot a bekapcsoláshoz.</p>
                                <form method="POST" action="{{ route('settings.totp.enable') }}" data-submit-once>
                                    @csrf
                                    <input type="hidden" name="tab" value="biztonsag">
                                    <div class="field">
                                        <label for="code">Hitelesítő kód</label>
                                        <input id="code" name="code" type="text" class="input code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required placeholder="000000">
                                        @error('code', 'totp_enable') <span class="error-text">{{ $message }}</span> @enderror
                                    </div>
                                    <div class="actions">
                                        <button type="submit" class="btn primary">2FA bekapcsolása</button>
                                    </div>
                                </form>
                                <form method="POST" action="{{ route('settings.totp.cancel') }}" class="mt-2">
                                    @csrf
                                    <input type="hidden" name="tab" value="biztonsag">
                                    <button type="submit" class="btn sm">Mégse</button>
                                </form>
                            </div>
                        </div>
                    @elseif ($user->hasTwoFactor())
                        <p class="note mt-0">A kétfaktoros hitelesítés aktív. Bejelentkezéskor a jelszó után egy 6 jegyű kódot is kérünk. Szükség esetén új helyreállítási kódokat generálhatsz, vagy kikapcsolhatod a 2FA-t.</p>
                        <div class="divider"></div>
                        <details class="settings-disclosure" @if ($errors->getBag('totp_recovery')->any()) open @endif>
                            <summary>Helyreállítási kódok újragenerálása</summary>
                            <div class="settings-disclosure-body">
                                <form method="POST" action="{{ route('settings.totp.recovery') }}" data-submit-once>
                                    @csrf
                                    <input type="hidden" name="tab" value="biztonsag">
                                    <div class="field">
                                        <label for="rc_current_password">Jelenlegi jelszó</label>
                                        <input id="rc_current_password" name="current_password" type="password" class="input" autocomplete="current-password" required>
                                        @error('current_password', 'totp_recovery') <span class="error-text">{{ $message }}</span> @enderror
                                    </div>
                                    <button type="submit" class="btn primary">Új helyreállítási kódok</button>
                                </form>
                            </div>
                        </details>
                        <details class="settings-disclosure" @if ($errors->getBag('totp_disable')->any()) open @endif>
                            <summary>2FA kikapcsolása</summary>
                            <div class="settings-disclosure-body">
                                <form method="POST" action="{{ route('settings.totp.disable') }}" data-submit-once data-confirm="Biztosan kikapcsolod a kétfaktoros hitelesítést?">
                                    @csrf
                                    <input type="hidden" name="tab" value="biztonsag">
                                    <div class="field">
                                        <label for="d_current_password">Jelenlegi jelszó</label>
                                        <input id="d_current_password" name="current_password" type="password" class="input" autocomplete="current-password" required>
                                        @error('current_password', 'totp_disable') <span class="error-text">{{ $message }}</span> @enderror
                                    </div>
                                    <button type="submit" class="btn danger-solid">2FA kikapcsolása</button>
                                </form>
                            </div>
                        </details>
                    @else
                        <p class="note mt-0">Erősen ajánlott bekapcsolni: a jelszó mellett egy hitelesítő alkalmazás által generált kódot is kérünk bejelentkezéskor.</p>
                        <form method="POST" action="{{ route('settings.totp.init') }}" data-submit-once>
                            @csrf
                            <input type="hidden" name="tab" value="biztonsag">
                            <div class="field">
                                <label for="t_current_password">Jelenlegi jelszó</label>
                                <input id="t_current_password" name="current_password" type="password" class="input" autocomplete="current-password" required>
                                @error('current_password', 'totp_init') <span class="error-text">{{ $message }}</span> @enderror
                            </div>
                            <button type="submit" class="btn primary">2FA bekapcsolása</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>

        @if ($user->hasTwoFactor())
            <div class="stack">
                <div class="card">
                    <div class="card-head">
                        <div>
                            <div class="card-title"><svg class="ic"><use href="#i-shield-check"></use></svg>Megbízható eszközök</div>
                            <div class="card-sub">A 2FA kód {{ config('dokypanel.trusted_device_days') }} napig nem kérhető újra ezeken az eszközökön</div>
                        </div>
                        <span class="badge {{ $trustedDevices->isNotEmpty() ? 'green' : 'gray' }}"><span class="dot"></span>{{ $trustedDevices->count() }} aktív</span>
                    </div>
                    <div class="card-body">
                        <p class="note mt-0">Csak a saját eszközeidet hagyd itt. Ha egy eszköz elveszik, itt azonnal visszavonható.</p>
                        <div class="support-connections">
                            @forelse ($trustedDevices as $device)
                                <div class="support-connection">
                                    <div>
                                        <div class="support-connection-ip">
                                            {{ $device->browserLabel() }}
                                            @if ((int) $device->id === (int) $currentTrustedDeviceId)
                                                <span class="badge green"><span class="dot"></span>Ez az eszköz</span>
                                            @endif
                                        </div>
                                        <div class="note">
                                            Létrehozva: {{ $device->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}
                                            · Utolsó használat: {{ $device->last_used_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') ?? '—' }}
                                            · Lejár: {{ $device->expires_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}
                                        </div>
                                    </div>
                                    <form method="POST" action="{{ route('settings.trusted_devices.revoke', $device) }}" data-submit-once data-confirm="Biztosan visszavonod ezt a megbízható eszközt?">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="tab" value="biztonsag">
                                        <button type="submit" class="btn sm danger">Visszavonás</button>
                                    </form>
                                </div>
                            @empty
                                <p class="note mt-1 mb-0">Jelenleg nincs megbízható eszköz.</p>
                            @endforelse
                        </div>
                        @if ($trustedDevices->isNotEmpty())
                            <form method="POST" action="{{ route('settings.trusted_devices.revoke_all') }}" class="mt-2" data-submit-once data-confirm="Biztosan visszavonod az összes megbízható eszközt?">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="tab" value="biztonsag">
                                <button type="submit" class="btn sm danger">Összes visszavonása</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>
</section>

<section id="settings-alkalmazas" class="settings-panel" data-settings-panel="alkalmazas" @if ($activeTab !== 'alkalmazas') hidden @endif>
    <div class="cap-md">
        <div class="card pwa-card" id="pwa-card">
            <div class="card-head">
                <div>
                    <div class="card-title">Mobilalkalmazás</div>
                    <div class="card-sub">Telepítés telefonra vagy asztali gépre</div>
                </div>
                <span class="icon-chip teal"><svg class="ic"><use href="#i-install"></use></svg></span>
            </div>
            <div class="card-body">
                <div class="pwa-status">
                    <span class="badge gray" data-pwa-badge><span class="dot"></span><span data-pwa-badge-text>Böngésző</span></span>
                    <p class="pwa-status-text" data-pwa-status>Telepíthető alkalmazásként (PWA). Ha a böngésző felkínálja, itt megjelenik a telepítés gomb.</p>
                </div>
                <div class="btn-row pwa-install-row" data-pwa-install hidden>
                    <button type="button" class="btn primary" data-pwa-install-button><svg class="ic"><use href="#i-install"></use></svg>Alkalmazás telepítése</button>
                </div>
                <details class="pwa-details" data-pwa-ios hidden>
                    <summary>Telepítés iPhone / iPad készülékre</summary>
                    <p>Nyisd meg Safariban, érintsd meg a <strong>Megosztás</strong> gombot (négyzet felfelé nyíllal), majd válaszd a <strong>Főképernyőhöz adás</strong> pontot.</p>
                </details>
                <details class="pwa-details">
                    <summary>Névjegy és offline működés</summary>
                    <p>Névjegy: <span class="mono">{{ config('dokypanel.panel_host') }}</span> · internetkapcsolat nélkül csak egy „Nincs kapcsolat” képernyő jelenik meg, a panel adatai nem tárolódnak az eszközön.</p>
                </details>
            </div>
        </div>
    </div>
</section>

<section id="settings-rendszer" class="settings-panel" data-settings-panel="rendszer" @if ($activeTab !== 'rendszer') hidden @endif>
    <div class="cap-md">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Rendszer</div>
                    <div class="card-sub">DokyPanel környezet</div>
                </div>
                <span class="icon-chip green"><svg class="ic"><use href="#i-server"></use></svg></span>
            </div>
            <div class="card-body tight">
                <div class="kv"><span class="k">DokyPanel verzió</span><span class="v">{{ config('dokypanel.version') }}</span></div>
                <div class="kv"><span class="k">Panel címe</span><span class="v mono">{{ config('dokypanel.panel_host') }}</span></div>
                <div class="kv"><span class="k">PHP verzió</span><span class="v">{{ PHP_VERSION }}</span></div>
                <div class="kv">
                    <span class="k">Laravel</span>
                    <span class="v">
                        {{ $laravelInstalled }}
                        @if ($laravelError || ! is_array($laravelInfo) || empty($laravelInfo['reachable']))
                            <span class="badge gray" title="{{ $laravelError ?? (is_array($laravelInfo) ? ($laravelInfo['error'] ?? '') : '') }}">Nem ellenőrizhető</span>
                        @elseif ($laravelUpdate)
                            <span class="badge amber">Új verzió érhető el: v{{ $laravelInfo['latest'] }}</span>
                        @else
                            <span class="badge green"><span class="dot"></span>Naprakész</span>
                        @endif
                    </span>
                </div>
                @if ($laravelUpdate)
                    <div class="kv"><span class="k">Legújabb Laravel</span><span class="v mono">v{{ $laravelInfo['latest'] }}@if (! empty($laravelInfo['date'])) ({{ $laravelInfo['date'] }})@endif</span></div>
                @endif
                <div class="kv"><span class="k">Agent állapota</span><span class="v">{{ ($topbar['agent_ok'] ?? false) ? 'Elérhető' : 'Nem érhető el' }}</span></div>
                <div class="kv"><span class="k">Környezet</span><span class="v">{{ app()->environment() }}</span></div>
                @if ($laravelUpdate)
                    <p class="note mt-2 mb-0">A Laravel a következő DokyPanel kiadással frissül.</p>
                @endif
            </div>
        </div>
    </div>
</section>

<section id="settings-tamogatas" class="settings-panel" data-settings-panel="tamogatas" @if ($activeTab !== 'tamogatas') hidden @endif>
    <div class="support-card-slot" data-support-card-slot data-support-fingerprint="{{ $supportFingerprint }}" data-support-active="{{ ! empty($support['active']) ? '1' : '0' }}">
        @include('settings._support_card', ['support' => $support ?? null, 'supportError' => $supportError ?? null])
    </div>
</section>
@endsection
