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
    $rootLoginKnown = in_array($rootLogin, ['yes', 'no', 'prohibit-password', 'forced-commands-only'], true);
    $rootLoginLabel = match ($rootLogin) {
        'yes' => 'engedélyezve',
        'no' => 'tiltva',
        'prohibit-password' => 'csak kulccsal',
        'forced-commands-only' => 'csak kötelező parancsokkal',
        default => 'ismeretlen',
    };
    $pwAuthKnown = in_array($pwAuth, ['yes', 'no'], true);
    $f2bJailCount = count($f2b['jails'] ?? []);
    $f2bOk = $f2bJailCount > 0;
    $go = is_array($go ?? null) ? $go : null;
    $goError = $goError ?? null;
    $goReachable = $go !== null && ! empty($go['reachable']);
    $goInstalled = $go !== null ? trim((string) ($go['installed'] ?? '')) : '';
    $goLatest = $go !== null ? trim((string) ($go['latest'] ?? '')) : '';
    $goSupported = $go !== null
        ? array_values(array_filter(array_map('strval', (array) ($go['supported'] ?? []))))
        : [];
    $goOutdated = $go !== null && ! empty($go['outdated']);
    $goUnknown = $go !== null && (empty($go['reachable']) || ! empty($go['error']));

    $securityWarnings = 0;
    if (! $fw['enabled']) { $securityWarnings++; }
    if (! $f2bOk) { $securityWarnings++; }
    if (! $twoFactorEnabled) { $securityWarnings++; }
    if ($rootLogin === 'yes') { $securityWarnings++; }
    if ($pwAuth === 'yes') { $securityWarnings++; }
    if ($reboot) { $securityWarnings++; }
    if ($backupStale) { $securityWarnings++; }

    $tasks = [];
    if ($reboot) {
        $tasks[] = [
            'tone' => 'amber', 'icon' => 'i-zap', 'action' => 'reboot',
            'title' => 'Újraindítás szükséges',
            'desc' => 'Kernel vagy rendszerfrissítés után a rendszer újraindítást kér. A szerver nem indul újra magától.',
            'label' => 'Újraindítás most',
        ];
    }
    if ((int) ($updates['total'] ?? 0) > 0) {
        $tasks[] = [
            'tone' => ((int) ($updates['security'] ?? 0) > 0) ? 'amber' : 'blue',
            'icon' => 'i-refresh', 'action' => 'anchor', 'href' => '#system-updates',
            'title' => (int) $updates['total'].' csomagfrissítés érhető el',
            'desc' => ((int) ($updates['security'] ?? 0)).' biztonsági frissítés · a telepítés előtt mentés készül.',
            'label' => 'Frissítések',
        ];
    }
    if (! $twoFactorEnabled) {
        $tasks[] = [
            'tone' => 'amber', 'icon' => 'i-lock', 'action' => 'link',
            'href' => route('settings.index', ['tab' => 'biztonsag']),
            'title' => 'Kétfaktoros hitelesítés nincs bekapcsolva',
            'desc' => 'Ajánlott bekapcsolni a panelbejelentkezés védelméhez.',
            'label' => 'Beállítások',
        ];
    }
    if (! $fw['enabled']) {
        $tasks[] = [
            'tone' => 'rose', 'icon' => 'i-firewall', 'action' => 'link', 'href' => route('firewall.index'),
            'title' => 'A tűzfal (UFW) ki van kapcsolva',
            'desc' => 'Jelenleg minden port nyitva lehet. Kapcsold be és ellenőrizd a szabályokat.',
            'label' => 'Tűzfal',
        ];
    }
    if (! $f2bOk) {
        $tasks[] = [
            'tone' => 'amber', 'icon' => 'i-shield', 'action' => 'none',
            'title' => 'A fail2ban nem ellenőrizhető',
            'desc' => 'Nincs aktív jail, vagy a szolgáltatás nem válaszol.',
        ];
    }
    if ($rootLogin === 'yes') {
        $tasks[] = [
            'tone' => 'amber', 'icon' => 'i-key', 'action' => 'none',
            'title' => 'SSH root belépés engedélyezve',
            'desc' => 'A felület csak figyelmeztet, az SSH beállításait nem módosítja.',
        ];
    }
    if ($pwAuth === 'yes') {
        $tasks[] = [
            'tone' => 'amber', 'icon' => 'i-shield', 'action' => 'none',
            'title' => 'SSH jelszavas belépés engedélyezve',
            'desc' => 'A jelszavas belépést a fail2ban és az erős jelszó védi; kulcsos belépéssel kikapcsolható.',
        ];
    }
    if ($backupStale) {
        $tasks[] = [
            'tone' => 'amber', 'icon' => 'i-archive', 'action' => 'link', 'href' => route('backup.index'),
            'title' => 'Régen készült biztonsági mentés',
            'desc' => 'Több mint 36 óra telt el az utolsó mentés óta – ellenőrizd a napi mentést.',
            'label' => 'Mentések',
        ];
    }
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
        'panel' => 'DokyPanel frissítése',
        default => 'Csomagfrissítés',
    };
@endphp
@if ($job)
    @php
        $jobAlertId = (string) ($job['id'] ?? '');
    @endphp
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
            <div class="alert success" role="status" data-dismissible-alert data-alert-id="{{ $jobAlertId }}">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A phpMyAdmin frissítése elkészült.</strong>
                    {{ $jobDetails['previous'] ?? '?' }} → {{ $jobDetails['installed'] ?? '?' }}@if (! empty($jobDetails['backup'])) · mentés: <span class="mono">{{ basename((string) $jobDetails['backup']) }}</span>@endif
                    · <a class="link" href="{{ route('phpmyadmin.sso') }}" target="_blank" rel="noopener">phpMyAdmin megnyitása</a>
                </div>
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Értesítés bezárása" title="Bezárás"><svg class="ic"><use href="#i-x"></use></svg></button>
            </div>
        @elseif (($job['kind'] ?? '') === 'roundcube')
            <div class="alert success" role="status" data-dismissible-alert data-alert-id="{{ $jobAlertId }}">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A Roundcube frissítése elkészült.</strong>
                    {{ $jobDetails['previous'] ?? '?' }} → {{ $jobDetails['installed'] ?? '?' }}@if (! empty($jobDetails['backup'])) · mentés: <span class="mono">{{ basename((string) $jobDetails['backup']) }}</span>@endif @if (! empty($jobDetails['db_backup'])) · adatbázis-mentés: <span class="mono">{{ basename((string) $jobDetails['db_backup']) }}</span>@endif
                </div>
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Értesítés bezárása" title="Bezárás"><svg class="ic"><use href="#i-x"></use></svg></button>
            </div>
        @elseif (($job['kind'] ?? '') === 'panel')
            <div class="alert success" role="status" data-dismissible-alert data-alert-id="{{ $jobAlertId }}">
                <svg class="ic"><use href="#i-check"></use></svg>
                <div>
                    <strong>A DokyPanel frissítése elkészült.</strong>
                    v{{ $jobDetails['previous'] ?? '?' }} → v{{ $jobDetails['installed'] ?? '?' }}@if (! empty($jobDetails['backup'])) · mentés: <span class="mono">{{ basename((string) $jobDetails['backup']) }}</span>@endif
                </div>
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Értesítés bezárása" title="Bezárás"><svg class="ic"><use href="#i-x"></use></svg></button>
            </div>
        @elseif (! empty($jobHealth['ok']))
            <div class="alert success" role="status" data-dismissible-alert data-alert-id="{{ $jobAlertId }}">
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
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Értesítés bezárása" title="Bezárás"><svg class="ic"><use href="#i-x"></use></svg></button>
            </div>
        @else
            <div class="alert" role="alert" data-dismissible-alert data-alert-id="{{ $jobAlertId }}">
                <svg class="ic"><use href="#i-alert"></use></svg>
                <div>
                    <strong>A frissítés lefutott, de az ellenőrzés problémát talált:</strong>
                    {{ implode('; ', array_map('strval', (array) ($jobHealth['problems'] ?? []))) }}.
                    Nézd meg a Szolgáltatások oldalt és a rendszernaplókat; ha kell, állítsd vissza a frissítés előtti biztonsági mentést a Biztonsági mentés oldalon.
                </div>
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Értesítés bezárása" title="Bezárás"><svg class="ic"><use href="#i-x"></use></svg></button>
            </div>
        @endif
    @else
        <div class="alert error" role="alert" data-dismissible-alert data-alert-id="{{ $jobAlertId }}">
            <svg class="ic"><use href="#i-alert"></use></svg>
            <div>
                <strong>{{ $jobKindLabel }} – hiba:</strong> {{ $job['error'] ?? 'ismeretlen hiba' }}
                @if (! empty($jobDetails['output_tail']))
                    <div class="mono text-sm mt-1 break">{{ $jobDetails['output_tail'] }}</div>
                @endif
            </div>
            <button type="button" class="alert-close" data-dismiss-alert aria-label="Értesítés bezárása" title="Bezárás"><svg class="ic"><use href="#i-x"></use></svg></button>
        </div>
    @endif
@endif
<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Biztonsági állapot</span><span class="icon-chip {{ $securityWarnings > 0 ? 'amber' : 'green' }}"><svg class="ic"><use href="#i-shield-check"></use></svg></span></div>
        <div class="kpi-value">{{ $securityWarnings > 0 ? $securityWarnings.' figyelmeztetés' : 'Rendben' }}</div>
        <div class="kpi-foot">{{ $securityWarnings > 0 ? 'a részletek lentebb láthatók' : 'nincs nyitott biztonsági teendő' }}</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Szolgáltatások</span><span class="icon-chip {{ $activeCount === count($services) ? 'green' : 'amber' }}"><svg class="ic"><use href="#i-server"></use></svg></span></div>
        <div class="kpi-value">{{ $activeCount }} / {{ count($services) }}</div>
        <div class="kpi-foot">{{ $activeCount === count($services) ? 'minden szolgáltatás fut' : count($services) - $activeCount.' szolgáltatás nem fut' }}</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Frissítések</span><span class="icon-chip {{ ($updates['security'] ?? 0) > 0 ? 'amber' : 'blue' }}"><svg class="ic"><use href="#i-refresh"></use></svg></span></div>
        <div class="kpi-value">{{ $updates['total'] ?? 0 }}</div>
        <div class="kpi-foot">{{ $updates['security'] ?? 0 }} biztonsági frissítés{{ $reboot ? ' · újraindítás szükséges' : '' }}</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Utolsó mentés</span><span class="icon-chip {{ $backupStale ? 'amber' : ($backupPending ? 'blue' : 'green') }}"><svg class="ic"><use href="#i-archive"></use></svg></span></div>
        <div class="kpi-value is-text">{{ $lastBackup ? $lastBackup->timezone('Europe/Budapest')->format('Y. m. d. H:i') : 'Nincs' }}</div>
        <div class="kpi-foot">{{ $backupAge === null ? ($backupPending ? 'első mentés még hátravan' : 'még nem készült mentés') : Format::ago($lastBackup) }}</div>
    </div>
</div>

<div class="card system-tasks-card">
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-alert"></use></svg>Teendők</div>
            <div class="card-sub">Amire érdemes most figyelni</div>
        </div>
        <span class="badge {{ count($tasks) > 0 ? 'amber' : 'green' }}">@if (count($tasks) > 0)<span class="dot"></span>{{ count($tasks) }} elem @else<span class="dot"></span>Rendben @endif</span>
    </div>
    <div class="card-body tight">
        @forelse (array_slice($tasks, 0, 4) as $task)
            <div class="system-task">
                <span class="icon-chip {{ $task['tone'] }}"><svg class="ic"><use href="#{{ $task['icon'] }}"></use></svg></span>
                <div class="system-task-main">
                    <div class="system-task-title">{{ $task['title'] }}</div>
                    <div class="system-task-desc">{{ $task['desc'] }}</div>
                </div>
                @if (($task['action'] ?? '') === 'reboot')
                    <form method="POST" action="{{ route('system.reboot') }}" class="inline-form" data-submit-once data-confirm="Biztosan újraindítod a szervert most? A panel, a weboldalak és a levelezés néhány percig nem lesz elérhető.">
                        @csrf
                        <button type="submit" class="btn sm danger"><svg class="ic"><use href="#i-reload"></use></svg>{{ $task['label'] }}</button>
                    </form>
                @elseif (($task['action'] ?? '') === 'anchor')
                    <a class="btn sm" href="{{ $task['href'] }}">{{ $task['label'] }}</a>
                @elseif (($task['action'] ?? '') === 'link')
                    <a class="btn sm" href="{{ $task['href'] }}">{{ $task['label'] }}</a>
                @endif
            </div>
        @empty
            <div class="system-task-empty">
                <span class="icon-chip green"><svg class="ic"><use href="#i-check"></use></svg></span>
                <span>Nincs sürgős teendő. A részletes ellenőrzés a Biztonsági átvizsgálás szekcióban található.</span>
            </div>
        @endforelse
        @if (count($tasks) > 4)
            <p class="note mt-2 mb-0">További {{ count($tasks) - 4 }} figyelmeztetés a Biztonsági átvizsgálás szekcióban.</p>
        @endif
    </div>
</div>

<div class="grid-main top">
    <div class="stack">
        <details class="card fold-card" id="security-checklist">
            <summary>
                <div class="fold-main">
                    <div class="card-title">Biztonsági átvizsgálás</div>
                    <div class="card-sub">Gyors ellenőrzőlista a legfontosabb kockázatokról</div>
                </div>
                <div class="fold-side">
                    <span class="badge {{ $securityWarnings > 0 ? 'amber' : 'green' }}">@if ($securityWarnings > 0){{ $securityWarnings }} figyelmeztetés @else<span class="dot"></span>Rendben @endif</span>
                    <svg class="ic fold-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
                </div>
            </summary>
            <div class="card-body tight">
                <div class="check-row">
                    <svg class="ic {{ $fw['enabled'] ? 'check-ok' : 'check-fail' }}"><use href="#i-{{ $fw['enabled'] ? 'check' : 'alert' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">Tűzfal (UFW) {{ $fw['enabled'] ? 'aktív' : 'inaktív' }} · {{ $fw['rules'] }} szabály</div>
                        <div class="check-desc">{{ $fw['enabled'] ? 'A bejövő forgalom csak az engedélyezett portokon lehetséges.' : 'A tűzfal ki van kapcsolva – minden port nyitva van!' }} <a class="link" href="{{ route('firewall.index') }}">Tűzfal kezelése</a></div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $f2bOk ? 'check-ok' : 'check-warn' }}"><use href="#i-{{ $f2bOk ? 'check' : 'alert' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">fail2ban · {{ $f2bJailCount }} jail · {{ $f2b['banned'] }} tiltott IP</div>
                        <div class="check-desc">
                            @if (! $f2bOk)
                                <div>A fail2ban állapota nem ellenőrizhető, vagy nincs aktív jail.</div>
                            @endif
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
                        <div class="check-desc">{{ $twoFactorEnabled ? 'A panelbejelentkezés kétfaktoros védelemmel működik.' : 'Ajánlott bekapcsolni a panel védelméhez.' }} @unless ($twoFactorEnabled)<a class="link" href="{{ route('settings.index', ['tab' => 'biztonsag']) }}">Beállítások</a>@endunless</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $rootLogin === 'yes' ? 'check-warn' : ($rootLoginKnown ? 'check-ok' : 'check-info') }}"><use href="#i-{{ $rootLogin === 'yes' || ! $rootLoginKnown ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">SSH root belépés: {{ $rootLoginLabel }}</div>
                        <div class="check-desc">
                            @if ($rootLogin === 'yes')
                                Ajánlott az SSH kulcsos belépés beállítása és a root jelszavas belépés kikapcsolása.
                            @elseif ($rootLoginKnown)
                                A root belépés korlátozott.
                            @else
                                Az SSH beállítás nem ellenőrizhető (az sshd -T nem adott értéket).
                            @endif
                            A felület csak figyelmeztet, az SSH beállításait nem módosítja.
                        </div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $pwAuth === 'yes' ? 'check-warn' : ($pwAuthKnown ? 'check-ok' : 'check-info') }}"><use href="#i-{{ $pwAuth === 'yes' || ! $pwAuthKnown ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">SSH jelszavas belépés: {{ $pwAuth === 'yes' ? 'engedélyezve' : ($pwAuth === 'no' ? 'tiltva' : 'ismeretlen') }}</div>
                        <div class="check-desc">
                            @if ($pwAuth === 'yes')
                                A jelszavas SSH belépés engedélyezett; a fail2ban és az erős jelszó védi. Publikus kulcs megadásával kikapcsolható.
                            @elseif ($pwAuthKnown)
                                Csak kulcsos belépés lehetséges.
                            @else
                                Az SSH jelszavas belépés állapota nem ellenőrizhető.
                            @endif
                        </div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ $reboot ? 'check-warn' : 'check-ok' }}"><use href="#i-{{ $reboot ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">{{ $reboot ? 'Újraindítás szükséges' : 'Nem szükséges újraindítás' }}</div>
                        <div class="check-desc">{{ $reboot ? 'A rendszer egy frissítés után újraindítást kér (pl. kernel). A szerver soha nem indul újra magától – ha az időpont megfelelő, itt indíthatod újra.' : 'A legutóbbi frissítésekhez nem kért újraindítást a rendszer.' }}</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic {{ ($updates['security'] ?? 0) > 0 ? 'check-warn' : 'check-ok' }}"><use href="#i-{{ ($updates['security'] ?? 0) > 0 ? 'alert' : 'check' }}"></use></svg>
                    <div class="grow">
                        <div class="check-title">{{ $updates['total'] ?? 0 }} elérhető csomagfrissítés ({{ $updates['security'] ?? 0 }} biztonsági)</div>
                        <div class="check-desc">A biztonsági frissítéseket (Debian és PHP) az unattended-upgrades naponta automatikusan telepíti. A maradék frissítéseket a „Frissítések” kártyán telepítheted – előtte automatikus biztonsági mentés készül, a rendszer soha nem indul újra magától.</div>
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
        </details>

        <div class="card" id="system-updates">
            <div class="card-head">
                <div>
                    <div class="card-title">Frissítések</div>
                    <div class="card-sub">{{ $updates['total'] ?? 0 }} elérhető csomagfrissítés · {{ $updates['security'] ?? 0 }} biztonsági</div>
                </div>
                <span class="icon-chip blue"><svg class="ic"><use href="#i-refresh"></use></svg></span>
            </div>
            <div class="card-body updates-body">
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
                    $updTotal = (int) ($updates['total'] ?? 0);
                    $updSecurity = (int) ($updates['security'] ?? 0);
                @endphp
                @if ($maintFailed)
                    <div class="alert error" role="alert">
                        <svg class="ic"><use href="#i-alert"></use></svg>
                        <div><strong>Az utolsó automatikus karbantartás hibával futott:</strong> {{ $maintProblemText }}
                            <a class="link" href="{{ route('maintenance.index') }}">Karbantartás</a></div>
                    </div>
                @elseif ($maintWarn)
                    <div class="alert" role="alert">
                        <svg class="ic"><use href="#i-alert"></use></svg>
                        <div><strong>Az utolsó automatikus karbantartás figyelmeztetéssel zárult:</strong> {{ $maintProblemText }}
                            <a class="link" href="{{ route('maintenance.index') }}">Karbantartás</a></div>
                    </div>
                @elseif ($maintStale)
                    <div class="alert" role="status">
                        <svg class="ic"><use href="#i-alert"></use></svg>
                        <div><strong>Az automatikus karbantartás be van kapcsolva, de 26 órán belül nem futott le.</strong>
                            Ellenőrizd az ütemezőt a <a class="link" href="{{ route('maintenance.index') }}">Karbantartás</a> oldalon.</div>
                    </div>
                @endif

                <div class="upd-block">
                    <div class="upd-head">
                        <div class="upd-title">
                            <span class="upd-icon"><svg class="ic"><use href="#i-refresh"></use></svg></span>
                            <div>
                                Csomagfrissítések
                                <div class="upd-sub">Debian, PHP és Rspamd rendszercsomagok</div>
                            </div>
                        </div>
                        @if ($updTotal > 0)
                            <span class="badge amber">{{ $updTotal }} frissítés elérhető</span>
                        @else
                            <span class="badge green"><span class="dot"></span>Naprakész</span>
                        @endif
                    </div>

                    <div class="upd-stats">
                        <div class="upd-stat">
                            <span class="upd-stat-k">Elérhető</span>
                            <span class="upd-stat-v">{{ $updTotal }} csomag</span>
                        </div>
                        <div class="upd-stat">
                            <span class="upd-stat-k">Biztonsági</span>
                            <span class="upd-stat-v {{ $updSecurity > 0 ? 'warn' : '' }}">{{ $updSecurity }} frissítés</span>
                        </div>
                        <div class="upd-stat">
                            <span class="upd-stat-k">Automatikus karbantartás</span>
                            <span class="upd-stat-v">
                                @if (! $maintCfg)
                                    <span class="badge gray">Nincs adat</span>
                                @elseif (empty($maintCfg['enabled']))
                                    <span class="badge gray">Kikapcsolva</span>
                                @elseif ($maintLast)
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
                            </span>
                        </div>
                    </div>

                    @if (! empty($updates['list']))
                        <details class="upd-details upd-pkg-details">
                            <summary>Frissíthető csomagok ({{ $updTotal > 0 ? $updTotal : count($updates['list']) }})</summary>
                            <div class="upd-pkg-list">
                                @foreach (array_slice($updates['list'], 0, 12) as $u)
                                    <div class="upd-pkg mono">{{ $u }}</div>
                                @endforeach
                            </div>
                            @if ($updTotal > 12)
                                <p class="upd-detail-note">… és további {{ $updTotal - 12 }} csomag.</p>
                            @endif
                        </details>
                    @else
                        <div class="upd-empty"><svg class="ic ic-sm"><use href="#i-check"></use></svg>Minden csomag naprakész.</div>
                    @endif

                    @if (! empty($updates['held_back']))
                        <div class="upd-held">
                            <strong>Visszatartott csomagok (kézi figyelmet igényelnek):</strong>
                            <span class="badge-list">
                                @foreach ((array) $updates['held_back'] as $pkg)
                                    <span class="badge amber mono">{{ $pkg }}</span>
                                @endforeach
                            </span>
                        </div>
                    @endif

                    <div class="upd-meta">
                        <span class="upd-meta-line">
                            <svg class="ic ic-sm"><use href="#i-clock"></use></svg>
                            @if ($maintCfg && ! empty($maintCfg['enabled']))
                                @if ($maintLastAt)
                                    Utolsó futás: {{ \Illuminate\Support\Carbon::parse($maintLastAt)->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}
                                @else
                                    Automatikus karbantartás: még nem futott
                                @endif
                                @if ($nextMaintRun)
                                    · Következő: {{ $nextMaintRun->format('Y. m. d. H:i') }}
                                @endif
                            @elseif ($maintCfg)
                                Az automatikus karbantartás ki van kapcsolva.
                            @else
                                A karbantartási állapot nem érhető el.
                            @endif
                        </span>
                        <div class="upd-actions">
                            @if ($updTotal > 0)
                                <form method="POST" action="{{ route('system.updates.apply') }}" class="inline-form" data-submit-once data-confirm="Biztosan telepíted a(z) {{ $updTotal }} elérhető frissítést? Előtte automatikus biztonsági mentés készül, utána a panel ellenőrzi a szolgáltatásokat. A rendszer nem indul újra magától.">
                                    @csrf
                                    <button type="submit" class="btn primary sm"><svg class="ic"><use href="#i-install"></use></svg>Összes frissítése most</button>
                                </form>
                            @endif
                            <a class="link" href="{{ route('maintenance.index') }}">Karbantartás beállításai és előzmények <svg class="ic ic-sm"><use href="#i-arrow"></use></svg></a>
                        </div>
                    </div>

                    <details class="upd-details">
                        <summary>Hogyan működik az automatikus frissítés?</summary>
                        <p>Az automatikus frissítés a Debian, a Sury PHP és a Rspamd tároló biztonsági javításait telepíti naponta; a PHP-FPM és más szolgáltatások közben újratöltődnek, a szerver nem indul újra. A kézi frissítés előtt biztonsági mentés készül, utána a panel ellenőrzi a szolgáltatásokat és a weboldalak elérhetőségét.</p>
                    </details>
                </div>

                <div class="upd-section-head">
                    <span class="upd-section-title">Alkalmazások és panel</span>
                    <span class="upd-section-sub">Külön frissítési csatornák</span>
                </div>

                <div class="upd-apps upd-apps-4">
                    <div class="upd-app {{ ! empty($pma['can_update']) || ! empty($pma['major_update']) ? 'has-update' : '' }}">
                        <div class="upd-app-head">
                            <div class="upd-app-name"><span class="upd-app-ic"><svg class="ic"><use href="#i-database"></use></svg></span>phpMyAdmin</div>
                            @if ($pmaError)
                                <span class="badge gray">Nem kérdezhető le</span>
                            @elseif ($pma)
                                @if (! empty($pma['can_update']))
                                    <span class="badge amber">Új verzió érhető el: {{ $pma['latest'] }}</span>
                                @elseif (! empty($pma['major_update']))
                                    <span class="badge amber">Újabb főverzió ({{ $pma['latest'] }}) – kézi frissítés</span>
                                @elseif (! empty($pma['reachable']))
                                    <span class="badge green"><span class="dot"></span>Naprakész</span>
                                @else
                                    <span class="badge gray">Nem ellenőrizhető</span>
                                @endif
                            @else
                                <span class="badge gray">Nem elérhető</span>
                            @endif
                        </div>
                        @if ($pmaError)
                            <p class="upd-app-error">A phpMyAdmin állapota nem kérdezhető le: {{ $pmaError }}</p>
                        @elseif ($pma)
                            <div class="upd-versions">
                                <div class="upd-ver">
                                    <span>Telepített verzió</span>
                                    <strong class="mono">{{ ($pma['installed'] ?? '') !== '' ? $pma['installed'] : 'Nincs telepítve' }}</strong>
                                </div>
                                <div class="upd-ver">
                                    <span>Legújabb elérhető</span>
                                    @if (empty($pma['reachable']))
                                        <strong class="upd-unreachable">nem ellenőrizhető</strong>
                                    @else
                                        <strong class="mono">{{ $pma['latest'] ?? '—' }}</strong>
                                        @if (! empty($pma['date']))
                                            <small class="upd-date">{{ $pma['date'] }}</small>
                                        @endif
                                    @endif
                                </div>
                            </div>
                            <div class="upd-app-foot">
                                @if (! empty($pma['can_update']))
                                    <form method="POST" action="{{ route('system.phpmyadmin.update') }}" class="inline-form" data-submit-once data-confirm="Biztosan frissíted a phpMyAdmin-t ({{ $pma['installed'] ?? '?' }} → {{ $pma['latest'] }})? A frissítés előtt biztonsági mentés készül a jelenlegi verzióról; ha az ellenőrzés hibát jelez, a régi verzió automatikusan visszaáll.">
                                        @csrf
                                        <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>phpMyAdmin frissítése ({{ $pma['latest'] }})</button>
                                    </form>
                                @endif
                                <details class="upd-details">
                                    <summary>Mi történik frissítéskor?</summary>
                                    <p>A phpMyAdmin kézi telepítésű, ezért nem apt csomag: a frissítés csak azonos főverzión belül (5.x) érhető el, SHA256 ellenőrzéssel, a jelenlegi verzió mentésével és automatikus visszaállítással, ha az utóellenőrzés hibát jelez. Újabb főverzió (pl. 6.x) csak jelzés.</p>
                                </details>
                            </div>
                        @else
                            <p class="upd-app-error">A phpMyAdmin állapota nem érhető el.</p>
                        @endif
                    </div>

                    <div class="upd-app {{ ! empty($rc['can_update']) || ! empty($rc['major_update']) ? 'has-update' : '' }}">
                        <div class="upd-app-head">
                            <div class="upd-app-name"><span class="upd-app-ic"><svg class="ic"><use href="#i-mail"></use></svg></span>Roundcube</div>
                            @if ($rcError)
                                <span class="badge gray">Nem kérdezhető le</span>
                            @elseif ($rc)
                                @if (! empty($rc['can_update']))
                                    <span class="badge amber">Új verzió érhető el: {{ $rc['latest'] }}</span>
                                @elseif (! empty($rc['major_update']))
                                    <span class="badge amber">Újabb főverzió ({{ $rc['latest'] }}) – kézi frissítés</span>
                                @elseif (! empty($rc['reachable']))
                                    <span class="badge green"><span class="dot"></span>Naprakész</span>
                                @else
                                    <span class="badge gray">Nem ellenőrizhető</span>
                                @endif
                            @else
                                <span class="badge gray">Nem elérhető</span>
                            @endif
                        </div>
                        @if ($rcError)
                            <p class="upd-app-error">A Roundcube állapota nem kérdezhető le: {{ $rcError }}</p>
                        @elseif ($rc)
                            <div class="upd-versions">
                                <div class="upd-ver">
                                    <span>Telepített verzió</span>
                                    <strong class="mono">{{ ($rc['installed'] ?? '') !== '' ? $rc['installed'] : 'Nincs telepítve' }}</strong>
                                </div>
                                <div class="upd-ver">
                                    <span>Legújabb elérhető</span>
                                    @if (empty($rc['reachable']))
                                        <strong class="upd-unreachable">nem ellenőrizhető</strong>
                                    @else
                                        <strong class="mono">{{ $rc['latest'] ?? '—' }}</strong>
                                        @if (! empty($rc['date']))
                                            <small class="upd-date">{{ $rc['date'] }}</small>
                                        @endif
                                    @endif
                                </div>
                            </div>
                            <div class="upd-app-foot">
                                @if (! empty($rc['can_update']))
                                    <form method="POST" action="{{ route('system.roundcube.update') }}" class="inline-form" data-submit-once data-confirm="Biztosan frissíted a Roundcube-t ({{ $rc['installed'] ?? '?' }} → {{ $rc['latest'] }})? A frissítés előtt fájl- és adatbázis-mentés készül; ha az ellenőrzés hibát jelez, a régi verzió automatikusan visszaáll.">
                                        @csrf
                                        <button type="submit" class="btn primary"><svg class="ic"><use href="#i-install"></use></svg>Roundcube frissítése ({{ $rc['latest'] }})</button>
                                    </form>
                                @endif
                                <details class="upd-details">
                                    <summary>Mi történik frissítéskor?</summary>
                                    <p>A Roundcube a hivatalos GitHub-kiadásból települ: a frissítés csak azonos ágon (1.7.x) érhető el, SHA256 ellenőrzéssel, a fájlok és a webmail adatbázis mentésével és automatikus visszaállítással, ha az utóellenőrzés hibát jelez. Újabb főverzió (pl. 1.8) csak jelzés.</p>
                                </details>
                            </div>
                        @else
                            <p class="upd-app-error">A Roundcube állapota nem érhető el.</p>
                        @endif
                    </div>

                    @include('system.partials.panel-update-card', ['panel' => $panel, 'panelError' => $panelError])

                    <div class="upd-app {{ $goOutdated ? 'has-update' : '' }}">
                        <div class="upd-app-head">
                            <div class="upd-app-name"><span class="upd-app-ic"><svg class="ic"><use href="#i-terminal"></use></svg></span>Agent (Go)</div>
                            @if ($goError)
                                <span class="badge gray">Nem kérdezhető le</span>
                            @elseif ($go)
                                @if ($goOutdated)
                                    <span class="badge amber">Go frissítés kell</span>
                                @elseif ($goReachable && ! $goUnknown)
                                    <span class="badge green"><span class="dot"></span>Naprakész</span>
                                @else
                                    <span class="badge gray">Nem ellenőrizhető</span>
                                @endif
                            @else
                                <span class="badge gray">Nem elérhető</span>
                            @endif
                        </div>
                        @if ($goError)
                            <p class="upd-app-error">A Go állapota nem kérdezhető le: {{ $goError }}</p>
                        @elseif ($go)
                            <div class="upd-versions">
                                <div class="upd-ver">
                                    <span>Agent fordítása</span>
                                    <strong class="mono">{{ $goInstalled !== '' ? 'Go '.$goInstalled : '—' }}</strong>
                                </div>
                                <div class="upd-ver">
                                    <span>Támogatott Go</span>
                                    @if (! $goReachable)
                                        <strong class="upd-unreachable">nem ellenőrizhető</strong>
                                    @else
                                        <strong class="mono">{{ $goLatest !== '' ? 'Go '.$goLatest : '—' }}</strong>
                                        @if (count($goSupported) > 0)
                                            <small class="upd-date">Támogatott: {{ implode(', ', $goSupported) }}</small>
                                        @endif
                                    @endif
                                </div>
                            </div>
                            <div class="upd-app-foot">
                                @if ($goOutdated)
                                    <p class="upd-app-error"><strong>Teendő:</strong> frissítsd a Go-t a szerveren, majd fordítsd újra az agentet (DokyPanel frissítés vagy a telepítő agent szakasza). A panel ezt nem frissíti automatikusan.</p>
                                @endif
                                <details class="upd-details">
                                    <summary>Miért számít a Go verzió?</summary>
                                    <p>Az agentet ezzel a Go verzióval fordították. A Go hivatalosan az utolsó két ágat támogatja; ha a beépített verzió elavult, hiányozhatnak a Go standard könyvtárának biztonsági javításai. A panel csak jelez, a Go telepítését nem módosítja.</p>
                                </details>
                            </div>
                        @else
                            <p class="upd-app-error">A Go állapota nem érhető el.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <details class="card fold-card">
            <summary>
                <div class="fold-main">
                    <div class="card-title"><svg class="ic"><use href="#i-refresh"></use></svg>Frissítési útmutató</div>
                    <div class="card-sub">Mi történik automatikusan, mihez kell gombnyomás, és mi kézi teendő</div>
                </div>
                <div class="fold-side">
                    <svg class="ic fold-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
                </div>
            </summary>
            <div class="card-body tight">
                <div class="check-row">
                    <svg class="ic check-ok"><use href="#i-check"></use></svg>
                    <div class="grow">
                        <div class="check-title">Automatikus</div>
                        <div class="check-desc">A Debian, a PHP és a Rspamd biztonsági frissítéseit az unattended-upgrades telepíti. A napi karbantartás frissíti a csomagokat, valamint a phpMyAdmin és a Roundcube azonos főverziós kiadásait. A tanúsítványokat a certbot újítja, a napi mentés automatikus.</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic check-info"><use href="#i-refresh"></use></svg>
                    <div class="grow">
                        <div class="check-title">A panelről indítható</div>
                        <div class="check-desc">A maradék csomagfrissítések a Frissítések kártyán, a DokyPanel frissítése a saját kártyáján, a phpMyAdmin és a Roundcube azonos főverziós frissítése pedig szintén a saját kártyáján indítható. A DokyPanel frissítése hozza a Laravelt és a panel függőségeit is. Mindegyik mentést készít, és hiba esetén visszaállít.</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic check-info"><use href="#i-terminal"></use></svg>
                    <div class="grow">
                        <div class="check-title">Kézi teendő</div>
                        <div class="check-desc">A Go frissítése és az agent újrafordítása (a Go kártya jelzi), a phpMyAdmin vagy a Roundcube új főverziója, valamint a saját weboldalad, CMS-ed és egyéb PHP-alkalmazásaid frissítése.</div>
                    </div>
                </div>
                <div class="check-row">
                    <svg class="ic check-info"><use href="#i-zap"></use></svg>
                    <div class="grow">
                        <div class="check-title">Újraindítás</div>
                        <div class="check-desc">Ha egy frissítés után újraindítás szükséges, a panel jelzi. A szerver soha nem indul újra magától; az újraindítás a Rendszerállapot oldalról indítható.</div>
                    </div>
                </div>
            </div>
        </details>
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
        <details class="card fold-card">
            <summary>
                <div class="fold-main">
                    <div class="card-title">Fájlrendszer és útvonalak</div>
                    <div class="card-sub">Fontosabb mappák, ahol a fájlokat találod</div>
                </div>
                <div class="fold-side">
                    <span class="icon-chip blue"><svg class="ic"><use href="#i-folder"></use></svg></span>
                    <svg class="ic fold-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
                </div>
            </summary>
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
        </details>
    </div>
</div>
@endif
@endsection
