@extends('layouts.app')
@section('title', $domain->domain)
@section('subtitle', 'Levelezés · '.$domain->mailboxes->count().' postafiók · '.$domain->aliases->count().' alias')

@section('content')
@php
    $allOk = ! in_array(false, $checks, true);
    $aliasErrors = $errors->hasAny(['source', 'destination']);
    $openAlias = $aliasErrors || old('source') !== null || old('destination') !== null;
    $mailboxErrors = $errors->hasAny(['local_part', 'quota_mb', 'password', 'name']);
    $openMailbox = ! $openAlias && ($mailboxErrors || old('local_part') !== null || old('quota_mb') !== null || old('password') !== null || old('name') !== null);
@endphp
<div class="crumbs">
    <a href="{{ route('mail.index') }}">Levelezés</a><span>›</span><span>{{ $domain->domain }}</span>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-shield-check"></use></svg>DNS ellenőrzés</div>
            <div class="card-sub">A nyilvános DNS-ből ellenőrizve · a levélkézbesítéshez (Gmail, Outlook) ezeknek rendben kell lenniük</div>
        </div>
        <span class="badge {{ $allOk ? 'green' : 'amber' }}"><span class="dot"></span>{{ $allOk ? 'Minden rendben' : 'Hiányzó rekordok' }}</span>
    </div>
    <div class="card-body">
        <div class="grid-half">
            <div class="ns-box">
                <div class="kv"><span class="k">MX rekord ({{ $domain->domain }})</span><span class="v">{!! $checks['mx'] ? '<span class="badge green">Rendben</span>' : '<span class="badge red">Hiányzik</span>' !!}</span></div>
                <div class="kv"><span class="k">SPF (TXT)</span><span class="v">{!! $checks['spf'] ? '<span class="badge green">Rendben</span>' : '<span class="badge red">Hiányzik</span>' !!}</span></div>
                <div class="kv"><span class="k">DKIM ({{ $domain->dkimName() }})</span><span class="v">{!! $checks['dkim'] ? '<span class="badge green">Rendben</span>' : '<span class="badge red">Hiányzik</span>' !!}</span></div>
                <div class="kv"><span class="k">DMARC (_dmarc)</span><span class="v">{!! $checks['dmarc'] ? '<span class="badge green">Rendben</span>' : '<span class="badge red">Hiányzik</span>' !!}</span></div>
                <div class="kv"><span class="k">PTR ({{ $serverIp ?: 'szerver IP' }})</span><span class="v">{!! $checks['ptr'] ? '<span class="badge green">Rendben</span>' : '<span class="badge red">Ellenőrizd</span>' !!}</span></div>
            </div>
            <div class="ns-box">
                <span class="muted">Hova kell felvenni?</span>
                @if ($useBind)
                    <span>Ez a domain a panel <strong>BIND zónájában</strong> van ({{ $zone->domain }}), és a nyilvános névkiszolgálói is a szerverre mutatnak ({{ implode(', ', $publicNs) }}). A hiányzó rekordokat a „BIND zóna frissítése” gombbal egy kattintással beírhatod.</span>
                    <form method="POST" action="{{ route('mail.dns.sync', $domain) }}" class="mt-1" data-submit-once>
                        @csrf
                        <button type="submit" class="btn sm"><svg class="ic"><use href="#i-refresh"></use></svg>BIND zóna frissítése</button>
                    </form>
                @elseif ($zone)
                    <span>Ez a domain <strong>külső DNS-szolgáltatónál</strong> van: a nyilvános névkiszolgálók {{ count($publicNs) ? implode(', ', $publicNs) : 'nem a szerverre mutatnak' }}. A szükséges rekordokat ott kell felvenned – a panel BIND zónája ({{ $zone->domain }}) ehhez nem elég, mert a nyilvános DNS-t nem ez szolgálja ki.</span>
                    <form method="POST" action="{{ route('mail.dns.sync', $domain) }}" class="mt-1" data-submit-once>
                        @csrf
                        <button type="submit" class="btn sm"><svg class="ic"><use href="#i-refresh"></use></svg>BIND zóna frissítése</button>
                    </form>
                    <span class="note">A gomb csak a szerver helyi BIND zónáját frissíti (későbbi átálláshoz); a nyilvános DNS-t a külső szolgáltatónál kell módosítani.</span>
                @else
                    <span>Ez a domain <strong>külső DNS-szolgáltatónál</strong> van ({{ count($publicNs) ? implode(', ', $publicNs) : 'pl. Hetzner DNS, Cloudflare' }}). A jobb oldali táblázatban látható rekordokat ott kell felvenned – a BIND zóna ehhez nem kell.</span>
                @endif
            </div>
        </div>

        <div class="divider"></div>
        <div class="card-title mb-2">Szükséges DNS rekordok</div>
        <div class="table-scroll">
            <table class="table-wide dns-records">
                <thead><tr><th>Típus</th><th>Név</th><th>Érték</th><th></th></tr></thead>
                <tbody>
                    @foreach ($records as $i => $rec)
                        <tr>
                            <td data-label="Típus"><span class="badge {{ $rec['type'] === 'MX' ? 'blue' : 'violet' }}">{{ $rec['type'] }}</span></td>
                            <td class="mono break" data-label="Név">{!! str_replace('.', '.<wbr>', e($rec['name'])) !!}</td>
                            <td class="mono break-any" data-label="Érték" id="dnsrec-{{ $i }}">{{ $rec['type'] === 'MX' ? ($rec['priority'] ?? 10).' '.$rec['value'] : $rec['value'] }}</td>
                            <td data-label="">
                                <button type="button" class="icon-action" data-copy="dnsrec-{{ $i }}" title="Érték másolása" aria-label="Érték másolása"><svg class="ic"><use href="#i-copy"></use></svg></button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="note mt-2 mb-0">A DKIM rekord értéke a domain létrehozásakor generált nyilvános kulcs. Ha a DNS-szolgáltató a hosszú TXT rekordot több részletre bontja, az rendben van – a teljes értéket egyben kell megadni.</p>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-user"></use></svg>Postafiókok</div>
            <div class="card-sub">Bejelentkezés: IMAP/POP3 vagy a webmail · SMTP hitelesítés ugyanezzel a jelszóval</div>
        </div>
        <div class="grow"></div>
        <a class="btn" href="https://mail.{{ config('dokypanel.server_hostname') }}/" target="_blank" rel="noopener"><svg class="ic"><use href="#i-external"></use></svg>Webmail megnyitása</a>
        <button type="button" class="btn primary" data-sheet-open="mail-mailbox-new" aria-haspopup="dialog" aria-controls="mail-mailbox-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új postafiók
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>E-mail cím</th><th>Név</th><th>Kvóta</th><th>Státusz</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($domain->mailboxes as $mb)
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-blue">{{ mb_strtoupper(mb_substr($mb->local_part, 0, 1)) }}</span>
                                <div>
                                    <div class="domain-name mono">{{ $mb->email }}</div>
                                    <div class="domain-path">/var/vmail/{{ $domain->domain }}/{{ $mb->local_part }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Név">{{ $mb->name ?: '—' }}</td>
                        <td data-label="Kvóta"><span class="badge gray">{{ number_format($mb->quota_mb, 0, ',', ' ') }} MB</span></td>
                        <td data-label="Státusz">
                            <span class="cell-value">
                                <span class="badge {{ $mb->active ? 'green' : 'amber' }}"><span class="dot"></span>{{ $mb->active ? 'Aktív' : 'Letiltva' }}</span>
                                @if ($mb->autoresponder_enabled)
                                    <span class="badge violet">Automatikus válasz</span>
                                @endif
                            </span>
                        </td>
                        <td data-label="">
                            <div class="row-actions">
                                <a class="icon-action" href="{{ route('mail.mailboxes.edit', [$domain, $mb]) }}" title="Szerkesztés" aria-label="Szerkesztés"><svg class="ic"><use href="#i-gear"></use></svg></a>
                                <form method="POST" action="{{ route('mail.mailboxes.destroy', [$domain, $mb]) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $mb->email }} postafiókot, az összes levelét és a webmail-beállításait? Ez nem visszavonható.">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5"><div class="note">Még nincs postafiók ezen a domainen. Hozz létre egyet az „Új postafiók” gombbal.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-folder"></use></svg>Aliasok és továbbítások</div>
            <div class="card-sub">Pl. info → admin@, vagy @domain catch-all → egy postafiók</div>
        </div>
        <div class="grow"></div>
        <button type="button" class="btn primary" data-sheet-open="mail-alias-new" aria-haspopup="dialog" aria-controls="mail-alias-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új alias
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead><tr><th>Forrás</th><th>Cél</th><th></th></tr></thead>
            <tbody>
                @forelse ($domain->aliases as $alias)
                    <tr>
                        <td class="mono break" data-label="Forrás">{!! str_replace('@', '@<wbr>', e($alias->source)) !!}</td>
                        <td class="mono break" data-label="Cél">{!! str_replace('@', '@<wbr>', e($alias->destination)) !!}</td>
                        <td data-label="">
                            <div class="row-actions">
                                <form method="POST" action="{{ route('mail.aliases.destroy', [$domain, $alias]) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $alias->source }} aliast?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3"><div class="note">Még nincs alias. Hozz létre egyet az „Új alias” gombbal.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ $domain->aliases->count() }} alias</span>
        <span>A catch-all ({{ '@'.$domain->domain }}) a nem létező címekre érkező leveleket továbbítja</span>
    </div>
</div>

<div class="card danger-zone">
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-alert"></use></svg>Levelezési domain törlése</div>
            <div class="card-sub">Törli a DKIM kulcsot, a Rspamd bejegyzést és a domain teljes levéltárát. Csak akkor lehetséges, ha már nincs postafiók.</div>
        </div>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('mail.destroy', $domain) }}" data-confirm="Biztosan törlöd a(z) {{ $domain->domain }} levelezési domaint? Ez nem visszavonható." data-submit-once>
            @csrf
            @method('DELETE')
            <button type="submit" class="btn danger">Domain törlése</button>
        </form>
    </div>
</div>

<x-sheet id="mail-mailbox-new" title="Új postafiók" subtitle="A jelszó generálható, és csak létrehozáskor jelenik meg egyszer" icon="i-user" :open="$openMailbox">
    <form method="POST" action="{{ route('mail.mailboxes.store', $domain) }}" data-submit-once autocomplete="off">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="local_part">Postafiók neve</label>
                <input id="local_part" name="local_part" type="text" class="input mono" value="{{ old('local_part') }}" placeholder="info" required maxlength="64" autocapitalize="off" spellcheck="false" data-sheet-autofocus>
                @error('local_part') <span class="error-text">{{ $message }}</span> @enderror
                <span class="hint">A cím: <span class="mono">{{ '<név>@'.$domain->domain }}</span></span>
            </div>
            <div class="field">
                <label for="name">Megjelenített név (opcionális)</label>
                <input id="name" name="name" type="text" class="input" value="{{ old('name') }}" placeholder="pl. Adminisztrátor" maxlength="120">
                @error('name') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="quota_mb">Kvóta (MB)</label>
                <input id="quota_mb" name="quota_mb" type="number" class="input" value="{{ old('quota_mb', 1024) }}" min="64" max="102400" step="64">
                @error('quota_mb') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="password">Jelszó (opcionális)</label>
                <input id="password" name="password" type="text" class="input mono" value="{{ old('password') }}" placeholder="Ha üres, generálunk egyet" minlength="8" maxlength="100" autocomplete="new-password" spellcheck="false">
                @error('password') <span class="error-text">{{ $message }}</span> @enderror
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Postafiók létrehozása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
    </form>
</x-sheet>

<x-sheet id="mail-alias-new" title="Új alias" subtitle="Pl. info → admin@, vagy @domain catch-all → egy postafiók" icon="i-folder" :open="$openAlias">
    <form method="POST" action="{{ route('mail.aliases.store', $domain) }}" data-submit-once autocomplete="off">
        @csrf
        <div class="field">
            <label for="source">Forrás (alias név vagy @)</label>
            <input id="source" name="source" type="text" class="input mono" value="{{ old('source') }}" placeholder="info&nbsp;&nbsp;vagy&nbsp;&nbsp;@" required maxlength="64" spellcheck="false" data-sheet-autofocus>
            @error('source') <span class="error-text">{{ $message }}</span> @enderror
            <span class="hint">Név helyett a teljes címet is beírhatod; <span class="mono">@</span> = minden erre a domainre érkező, címzettként nem létező levél (catch-all).</span>
        </div>
        <div class="field">
            <label for="destination">Cél e-mail cím(ek)</label>
            <input id="destination" name="destination" type="text" class="input mono" value="{{ old('destination') }}" placeholder="{{ 'admin@'.$domain->domain }}" required maxlength="1000" spellcheck="false">
            @error('destination') <span class="error-text">{{ $message }}</span> @enderror
            <span class="hint">Több címet vesszővel válassz el. Lehet a saját domain postafiókja vagy külső cím is.</span>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Alias létrehozása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
    </form>
</x-sheet>
@endsection
