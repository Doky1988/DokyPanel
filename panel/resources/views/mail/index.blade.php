@extends('layouts.app')
@section('title', 'Levelezés')
@section('subtitle', $domains->count().' domain · '.$domains->sum('mailboxes_count').' postafiók · '.$domains->sum('aliases_count').' alias')

@section('content')
@php
    $openNewMailDomain = $errors->any() || old('domain') !== null;
@endphp

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Levelezési domainek</span><span class="icon-chip blue"><svg class="ic"><use href="#i-mail"></use></svg></span></div>
        <div class="kpi-value">{{ $domains->count() }}</div>
        <div class="kpi-foot">virtuális domainek a Postfix/Dovecot párosban</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Postafiókok</span><span class="icon-chip teal"><svg class="ic"><use href="#i-user"></use></svg></span></div>
        <div class="kpi-value">{{ $domains->sum('mailboxes_count') }}</div>
        <div class="kpi-foot">IMAP / POP3 / SMTP hitelesítés, kvótával</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Aliasok</span><span class="icon-chip violet"><svg class="ic"><use href="#i-folder"></use></svg></span></div>
        <div class="kpi-value">{{ $domains->sum('aliases_count') }}</div>
        <div class="kpi-foot">továbbítás és catch-all (@domain)</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Levélqueue</span><span class="icon-chip amber"><svg class="ic"><use href="#i-arrow"></use></svg></span></div>
        <div class="kpi-value">{{ $queue === null ? '—' : $queue }}</div>
        <div class="kpi-foot">{{ $queue === null ? 'az agent nem érhető el' : 'várakozó levél a Postfix queue-ban' }}</div>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-mail"></use></svg>Levelezési domainek</div>
            <div class="card-sub">Minden domain saját DKIM kulccsal; a postafiókok és aliasok a panel adatbázisából élnek</div>
        </div>
        <div class="grow"></div>
        <button type="button" class="btn primary" data-sheet-open="mail-domain-new" aria-haspopup="dialog" aria-controls="mail-domain-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új levelezési domain
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Domain</th><th>Postafiókok</th><th>Aliasok</th><th>DKIM</th><th>Létrehozva</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($domains as $d)
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-blue"><svg class="ic"><use href="#i-mail"></use></svg></span>
                                <div>
                                    <div class="domain-name"><a href="{{ route('mail.show', $d) }}">{{ $d->domain }}</a></div>
                                    <div class="domain-path">MX: {{ $d->mailHost() }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Postafiókok"><span class="badge gray">{{ $d->mailboxes_count }} postafiók</span></td>
                        <td data-label="Aliasok"><span class="badge gray">{{ $d->aliases_count }} alias</span></td>
                        <td data-label="DKIM">
                            @if ($d->dkim_public)
                                <span class="badge green"><svg class="ic"><use href="#i-lock"></use></svg>DKIM kész</span>
                            @else
                                <span class="badge gray">nincs</span>
                            @endif
                        </td>
                        <td data-label="Létrehozva">{{ $d->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</td>
                        <td data-label="">
                            <div class="row-actions">
                                <a class="icon-action" href="{{ route('mail.show', $d) }}" title="Megnyitás" aria-label="Megnyitás"><svg class="ic"><use href="#i-external"></use></svg></a>
                                <form method="POST" action="{{ route('mail.destroy', $d) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $d->domain }} levelezési domaint? A DKIM kulcs és a domainhez tartozó levéltár is törlődik.">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="note">Még nincs levelezési domain. Hozz létre egyet az „Új levelezési domain” gombbal: a panel legenerálja a DKIM kulcsot, és megmutatja, milyen DNS rekordokra van szükség az MX, SPF, DKIM és DMARC működéséhez.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <div class="card-title">Levelezési szerver</div>
            <div class="card-sub">Postfix (SMTP) + Dovecot (IMAP/POP3/LMTP) + Rspamd (spam, DKIM) + ClamAV (vírus)</div>
        </div>
        <span class="icon-chip green"><svg class="ic"><use href="#i-server"></use></svg></span>
    </div>
    <div class="card-body tight">
        <div class="kv"><span class="k">SMTP (bejövő)</span><span class="v mono">{{ $domains->first()?->mailHost() ?? 'mail.'.config('dokypanel.server_hostname') }} · 25</span></div>
        <div class="kv"><span class="k">SMTP submission (hitelesített)</span><span class="v mono">587 (STARTTLS) · 465 (TLS)</span></div>
        <div class="kv"><span class="k">IMAP / POP3</span><span class="v mono">993 / 995 (TLS) · 143 / 110 (STARTTLS)</span></div>
        <div class="kv"><span class="k">Webmail</span><span class="v"><a class="link" href="https://mail.{{ config('dokypanel.server_hostname') }}/" target="_blank" rel="noopener">https://mail.{{ config('dokypanel.server_hostname') }}/</a></span></div>
    </div>
</div>

<x-sheet id="mail-domain-new" title="Új levelezési domain" subtitle="Levelezési domain és DKIM kulcs létrehozása" icon="i-mail" :open="$openNewMailDomain">
    <form method="POST" action="{{ route('mail.store') }}" data-submit-once autocomplete="off">
        @csrf
        <div class="field">
            <label for="domain">Domain</label>
            <input id="domain" name="domain" type="text" class="input" value="{{ old('domain') }}" placeholder="pelda.hu" required maxlength="253" autocapitalize="off" spellcheck="false" data-sheet-autofocus>
            @error('domain') <span class="error-text">{{ $message }}</span> @enderror
            <span class="hint">A weboldal domainje és a levelezési domain lehet ugyanaz (pl. pelda.hu). A domain MX rekordjának a <span class="mono">{{ $mailHost }}</span> hosztra kell mutatnia @if ($serverIp) (A rekord: {{ $serverIp }})@endif.</span>
        </div>
        @if ($sites->isNotEmpty())
            <div class="field">
                <span class="label">Weboldalak a szerveren</span>
                <span class="hint">Már létező weboldalak: {{ $sites->implode(', ') }}. Ha ezek egyikét használod, a domain már a szerverre mutat – csak az MX és a TXT rekordokat kell felvenni.</span>
            </div>
        @endif
        <div class="alert info">
            <svg class="ic"><use href="#i-alert"></use></svg>
            <div>
                A létrehozás után a domain adatlapján látod a <strong>DNS ellenőrzést</strong> és a felvenni szükséges rekordokat (MX, SPF, DKIM, DMARC) a másolás gombbal.
                Ha a domain a panel BIND zónáiban van, azokat a panel automatikusan be is írja; külső DNS-nél (pl. Hetzner) neked kell felvenned.
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Domain létrehozása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
    </form>
</x-sheet>
@endsection
