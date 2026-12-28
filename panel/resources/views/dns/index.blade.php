@extends('layouts.app')
@section('title', 'DNS zónák')
@section('subtitle', $zones->count().' zóna · BIND 9.20')

@section('content')
@php
    $openNewZone = $errors->any() || old('domain') !== null;
@endphp

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Zónák</span><span class="icon-chip teal"><svg class="ic"><use href="#i-dns"></use></svg></span></div>
        <div class="kpi-value">{{ $zones->count() }}</div>
        <div class="kpi-foot">saját BIND névkiszolgálón</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Rekordok</span><span class="icon-chip blue"><svg class="ic"><use href="#i-file"></use></svg></span></div>
        <div class="kpi-value">{{ $zones->sum('records_count') }}</div>
        <div class="kpi-foot">A, AAAA, CNAME, MX, NS, TXT, SPF, DKIM, DMARC, CAA</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Névkiszolgálók</span><span class="icon-chip violet"><svg class="ic"><use href="#i-server"></use></svg></span></div>
        <div class="kpi-value is-text">ns1 · ns2</div>
        <div class="kpi-foot">minden zónában alapértelmezett NS pár</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span class="kpi-label">Ellenőrzés</span><span class="icon-chip green"><svg class="ic"><use href="#i-shield-check"></use></svg></span></div>
        <div class="kpi-value is-text">Zónateszt</div>
        <div class="kpi-foot">minden módosítás előtt named-checkzone</div>
    </div>
</div>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-dns"></use></svg>DNS zónák</div>
            <div class="card-sub">Minden zóna saját fájlként él a BIND-ben; a módosítások azonnal érvénybe lépnek</div>
        </div>
        <div class="grow"></div>
        <button type="button" class="btn primary" data-sheet-open="dns-zone-new" aria-haspopup="dialog" aria-controls="dns-zone-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új zóna
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Domain</th><th>Rekordok</th><th>Névkiszolgálók</th><th>Létrehozva</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($zones as $zone)
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-teal"><svg class="ic"><use href="#i-dns"></use></svg></span>
                                <div>
                                    <div class="domain-name"><a href="{{ route('dns.show', $zone) }}">{{ $zone->domain }}</a></div>
                                    <div class="domain-path">/etc/bind/zones/db.{{ $zone->domain }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Rekordok"><span class="badge gray">{{ $zone->records_count }} rekord</span></td>
                        <td class="mono break" data-label="Névkiszolgálók">ns1.{{ $zone->domain }} · ns2.{{ $zone->domain }}</td>
                        <td data-label="Létrehozva">{{ $zone->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</td>
                        <td data-label="">
                            <div class="row-actions">
                                <a class="icon-action" href="{{ route('dns.show', $zone) }}" title="Zóna megnyitása" aria-label="Zóna megnyitása"><svg class="ic"><use href="#i-external"></use></svg></a>
                                <form method="POST" action="{{ route('dns.destroy', $zone) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $zone->domain }} zónát a BIND-ből? A domain DNS-e ezután nem válaszol erről a szerverről.">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Törlés" aria-label="Törlés"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5"><div class="note">Még nincs DNS zóna. Hozz létre egyet: a zóna azonnal működni kezd a szerver BIND-jében, és a domain regisztrátoránál a megadott névkiszolgálókra kell állítani a delegálást.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
<p class="note">Ha a domain névkiszolgálói (<span class="mono">ns1.domain</span>, <span class="mono">ns2.domain</span>) magához a domainhez tartoznak, a regisztrátornál <strong>glue rekordokat</strong> is fel kell venni a szerver IPv4 címével, majd átállítani a domain NS rekordjait ezekre a névkiszolgálókra.</p>

<x-sheet id="dns-zone-new" title="Új DNS zóna" subtitle="BIND zóna létrehozása alap rekordokkal" icon="i-dns" :open="$openNewZone">
    <form method="POST" action="{{ route('dns.store') }}" data-submit-once autocomplete="off">
        @csrf
        <div class="field">
            <label for="domain">Domain</label>
            <input id="domain" name="domain" type="text" class="input" value="{{ old('domain') }}" placeholder="pelda.hu" required maxlength="253" autocapitalize="off" spellcheck="false" data-sheet-autofocus>
            @error('domain') <span class="error-text">{{ $message }}</span> @enderror
            <span class="hint">A létrehozott alap rekordok: ns1 és ns2 (A), @ NS ns1/ns2, @ A és www A a szerver IP-jével, mail A, valamint @ MX 10 mail.domain.</span>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Zóna létrehozása</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
    </form>
</x-sheet>
@endsection
