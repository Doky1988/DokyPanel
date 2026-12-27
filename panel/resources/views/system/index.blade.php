@extends('layouts.app')
@section('title', 'Rendszerállapot')
@section('subtitle', 'Biztonsági átvizsgálás és üzemeltetési állapot')

@php
    use App\Support\Format;
    $services = $status['services'] ?? [];
    $activeCount = count(array_filter($services, fn ($s) => ! empty($s['active'])));
    $updates = $check['updates'] ?? ['total' => 0, 'security' => 0, 'list' => []];
    $ssh = $check['ssh'] ?? [];
    $fw = $check['firewall'] ?? ['enabled' => false, 'rules' => 0];
    $f2b = $check['fail2ban'] ?? ['jails' => [], 'banned' => 0];
    $bk = $check['backups'] ?? ['count' => 0, 'last' => null];
    $lastBackup = $bk['last'] ? \Illuminate\Support\Carbon::parse($bk['last']) : null;
    $backupAge = $lastBackup ? (int) round($lastBackup->diffInHours(now())) : null;
    $installedAt = null;
    if (! empty($check['installed_at'])) {
        try {
            $installedAt = \Illuminate\Support\Carbon::parse($check['installed_at']);
        } catch (\Throwable) {
            $installedAt = null;
        }
    }
    $installAgeHours = $installedAt ? max(0, (now()->timestamp - $installedAt->timestamp) / 3600) : null;
    $backupPending = $backupAge === null && $installAgeHours !== null && $installAgeHours < 36;
    $backupStale = $backupAge === null ? ! $backupPending : $backupAge > 36;
    $reboot = ! empty($check['reboot_required']);
    $nextCert = collect($certs)->sortBy('days_left')->first();
    $rootLogin = $ssh['permitrootlogin'] ?? null;
    $pwAuth = $ssh['passwordauthentication'] ?? null;
@endphp

@section('content')
@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@else
@php
    $jobDetails = is_array($job['details'] ?? null) ? $job['details'] : [];
    $jobHealth = is_array($jobDetails['health'] ?? null) ? $jobDetails['health'] : [];
    $jobKindLabel = match ($job['kind'] ?? '') {
        'phpmyadmin' => 'phpMyAdmin frissítés',
        'roundcube' => 'Roundcube frissítés',
        'panel' => 'DokyPanel panel frissítése',
        default => 'Csomagfrissítés',
    };
@endphp
@if ($job)
    @if (! empty($job['running']))
        <div class="alert info" role="status" data-job-poll="{{ route('system.updates.status') }}">
            <svg class="ic"><use href="#i-refresh"></use></svg>
            <div>
                <strong>{{ $jobKindLabel }} folyamatban…</strong>
                <span data-job-elapsed>Az oldal automatikusan frissül, amikor elkészült.</span>
                (kezdve: {{ \Illuminate\Support\Carbon::parse($job['started'])->timezone('Europe/Budapest')->format('H:i:s') }})
            </div>
        </div>
    @elseif (! empty($job['ok']))
        @if (($job['kind'] ?? '') === 'phpmyadmin')
            <div class="alert success" role="status">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A phpMyAdmin frissítése elkészült.</strong>
                    {{ $jobDetails['previous'] ?? '?' }} → {{ $jobDetails['installed'] ?? '?' }}@if (! empty($jobDetails['backup'])) · mentés: <span class="mono">{{ basename((string) $jobDetails['backup']) }}</span>@endif
                    · <a class="link" href="{{ route('phpmyadmin.sso') }}" target="_blank" rel="noopener">phpMyAdmin megnyitása</a>
                </div>
            </div>
        @elseif (($job['kind'] ?? '') === 'roundcube')
            <div class="alert success" role="status">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A Roundcube frissítése elkészült.</strong>
                    {{ $jobDetails['previous'] ?? '?' }} → {{ $jobDetails['installed'] ?? '?' }}@if (! empty($jobDetails['backup'])) · mentés: <span class="mono">{{ basename((string) $jobDetails['backup']) }}</span>@endif @if (! empty($jobDetails['db_backup'])) · adatbázis-mentés: <span class="mono">{{ basename((string) $jobDetails['db_backup']) }}</span>@endif
                </div>
            </div>
        @elseif (($job['kind'] ?? '') === 'panel')
            <div class="alert success" role="status">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A DokyPanel panel frissítése elkészült.</strong>
                    v{{ $jobDetails['previous'] ?? '?' }} → v{{ $jobDetails['installed'] ?? '?' }}@if (! empty($jobDetails['backup'])) · mentés: <span class="mono">{{ basename((string) $jobDetails['backup']) }}</span>@endif
                </div>
            </div>
        @elseif (! empty($jobHealth['ok']))
            <div class="alert success" role="status">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A frissítés elkészült.</strong>
                    {{ (int) ($jobDetails['upgraded_count'] ?? 0) }} csomag frissítve @if (! empty($jobDetails['added_count'])) · {{ (int) $jobDetails['added_count'] }} új csomag @endif · az ellenőrzés rendben ({{ (int) ($jobHealth['services_active'] ?? 0) }}/{{ (int) ($jobHealth['services_total'] ?? 0) }} szolgáltatás aktív).
                    @if (! empty($jobDetails['upgraded']))
                        <details class="restore">
                            <summary>Frissített csomagok ({{ count($jobDetails['upgraded']) }})</summary>
                            <div class="check-list mt-1">
                                @foreach (array_slice($jobDetails['upgraded'], 0, 60) as $u)
                                    <div class="mono text-sm break">{{ $u }}</div>
                                @endforeach
                            </div>
                        </details>
                    @endif
                </div>
            </div>
        @else
            <div class="alert" role="alert">
                <svg class="ic"><use href="#i-alert"></use></svg>
                <div>
                    <strong>A frissítés lefutott, de az ellenőrzés problémát talált:</strong>
                    {{ implode('; ', array_map('strval', (array) ($jobHealth['problems'] ?? []))) }}.
                    Nézd meg a Szolgáltatások oldalt és a rendszernaplókat; ha kell, állítsd vissza a frissítés előtti biztonsági mentést a Biztonsági mentés oldalon.
                </div>
            </div>
        @endif
    @else
        <div class="alert error" role="alert">
            <svg class="ic"><use href="#i-alert"></use></svg>
            <div>
                <strong>{{ $jobKindLabel }} – hiba:</strong> {{ $job['error'] ?? 'ismeretlen hiba' }}
                @if (! empty($jobDetails['output_tail']))
                    <div class="mono text-sm mt-1 break">{{ $jobDetails['output_tail'] }}</div>
                @endif
            </div>
        </div>
    @endif
@endif
<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Szolgáltatások</span><span class="icon-chip {{ $activeCount === count($services) ? 'green' : 'amber' }}"><svg class="ic"><use href="#i-server"></use></svg></span></div>
        <div class="kpi-value">{{ $activeCount }} / {{ count($services) }}</div>
        <div class="kpi-foot">{{ $activeCount === count($services) ? 'minden szolgáltatás fut' : count($services) - $activeCount.' szolgáltatás nem fut' }}</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Frissítések</span><span class="icon-chip {{ ($updates['security'] ?? 0) > 0 ? 'amber' : 'blue' }}"><svg class="ic"><use href="#i-refresh"></use></svg></span></div>
        <div class="kpi-value">{{ $updates['total'] ?? 0 }}</div>
        <div class="kpi-foot">{{ $updates['security'] ?? 0 }} biztonsági frissítés</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Újraindítás</span><span class="icon-chip {{ $reboot ? 'rose' : 'green' }}"><svg class="ic"><use href="#i-zap"></use></svg></span></div>
        <div class="kpi-value is-text">{{ $reboot ? 'Szükséges' : 'Nem szükséges' }}</div>
        <div class="kpi-foot">{{ $reboot ? 'kernel vagy rendszerfrissítés után' : 'a rendszer naprakész' }}</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Utolsó mentés</span><span class="icon-chip {{ $backupStale ? 'amber' : ($backupPending ? 'blue' : 'green') }}"><svg class="ic"><use href="#i-archive"></use></svg></span></div>
        <div class="kpi-value is-text">{{ $lastBackup ? $lastBackup->timezone('Europe/Budapest')->format('Y. m. d. H:i') : 'Nincs' }}</div>
        <div class="kpi-foot">{{ $backupAge === null ? ($backupPending ? 'első mentés még hátravan' : 'még nem készült mentés') : Format::ago($lastBackup) }}</div>
    </div>
</div>

<div class="grid-main top">
    <div class="stack">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Biztonsági átvizsgálás</div>
                    <div class="card-sub">Gyors ellenőrzőlista a legfontosabb kockázatokról</div>
                </div>
                <span class="icon-chip teal"><svg class="ic"><use href="#i-shield-check"></use></svg></span>
            </div>
            <div class="card-body tight">
                <div class="check-row">
                    <svg class="ic {{ $fw['enabled'] ? 'check-ok' : 'check-fail' }}"><use href="#i-{{ $fw['enabled'] ? 'check' : 'alert' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">Tűzfal (UFW) {{ $fw['enabled'] ? 'aktív' : 'inaktív' }} · {{ $fw['rules'] }} szabály</div>
                        <div class="check-desc">{{ $fw['enabled'] ? 'A bejövő forgalom csak az engedélyezett portokon lehetséges.' : 'A tűzfal ki van kapcsolva – minden port nyitva van!' }} <a class="link" href="{{ route('firewall.index') }}">Tűzfal kezelése</a></div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ ($f2b['banned'] ?? 0) >= 0 ? 'check-ok' : 'check-warn' }}"><use href="#i-check"></use></svg>
                    <div class="grow">
                        <div class="check-title">fail2ban · {{ count($f2b['jails']) }} jail · {{ $f2b['banned'] }} tiltott IP</div>
                        <div class="check-desc">
                            <span class="badge-list">
                                @foreach (($f2b['jails'] ?? []) as $j)
                                    <span class="badge gray">{{ $j['name'] }}: {{ $j['banned'] }} most / {{ $j['total_banned'] }} összesen</span>
                                @endforeach
                            </span>
                        </div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $twoFactorEnabled ? 'check-ok' : 'check-warn' }}"><use href="#i-{{ $twoFactorEnabled ? 'check' : 'alert' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">Kétfaktoros hitelesítés (2FA): {{ $twoFactorEnabled ? 'be van kapcsolva' : 'nincs bekapcsolva' }}</div>
                        <div class="check-desc">{{ $twoFactorEnabled ? 'A panelbejelentkezés kétfaktoros védelemmel működik.' : 'Ajánlott bekapcsolni a panel védelméhez.' }} @unless ($twoFactorEnabled)<a class="link" href="{{ route('settings.index') }}">Beállítások</a>@endunless</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $rootLogin === 'yes' ? 'check-warn' : 'check-ok' }}"><use href="#i-{{ $rootLogin === 'yes' ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">SSH root belépés: {{ $rootLogin === 'yes' ? 'engedélyezve' : ($rootLogin ?: 'ismeretlen') }}</div>
                        <div class="check-desc">{{ $rootLogin === 'yes' ? 'Ajánlott az SSH kulcsos belépés beállítása és a root jelszavas belépés kikapcsolása.' : 'A root belépés korlátozott.' }} A felület csak figyelmeztet, az SSH beállításait nem módosítja.</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $pwAuth === 'yes' ? 'check-warn' : 'check-ok' }}"><use href="#i-{{ $pwAuth === 'yes' ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">SSH jelszavas belépés: {{ $pwAuth === 'yes' ? 'engedélyezve' : ($pwAuth ?: 'ismeretlen') }}</div>
                        <div class="check-desc">{{ $pwAuth === 'yes' ? 'A jelszavas SSH belépés engedélyezett; a fail2ban és az erős jelszó védi. Publikus kulcs megadásával kikapcsolható.' : 'Csak kulcsos belépés lehetséges.' }}</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $reboot ? 'check-warn' : 'check-ok' }}"><use href="#i-{{ $reboot ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">{{ $reboot ? 'Újraindítás szükséges' : 'Nem szükséges újraindítás' }}</div>
                        <div class="check-desc">{{ $reboot ? 'A rendszer egy frissítés után újraindítást kér (pl. kernel). A szerver soha nem indul újra magától – ha az időpont megfelelő, itt indíthatod újra.' : 'A legutóbbi frissítésekhez nem kért újraindítást a rendszer.' }}</div>
                        @if ($reboot)
                            <form method="POST" action="{{ route('system.reboot') }}" class="mt-2" data-submit-once data-confirm="Biztosan újraindítod a szervert most? A panel, a weboldalak és a levelezés néhány percig nem lesz elérhető.">
                                @csrf
                                <button type="submit" class="btn sm danger"><svg class="ic"><use href="#i-reload"></use></svg>Újraindítás most</button>
                            </form>
                        @endif
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ ($updates['security'] ?? 0) > 0 ? 'check-warn' : 'check-ok' }}"><use href="#i-{{ ($updates['security'] ?? 0) > 0 ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">{{ $updates['total'] ?? 0 }} elérhető csomagfrissítés ({{ $updates['security'] ?? 0 }} biztonsági)</div>
                        <div class="check-desc">A biztonsági frissítéseket (Debian és PHP) az unattended-upgrades naponta automatikusan telepíti. A maradék frissítéseket lent, a „Frissítések” kártyán telepítheted – előtte automatikus biztonsági mentés készül, a rendszer soha nem indul újra magától.</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $backupStale ? 'check-warn' : ($backupPending ? 'check-info' : 'check-ok') }}"><use href="#i-{{ $backupStale ? 'alert' : ($backupPending ? 'clock' : 'check') }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">Biztonsági mentés: {{ $bk['count'] }} mentés{{ $lastBackup ? ' · utolsó: '.$lastBackup->timezone('Europe/Budapest')->format('Y. m. d. H:i') : '' }}</div>
                        <div class="check-desc">
                            @if ($backupPending)
                                Még nem készült mentés – az első automatikus mentés a következő ütemezett futáskor (02:00 körül) készül el, vagy indíthatsz egyet most.
                            @elseif ($backupAge === null)
                                Még nem készült mentés – indíts egyet a Biztonsági mentés oldalon.
                            @elseif ($backupAge > 36)
                                Több mint 36 óra telt el az utolsó mentés óta – ellenőrizd a napi timer futását.
                            @else
                                A napi automatikus mentés rendben van.
                            @endif
                            <a class="link" href="{{ route('backup.index') }}">Mentések</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Frissítések</div>
                    <div class="card-sub">{{ $updates['total'] ?? 0 }} elérhető csomagfrissítés · {{ $updates['security'] ?? 0 }} biztonsági</div>
                </div>
                <span class="icon-chip blue"><svg class="ic"><use href="#i-refresh"></use></svg></span>
            </div>
            <div class="card-body tight">
                @php
                    $maintCfg = is_array($maint['config'] ?? null) ? $maint['config'] : null;
                    $maintLast = is_array($maint['last'] ?? null) ? $maint['last'] : null;
                    $maintLastAt = $maintLast ? ($maintLast['finished'] ?? ($maintLast['started'] ?? null)) : null;
                    $maintWarn = $maintLast && ! empty($maintLast['ok']) && count((array) ($maintLast['problems'] ?? [])) > 0;
                    $maintFailed = $maintLast && empty($maintLast['ok']);
                    $maintRecentInstall = $installAgeHours !== null && $installAgeHours < 26;
                    $maintStale = $maintCfg && ! empty($maintCfg['enabled']) && (
                        $maintLastAt
                            ? strtotime((string) $maintLastAt) < now()->timestamp - 26 * 3600
                            : ! $maintRecentInstall
                    );
                    $maintProblems = $maintLast ? (array) ($maintLast['problems'] ?? []) : [];
                    $maintProblemText = $maintFailed ? (string) ($maintLast['error'] ?? 'ismeretlen hiba') : implode('; ', array_map('strval', $maintProblems));
                @endphp
                @if ($maintFailed)
                    <div class="alert error mb-3" role="alert">
                        <svg class="ic"><use href="#i-alert"></use></svg>
                        <div><strong>Az utolsó automatikus karbantartás hibával futott:</strong> {{ $maintProblemText }}
                            <a class="link" href="{{ route('maintenance.index') }}">Karbantartás</a></div>
                    </div>
                @elseif ($maintWarn)
                    <div class="alert mb-3" role="alert">
                        <svg class="ic"><use href="#i-alert"></use></svg>
                        <div><strong>Az utolsó automatikus karbantartás figyelmeztetéssel zárult:</strong> {{ $maintProblemText }}
                            <a class="link" href="{{ route('maintenance.index') }}">Karbantartás</a></div>
                    </div>
                @elseif ($maintStale)
                    <div class="alert mb-3" role="status">
                        <svg class="ic"><use href="#i-alert"></use></svg>
                        <div><strong>Az automatikus karbantartás be van kapcsolva, de 26 órán belül nem futott le.</strong>
                            Ellenőrizd az ütemezőt a <a class="link" href="{{ route('maintenance.index') }}">Karbantartás</a> oldalon.</div>
                    </div>
                @endif
                @if ($maintCfg)
                    <div class="kv">
                        <span class="k">Automatikus karbantartás</span>
                        <span class="v">
                            @if (empty($maintCfg['enabled']))
                                <span class="badge gray">Kikapcsolva</span>
                            @elseif ($maintLast)
                                {{ $maintLastAt ? \Illuminate\Support\Carbon::parse($maintLastAt)->timezone('Europe/Budapest')->format('Y. m. d. H:i') : '—' }} ·
                                @if ($maintFailed)
                                    <span class="badge red">Hiba</span>
                                @elseif ($maintWarn)
                                    <span class="badge amber">Figyelmeztetés</span>
                                @else
                                    <span class="badge green"><span class="dot"></span>Rendben</span>
                                @endif
                            @else
                                <span class="badge {{ $maintStale ? 'amber' : 'blue' }}">Még nem futott</span>
                            @endif
                            @if ($nextMaintRun)
                                <span class="muted"> · következő: {{ $nextMaintRun->format('m. d. H:i') }}</span>
                            @endif
                        </span>
                    </div>
                @endif
                @if (! empty($updates['list']))
                    <div class="check-list">
                        @foreach (array_slice($updates['list'], 0, 12) as $u)
                            <div class="mono text-sm">{{ $u }}</div>
                        @endforeach
                    </div>
                    @if (($updates['total'] ?? 0) > 12)
                        <p class="note mt-2 mb-0">… és további {{ ($updates['total'] ?? 0) - 12 }} csomag.</p>
                    @endif
                @else
                    <p class="note mt-2">Minden csomag naprakész.</p>
                @endif

                @if (! empty($updates['held_back']))
                    <p class="note mt-2 mb-0"><strong>Visszatartott csomagok (kézi figyelmet igényelnek):</strong>
                        @foreach ((array) $updates['held_back'] as $pkg)
                            <span class="badge amber mono">{{ $pkg }}</span>
                        @endforeach
                    </p>
                @endif

                @if (($updates['total'] ?? 0) > 0)
                    <div class="btn-row">
                        <form method="POST" action="{{ route('system.updates.apply') }}" class="inline-form" data-submit-once data-confirm="Biztosan telepíted a(z) {{ $updates['total'] }} elérhető frissítést? Előtte automatikus biztonsági mentés készül, utána a panel ellenőrzi a szolgáltatásokat. A rendszer nem indul újra magától.">
                            @csrf
                            <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>Összes frissítése most</button>
                        </form>
                    </div>
                @endif
                <p class="note mt-2 mb-0">Az automatikus frissítés a Debian, a Sury PHP és a Rspamd tároló biztonsági javításait telepíti naponta; a PHP-FPM és más szolgáltatások közben újratöltődnek, a szerver nem indul újra. A kézi frissítés előtt biztonsági mentés készül, utána a panel ellenőrzi a szolgáltatásokat és a weboldalak elérhetőségét.</p>
                <p class="note mt-2 mb-0"><a class="link" href="{{ route('maintenance.index') }}">Karbantartás beállításai és előzmények <svg class="ic ic-sm"><use href="#i-arrow"></use></svg></a></p>

                <div class="divider"></div>
                <div class="card-title mb-2">phpMyAdmin</div>
                @if ($pmaError)
                    <p class="note mt-0">A phpMyAdmin állapota nem kérdezhető le: {{ $pmaError }}</p>
                @elseif ($pma)
                    <div class="kv"><span class="k">Telepített verzió</span><span class="v mono">{{ ($pma['installed'] ?? '') !== '' ? $pma['installed'] : 'Nincs telepítve' }}</span></div>
                    <div class="kv"><span class="k">Legújabb elérhető</span><span class="v mono">@if (empty($pma['reachable'])) nem ellenőrizhető @else {{ $pma['latest'] ?? '—' }} @if (! empty($pma['date'])) ({{ $pma['date'] }}) @endif @endif</span></div>
                    <div class="kv"><span class="k">Állapot</span><span class="v">
                        @if (! empty($pma['can_update']))
                            <span class="badge amber">Új verzió érhető el: {{ $pma['latest'] }}</span>
                        @elseif (! empty($pma['major_update']))
                            <span class="badge amber">Újabb főverzió ({{ $pma['latest'] }}) – kézi frissítés</span>
                        @elseif (! empty($pma['reachable']))
                            <span class="badge green"><span class="dot"></span>Naprakész</span>
                        @else
                            <span class="badge gray">Nem ellenőrizhető</span>
                        @endif
                    </span></div>
                    @if (! empty($pma['can_update']))
                        <div class="btn-row">
                            <form method="POST" action="{{ route('system.phpmyadmin.update') }}" class="inline-form" data-submit-once data-confirm="Biztosan frissíted a phpMyAdmin-t ({{ $pma['installed'] ?? '?' }} → {{ $pma['latest'] }})? A frissítés előtt biztonsági mentés készül a jelenlegi verzióról; ha az ellenőrzés hibát jelez, a régi verzió automatikusan visszaáll.">
                                @csrf
                                <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>phpMyAdmin frissítése ({{ $pma['latest'] }})</button>
                            </form>
                        </div>
                    @endif
                    <p class="note mt-2 mb-0">A phpMyAdmin kézi telepítésű, ezért nem apt csomag: a frissítés csak azonos főverzión belül (5.x) érhető el, SHA256 ellenőrzéssel, a jelenlegi verzió mentésével és automatikus visszaállítással, ha az utóellenőrzés hibát jelez.</p>
                @else
                    <p class="note mt-0">A phpMyAdmin állapota nem érhető el.</p>
                @endif

                <div class="divider"></div>
                <div class="card-title mb-2">Roundcube</div>
                @if ($rcError)
                    <p class="note mt-0">A Roundcube állapota nem kérdezhető le: {{ $rcError }}</p>
                @elseif ($rc)
                    <div class="kv"><span class="k">Telepített verzió</span><span class="v mono">{{ ($rc['installed'] ?? '') !== '' ? $rc['installed'] : 'Nincs telepítve' }}</span></div>
                    <div class="kv"><span class="k">Legújabb elérhető</span><span class="v mono">@if (empty($rc['reachable'])) nem ellenőrizhető @else {{ $rc['latest'] ?? '—' }} @if (! empty($rc['date'])) ({{ $rc['date'] }}) @endif @endif</span></div>
                    <div class="kv"><span class="k">Állapot</span><span class="v">
                        @if (! empty($rc['can_update']))
                            <span class="badge amber">Új verzió érhető el: {{ $rc['latest'] }}</span>
                        @elseif (! empty($rc['major_update']))
                            <span class="badge amber">Újabb főverzió ({{ $rc['latest'] }}) – kézi frissítés</span>
                        @elseif (! empty($rc['reachable']))
                            <span class="badge green"><span class="dot"></span>Naprakész</span>
                        @else
                            <span class="badge gray">Nem ellenőrizhető</span>
                        @endif
                    </span></div>
                    @if (! empty($rc['can_update']))
                        <div class="btn-row">
                            <form method="POST" action="{{ route('system.roundcube.update') }}" class="inline-form" data-submit-once data-confirm="Biztosan frissíted a Roundcube-t ({{ $rc['installed'] ?? '?' }} → {{ $rc['latest'] }})? A frissítés előtt fájl- és adatbázis-mentés készül; ha az ellenőrzés hibát jelez, a régi verzió automatikusan visszaáll.">
                                @csrf
                                <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>Roundcube frissítése ({{ $rc['latest'] }})</button>
                            </form>
                        </div>
                    @endif
                    <p class="note mt-2 mb-0">A Roundcube a hivatalos GitHub-kiadásból települ: a frissítés csak azonos ágon (1.7.x) érhető el, SHA256 ellenőrzéssel, a fájlok és a webmail adatbázis mentésével és automatikus visszaállítással, ha az utóellenőrzés hibát jelez. Újabb főverzió (pl. 1.8) csak jelzés.</p>
                @else
                    <p class="note mt-0">A Roundcube állapota nem érhető el.</p>
                @endif

                <div class="divider"></div>
                <div class="card-title mb-2">DokyPanel panel</div>
                @if ($panelError)
                    <p class="note mt-0">A panel frissítési állapota nem kérdezhető le: {{ $panelError }}</p>
                @elseif ($panel)
                    <div class="kv"><span class="k">Telepített verzió</span><span class="v mono">v{{ ($panel['installed'] ?? '') !== '' ? $panel['installed'] : '—' }}</span></div>
                    <div class="kv"><span class="k">Legújabb kiadás</span><span class="v mono">@if (empty($panel['reachable'])) nem ellenőrizhető @else v{{ $panel['latest'] ?? '—' }} @endif</span></div>
                    <div class="kv"><span class="k">Állapot</span><span class="v">
                        @if (! empty($panel['running']))
                            <span class="badge blue">Frissítés folyamatban…</span>
                        @elseif (! empty($panel['update_available']))
                            <span class="badge amber">Új verzió érhető el: v{{ $panel['latest'] }}</span>
                        @elseif (! empty($panel['reachable']))
                            <span class="badge green"><span class="dot"></span>Naprakész</span>
                        @else
                            <span class="badge gray">Nem ellenőrizhető</span>
                        @endif
                    </span></div>
                    <div class="btn-row">
                        <form method="POST" action="{{ route('system.update_check') }}" class="inline-form" data-submit-once>
                            @csrf
                            <button type="submit" class="btn"><svg class="ic"><use href="#i-refresh"></use></svg>Frissítés keresése</button>
                        </form>
                        @if (! empty($panel['update_available']) && empty($panel['running']))
                            <form method="POST" action="{{ route('system.panel.update') }}" class="inline-form" data-submit-once data-confirm="Biztosan frissíted a DokyPanel panelt (v{{ $panel['installed'] ?? '?' }} → v{{ $panel['latest'] }})? A frissítés előtt fájl-, agent- és adatbázis-mentés készül; ha az ellenőrzés hibát jelez, a régi verzió automatikusan visszaáll.">
                                @csrf
                                <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>Panel frissítése (v{{ $panel['latest'] }})</button>
                            </form>
                        @endif
                    </div>
                    @if (! empty($panel['state']['error']))
                        <div class="alert error mt-2" role="alert">
                            <svg class="ic"><use href="#i-alert"></use></svg>
                            <div><strong>A legutóbbi panel-frissítés sikertelen:</strong> {{ $panel['state']['error'] }}@if (! empty($panel['state']['rolled_back'])) · a korábbi verzió visszaállítva @endif</div>
                        </div>
                    @endif
                    <p class="note mt-2 mb-0">A panel a nyilvános GitHub kiadásokból (vX.Y.Z tagek) frissül. A frissítés előtt fájl-, agent- és adatbázis-mentés készül; hiba esetén automatikus visszaállítás történik. A szerver nem indul újra magától.</p>
                @else
                    <p class="note mt-0">A panel frissítési állapota nem érhető el.</p>
                @endif
            </div>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Szerver</div>
                    <div class="card-sub">{{ $status['host']['hostname'] ?? config('dokypanel.server_hostname') }} · {{ $status['host']['os'] ?? '' }}</div>
                </div>
                <span class="icon-chip teal"><svg class="ic"><use href="#i-server"></use></svg></span>
            </div>
            <div class="card-body tight">
                <div class="kv"><span class="k">Kernel</span><span class="v mono">{{ $status['host']['kernel'] ?? '—' }}</span></div>
                <div class="kv"><span class="k">IPv4 cím</span><span class="v mono">{{ $status['host']['public_ipv4'] ?? '—' }}</span></div>
                <div class="kv"><span class="k">CPU / terhelés</span><span class="v">{{ $status['host']['cpus'] ?? '—' }} vCPU · {{ number_format((float) ($status['host']['load'][0] ?? 0), 2, ',', ' ') }}</span></div>
                <div class="kv"><span class="k">Memória</span><span class="v">{{ Format::bytes($status['memory']['used'] ?? 0) }} / {{ Format::bytes($status['memory']['total'] ?? 0) }}</span></div>
                <div class="kv"><span class="k">Lemez</span><span class="v">{{ Format::bytes($status['disk']['used'] ?? 0) }} / {{ Format::bytes($status['disk']['total'] ?? 0) }} ({{ number_format((float) ($status['disk']['percent'] ?? 0), 1, ',', ' ') }}%)</span></div>
                <div class="kv"><span class="k">Üzemidő</span><span class="v">{{ Format::duration((int) ($status['host']['uptime'] ?? 0)) }}</span></div>
                <div class="kv"><span class="k">PHP verziók</span><span class="v mono">{{ collect($status['php_versions'] ?? [])->map(fn ($v, $k) => $k.': '.$v)->implode(' · ') ?: '—' }}</span></div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title"><svg class="ic"><use href="#i-server"></use></svg>Szolgáltatások</div>
                    <div class="card-sub">{{ $activeCount }} / {{ count($services) }} aktív</div>
                </div>
                <a class="link" href="{{ route('services.index') }}">Kezelés</a>
            </div>
            <div class="card-body tight">
                @foreach ($services as $s)
                    <div class="svc">
                        <span class="svc-ic"><svg class="ic"><use href="#i-server"></use></svg></span>
                        <div>
                            <div class="svc-name">{{ $s['label'] }}</div>
                            <div class="svc-role">{{ $s['role'] }}@if (! empty($s['version'])) · {{ $s['version'] }}@endif</div>
                        </div>
                        <span class="svc-status {{ $s['active'] ? '' : 'down' }}"><span class="status-dot {{ $s['active'] ? '' : 'down' }}"></span>{{ $s['active'] ? 'Aktív' : 'Leállt' }}</span>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Tanúsítványok és levelezés</div>
                    <div class="card-sub">{{ count($certs) }} tanúsítvány · {{ $queue ?? '—' }} levél a queue-ban</div>
                </div>
                <span class="icon-chip green"><svg class="ic"><use href="#i-lock"></use></svg></span>
            </div>
            <div class="card-body tight">
                @if ($nextCert)
                    <div class="kv"><span class="k">Következő lejárat</span><span class="v">{{ $nextCert['name'] }} · {{ $nextCert['days_left'] }} nap</span></div>
                @else
                    <div class="kv"><span class="k">Tanúsítványok</span><span class="v">nincs</span></div>
                @endif
                <div class="kv"><span class="k">Levélqueue</span><span class="v">{{ $queue ?? '—' }} várakozó levél</span></div>
                <div class="btn-row">
                    <a class="btn sm" href="{{ route('certs.index') }}">Tanúsítványok</a>
                    <a class="btn sm" href="{{ route('mail.index') }}">Levelezés</a>
                    <a class="btn sm" href="{{ route('logs.system') }}">Rendszernaplók</a>
                </div>
            </div>
        </div>

        @php($sitesBase = rtrim((string) config('dokypanel.sites_base', '/var/www'), '/'))
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Fájlrendszer és útvonalak</div>
                    <div class="card-sub">Fontosabb mappák, ahol a fájlokat találod</div>
                </div>
                <span class="icon-chip blue"><svg class="ic"><use href="#i-folder"></use></svg></span>
            </div>
            <div class="card-body tight">
                <div class="kv"><span class="k">Weboldal tartalma</span><span class="v mono break">{{ $sitesBase }}/&lt;domain&gt;/public</span></div>
                <div class="kv"><span class="k">Weboldal naplói</span><span class="v mono break">{{ $sitesBase }}/&lt;domain&gt;/logs</span></div>
                <div class="kv"><span class="k">Weboldal FTP</span><span class="v">közvetlenül a <span class="mono">public/</span> mappába lép be</span></div>
                <div class="kv"><span class="k">Panel beállításai</span><span class="v mono break">/etc/dokypanel</span></div>
                <div class="kv"><span class="k">Panel és agent naplói</span><span class="v mono break">/var/log/dokypanel</span></div>
                <div class="kv"><span class="k">Webmail</span><span class="v mono break">/opt/roundcube</span></div>
                <div class="kv"><span class="k">Levelezés</span><span class="v mono break">/var/vmail/&lt;domain&gt;/&lt;postafiók&gt;</span></div>
                <div class="kv"><span class="k">Biztonsági mentések</span><span class="v mono break">/var/backups/dokypanel</span></div>
                <div class="kv"><span class="k">Tanúsítványok</span><span class="v mono break">/etc/letsencrypt/live/&lt;domain&gt;</span></div>
                <div class="kv"><span class="k">ACME kihívások</span><span class="v mono break">/var/lib/acme</span></div>
                <div class="kv"><span class="k">Apache vhostok</span><span class="v mono break">/etc/apache2/sites-available/dokypanel-*.conf</span></div>
                <p class="note mt-2 mb-0">A <span class="mono">/var/www/html</span> az Apache alapértelmezett mappája, weboldalakhoz nem tartozik.</p>
            </div>
        </div>
    </div>
</div>
@endif
@endsection
