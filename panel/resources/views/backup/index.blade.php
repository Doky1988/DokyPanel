@extends('layouts.app')
@section('title', 'Biztonsági mentés')
@section('subtitle', count($backups).' mentés · megőrzés: utolsó '.$keep.' · napi mentés 02:00-kor')

@php
    use App\Support\Format;
    $last = $backups[0] ?? null;
    $partLabels = $parts;
@endphp

@section('content')
@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@endif

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Mentések</span><span class="icon-chip teal"><svg class="ic"><use href="#i-archive"></use></svg></span></div>
        <div class="kpi-value">{{ count($backups) }}</div>
        <div class="kpi-foot">az utolsó {{ $keep }} mentés megőrzése</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Utolsó mentés</span><span class="icon-chip blue"><svg class="ic"><use href="#i-clock"></use></svg></span></div>
        <div class="kpi-value is-text">{{ $last ? \Illuminate\Support\Carbon::createFromFormat('Ymd-His', $last['id'])->format('Y. m. d. H:i') : '—' }}</div>
        <div class="kpi-foot">{{ $last ? Format::bytes((int) $last['size_bytes']) : 'még nincs mentés' }}</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Összméret</span><span class="icon-chip violet"><svg class="ic"><use href="#i-drive"></use></svg></span></div>
        <div class="kpi-value">{{ Format::bytes($totalSize) }}</div>
        <div class="kpi-foot">/var/backups/<wbr>dokypanel</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Automatikus mentés</span><span class="icon-chip green"><svg class="ic"><use href="#i-refresh"></use></svg></span></div>
        <div class="kpi-value is-text">Napi 02:00</div>
        <div class="kpi-foot">systemd timer · helyi mentés</div>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-archive"></use></svg>Biztonsági mentések</div>
            <div class="card-sub">Adatbázisok, weboldalak, levelezés és a szolgáltatások konfigurációi · csak root olvashatja</div>
        </div>
        <div class="grow"></div>
        <form method="POST" action="{{ route('backup.run') }}" class="inline-form" data-submit-once data-confirm="Biztonsági mentés indítása most? A művelet a szerver terhelésétől függően több percig is tarthat.">
            @csrf
            <button type="submit" class="btn primary"><svg class="ic"><use href="#i-archive"></use></svg>Mentés indítása most</button>
        </form>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Mentés</th><th>Részek</th><th>Méret</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($backups as $b)
                    @php $dt = \Illuminate\Support\Carbon::createFromFormat('Ymd-His', $b['id']); @endphp
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-teal"><svg class="ic"><use href="#i-archive"></use></svg></span>
                                <div>
                                    <div class="domain-name">{{ $dt->format('Y. m. d. H:i:s') }}</div>
                                    <div class="domain-path">{{ $b['id'] }}{{ $loop->first ? ' · legutóbbi' : '' }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Részek">
                            <span class="badge-list">
                            @foreach (($b['parts'] ?? []) as $p)
                                <span class="badge gray">{{ $partLabels[$p] ?? $p }}</span>
                            @endforeach
                            </span>
                        </td>
                        <td data-label="Méret"><span class="badge blue">{{ Format::bytes((int) $b['size_bytes']) }}</span></td>
                        <td class="cell-restore" data-label="">
                            <div class="row-actions top">
                                <form method="POST" action="{{ route('backup.destroy', $b['id']) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $b['id'] }} mentést?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                            @php
                                $restoreError = $errors->has('parts') && old('backup_id') === $b['id'];
                            @endphp
                            <details class="restore"{{ $restoreError ? ' open' : '' }}>
                                <summary>Visszaállítás ebből a mentésből</summary>
                                <form method="POST" action="{{ route('backup.restore', $b['id']) }}" class="restore-box" data-submit-once data-confirm="Biztosan visszaállítod a kiválasztott részeket a(z) {{ $b['id'] }} mentésből? A visszaállítás felülírja az aktuális adatokat (előtte automatikus biztonsági mentés készül).">
                                    @csrf
                                    <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                                    <span class="hint strong">Mit állítsunk vissza?</span>
                                    @if ($restoreError)
                                        <span class="error-text" role="alert">{{ $errors->first('parts') }}</span>
                                    @endif
                                    <div class="check-list">
                                        @foreach (($b['parts'] ?? []) as $p)
                                            <label class="check"><input type="checkbox" name="parts[]" value="{{ $p }}" @checked($restoreError && in_array($p, (array) old('parts', []), true))> {{ $partLabels[$p] ?? $p }}</label>
                                        @endforeach
                                    </div>
                                    <span class="hint">Visszaállítás előtt a jelenlegi állapotról is készül egy mentés.</span>
                                    <button type="submit" class="btn danger sm">Visszaállítás</button>
                                </form>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4"><div class="note">Még nincs biztonsági mentés. Az első mentés a „Mentés indítása most” gombbal készíthető el, utána a napi automatikus mentés 02:00-kor fut.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ count($backups) }} mentés · {{ Format::bytes($totalSize) }}</span>
        <span>Hely: /var/backups/dokypanel · offsite mentés nincs beállítva</span>
    </div>
</div>

<p class="note">A mentés tartalma: <strong>adatbázisok</strong> (minden MariaDB adatbázis, rutinokkal és triggerekkel), <strong>weboldalak</strong> (/var/www), <strong>levelezés</strong> (/var/vmail) és <strong>konfigurációk</strong> (/etc Apache, BIND, PHP, Postfix, Dovecot, Rspamd, Roundcube, ProFTPD, Let’s Encrypt, DokyPanel, fail2ban beállításai). A mentések a szerver lemezén, csak root számára olvashatóan tárolódnak. Külső (offsite) másolat később rclone/restic alapon adható hozzá.</p>
@endsection
