@extends('layouts.app')
@section('title', 'Karbantartás')
@section('subtitle', 'Automatikus frissítések, előzmények és beállítások')

@php
    use App\Support\Format;

    $fmtDate = fn ($iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->timezone('Europe/Budapest')->format('Y. m. d. H:i') : '—';
    $lastAt = $last ? ($last['finished'] ?? ($last['started'] ?? null)) : null;
    $lastOk = $last && ! empty($last['ok']);
    $lastProblems = $last ? (array) ($last['problems'] ?? []) : [];
    $lastWarning = $lastOk && count($lastProblems) > 0;
    $heldBack = (array) ($updates['held_back'] ?? []);
    $pendingTotal = (int) ($updates['total'] ?? 0);
@endphp

@section('content')
@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@else
@if ($job && ! empty($job['running']))
    <div class="alert info" role="status" data-job-poll="{{ route('system.updates.status') }}">
        <svg class="ic"><use href="#i-refresh"></use></svg>
        <div>
            @if (($job['kind'] ?? '') === 'maintenance')
                <strong>Karbantartás folyamatban…</strong>
            @else
                <strong>Frissítés folyamatban…</strong>
            @endif
            <span data-job-elapsed>Az oldal automatikusan frissül, amikor elkészült.</span>
            (kezdve: {{ \Illuminate\Support\Carbon::parse($job['started'])->timezone('Europe/Budapest')->format('H:i:s') }})
        </div>
    </div>
@endif

<div class="grid-main top">
    <div class="stack">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Automatikus karbantartás</div>
                    <div class="card-sub">Naponta egyszer, a megadott időpontban: mentés → csomagfrissítés → phpMyAdmin → Roundcube → ellenőrzés → e-mail</div>
                </div>
                <span class="icon-chip teal"><svg class="ic"><use href="#i-wrench"></use></svg></span>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('maintenance.save') }}" autocomplete="off">
                    @csrf
                    <div class="field">
                        <label class="check"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', ! empty($config['enabled'])))> Automatikus karbantartás bekapcsolva</label>
                        <span class="hint">Ha ki van kapcsolva, az ütemezett futás kimarad; a „Karbantartás futtatása most” gomb olyankor is működik.</span>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="time">Időpont (óra:perc)</label>
                            <input id="time" name="time" type="time" class="input" value="{{ old('time', $config['time'] ?? '03:30') }}" required pattern="[0-9]{2}:[0-9]{2}">
                            @error('time') <span class="error-text">{{ $message }}</span> @enderror
                            <span class="hint">A napi biztonsági mentés 02:00-kor fut, utána ajánlott (pl. 03:30).</span>
                        </div>
                        <div class="field">
                            <label for="notify_mode">Értesítés</label>
                            <select id="notify_mode" name="notify_mode" class="input">
                                <option value="changes" @selected(old('notify_mode', $config['notify_mode'] ?? 'changes') === 'changes')>Csak változás vagy hiba esetén</option>
                                <option value="always" @selected(old('notify_mode', $config['notify_mode'] ?? 'changes') === 'always')>Minden futásról</option>
                            </select>
                            @error('notify_mode') <span class="error-text">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    <div class="field">
                        <label for="notify_email">Értesítési e-mail cím</label>
                        <input id="notify_email" name="notify_email" type="email" class="input" value="{{ old('notify_email', $config['notify_email'] ?? '') }}" placeholder="pl. admin@pelda.hu" maxlength="190">
                        @error('notify_email') <span class="error-text">{{ $message }}</span> @enderror
                        <span class="hint">A riport a szerver saját Postfixén keresztül megy ki. Ha üresen hagyod, nem küld e-mailt (az eredmény a panelen és a naplóban akkor is látszik).</span>
                    </div>
                    <div class="field">
                        <label class="check"><input type="checkbox" name="phpmyadmin_auto" value="1" @checked(old('phpmyadmin_auto', ! empty($config['phpmyadmin_auto'])))> phpMyAdmin automatikus frissítése (csak 5.x-en belül)</label>
                        <span class="hint">SHA256 ellenőrzéssel, a jelenlegi verzió mentésével és automatikus visszaállítással, ha az utóellenőrzés hibát jelez. Újabb főverzió (pl. 6.x) csak jelzés.</span>
                    </div>
                    <div class="field">
                        <label class="check"><input type="checkbox" name="roundcube_auto" value="1" @checked(old('roundcube_auto', ! empty($config['roundcube_auto'])))> Roundcube automatikus frissítése (csak 1.7.x-en belül)</label>
                        <span class="hint">SHA256 ellenőrzéssel, a fájlok és a webmail adatbázis mentésével és automatikus visszaállítással, ha az utóellenőrzés hibát jelez. Újabb főverzió (pl. 1.8) csak jelzés.</span>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn primary">Beállítások mentése</button>
                    </div>
                </form>

                <div class="divider"></div>
                <div class="btn-row">
                    <form method="POST" action="{{ route('maintenance.run') }}" class="inline-form" data-submit-once data-confirm="Biztosan lefuttatod most a karbantartást? Mentés → csomagfrissítés → phpMyAdmin → Roundcube → ellenőrzés. A rendszer nem indul újra magától.">
                        @csrf
                        <button type="submit" class="btn"><svg class="ic"><use href="#i-refresh"></use></svg>Karbantartás futtatása most</button>
                    </form>
                    <form method="POST" action="{{ route('maintenance.test_email') }}" class="inline-form" data-submit-once>
                        @csrf
                        <button type="submit" class="btn"><svg class="ic"><use href="#i-mail"></use></svg>Teszt e-mail küldése</button>
                    </form>
                </div>
                <p class="note mt-2 mb-0">A karbantartás a szerveren fut (nem a böngészőben), az oldal csak az állapotát kíséri. A rendszer soha nem indul újra magától; ha kernel miatt szükséges, a <a class="link" href="{{ route('system.index') }}">Rendszerállapot</a> oldalon jelenik meg az „Újraindítás most” gomb. A teszt e-mail a mentett címre megy.</p>
            </div>
        </div>

        <div class="card table-card">
            <div class="card-head">
                <div>
                    <div class="card-title">Előzmények</div>
                    <div class="card-sub">Az utolsó {{ count($history) }} karbantartás (legfeljebb 30) · naplók: /var/log/dokypanel/updates/</div>
                </div>
                <span class="icon-chip blue"><svg class="ic"><use href="#i-file"></use></svg></span>
            </div>
            @if (count($history) === 0)
                <div class="card-body">
                    <p class="note mt-0">Még nem futott karbantartás. Az első automatikus futás a következő időpontban lesz, vagy indítsd el most a fenti gombbal.</p>
                </div>
            @else
                <div class="table-scroll">
                    <table>
                        <thead>
                            <tr><th>Időpont</th><th>Indította</th><th>Eredmény</th><th>Részletek</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($history as $run)
                                @php
                                    $rOk = ! empty($run['ok']);
                                    $rProblems = (array) ($run['problems'] ?? []);
                                    $rWarning = $rOk && count($rProblems) > 0;
                                    $rPma = is_array($run['phpmyadmin'] ?? null) ? $run['phpmyadmin'] : null;
                                    $rRc = is_array($run['roundcube'] ?? null) ? $run['roundcube'] : null;
                                @endphp
                                <tr>
                                    <td class="cell-main">
                                        <div class="domain-name">{{ $fmtDate($run['finished'] ?? ($run['started'] ?? null)) }}</div>
                                        <div class="domain-path">{{ $run['id'] ?? '' }} · {{ (int) ($run['duration_sec'] ?? 0) }} mp</div>
                                    </td>
                                    <td data-label="Indította">
                                        <span class="badge {{ ($run['trigger'] ?? '') === 'manual' ? 'blue' : 'gray' }}">{{ ($run['trigger'] ?? '') === 'manual' ? 'Kézi' : 'Automatikus' }}</span>
                                    </td>
                                    <td data-label="Eredmény">
                                        @if (! $rOk)
                                            <span class="badge red">Hiba</span>
                                        @elseif ($rWarning)
                                            <span class="badge amber">Figyelmeztetés</span>
                                        @else
                                            <span class="badge green"><span class="dot"></span>Rendben</span>
                                        @endif
                                    </td>
                                    <td data-label="Részletek">
                                        <div class="text-sm">
                                            @if (! empty($run['error']))
                                                <div class="trend-warn break"><strong>Hiba:</strong> {{ $run['error'] }}</div>
                                            @endif
                                            @if (($run['upgraded_count'] ?? 0) > 0)
                                                <div>{{ (int) $run['upgraded_count'] }} csomag frissítve @if (($run['added_count'] ?? 0) > 0) · {{ (int) $run['added_count'] }} új @endif</div>
                                            @elseif ($rOk)
                                                <div class="muted">Nem volt csomagfrissítés</div>
                                            @endif
                                            @if ($rPma)
                                                @if (! empty($rPma['changed']))
                                                    <div>phpMyAdmin: {{ $rPma['previous'] ?? '?' }} → {{ $rPma['installed'] ?? '?' }}</div>
                                                @elseif (! empty($rPma['error']))
                                                    <div class="trend-warn break">phpMyAdmin: {{ $rPma['error'] }}</div>
                                                @endif
                                            @endif
                                            @if ($rRc)
                                                @if (! empty($rRc['changed']))
                                                    <div>Roundcube: {{ $rRc['previous'] ?? '?' }} → {{ $rRc['installed'] ?? '?' }}</div>
                                                @elseif (! empty($rRc['error']))
                                                    <div class="trend-warn break">Roundcube: {{ $rRc['error'] }}</div>
                                                @endif
                                            @endif
                                            @foreach ((array) ($run['notices'] ?? []) as $notice)
                                                <div class="muted break">{{ $notice }}</div>
                                            @endforeach
                                            @foreach ($rProblems as $problem)
                                                <div class="trend-warn break">{{ $problem }}</div>
                                            @endforeach
                                            @if (! empty($run['reboot_required']))
                                                <div class="trend-warn">Újraindítás szükséges (kézi)</div>
                                            @endif
                                            @if (! empty($run['held_back']))
                                                <div class="muted break">Visszatartva: {{ implode(', ', (array) $run['held_back']) }}</div>
                                            @endif
                                            @if (! empty($run['email_sent']))
                                                <div class="muted">E-mail értesítés elküldve</div>
                                            @elseif (! empty($run['email_error']))
                                                <div class="trend-warn break">E-mail hiba: {{ $run['email_error'] }}</div>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Állapot</div>
                    <div class="card-sub">Ütemezés és utolsó futás</div>
                </div>
                <span class="icon-chip green"><svg class="ic"><use href="#i-clock"></use></svg></span>
            </div>
            <div class="card-body tight">
                <div class="kv">
                    <span class="k">Automatikus karbantartás</span>
                    <span class="v">
                        @if (! empty($config['enabled']))
                            <span class="badge green"><span class="dot"></span>Bekapcsolva</span>
                        @else
                            <span class="badge gray">Kikapcsolva</span>
                        @endif
                    </span>
                </div>
                <div class="kv"><span class="k">Következő futás</span><span class="v">{{ $nextRun ? $nextRun->format('Y. m. d. H:i') : '—' }}</span></div>
                <div class="kv">
                    <span class="k">Ütemező (timer)</span>
                    <span class="v">
                        @if (($timer ?? '') === 'active')
                            <span class="badge green"><span class="dot"></span>Aktív</span>
                        @elseif (($timer ?? '') === 'inactive')
                            <span class="badge red">Nem aktív</span>
                        @else
                            <span class="badge gray">{{ $timer ?: 'ismeretlen' }}</span>
                        @endif
                    </span>
                </div>
                <div class="kv">
                    <span class="k">Utolsó futás</span>
                    <span class="v">
                        @if ($last)
                            {{ $fmtDate($lastAt) }} <span class="muted">({{ Format::ago($lastAt ? \Illuminate\Support\Carbon::parse($lastAt) : null) }})</span>
                        @else
                            még nem volt
                        @endif
                    </span>
                </div>
                <div class="kv">
                    <span class="k">Utolsó eredmény</span>
                    <span class="v">
                        @if (! $last)
                            —
                        @elseif (! $lastOk)
                            <span class="badge red">Hiba</span>
                        @elseif ($lastWarning)
                            <span class="badge amber">Figyelmeztetés</span>
                        @else
                            <span class="badge green"><span class="dot"></span>Rendben</span>
                        @endif
                    </span>
                </div>
                <div class="kv"><span class="k">Elérhető csomagfrissítés most</span><span class="v">{{ $updates === null ? '—' : $pendingTotal.' csomag' }}</span></div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title">Visszatartott csomagok</div>
                    <div class="card-sub">Amiket az apt upgrade nem telepít magától</div>
                </div>
                <span class="icon-chip amber"><svg class="ic"><use href="#i-alert"></use></svg></span>
            </div>
            <div class="card-body tight">
                @if ($updates === null)
                    <p class="note mt-0">A csomagállapot most nem kérdezhető le.</p>
                @elseif (count($heldBack) === 0)
                    <p class="note mt-0">Nincs visszatartott csomag.</p>
                @else
                    <div class="badge-list">
                        @foreach ($heldBack as $pkg)
                            <span class="badge amber mono">{{ $pkg }}</span>
                        @endforeach
                    </div>
                    <p class="note mt-2 mb-0">Ezeket az <span class="mono">apt-get upgrade</span> nem telepíti magától (pl. új függőség vagy csomageltávolítás kellene hozzá). A karbantartás soha nem futtat <span class="mono">dist-upgrade</span>-et – ha telepíteni szeretnéd őket, tudatosan, SSH-ból: <span class="mono">apt-get dist-upgrade</span>.</p>
                @endif
                <p class="note mt-2 mb-0"><a class="link" href="{{ route('system.index') }}">Rendszerállapot és kézi frissítés <svg class="ic ic-sm"><use href="#i-arrow"></use></svg></a></p>
            </div>
        </div>
    </div>
</div>
@endif
@endsection
