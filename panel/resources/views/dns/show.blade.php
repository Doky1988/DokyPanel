@extends('layouts.app')
@section('title', $zone->domain)
@section('subtitle', 'DNS zóna · '.$zone->records->count().' rekord · BIND 9.20')

@section('content')
@php
    $openNewRecord = $errors->any()
        || old('name') !== null
        || old('type') !== null
        || old('content') !== null
        || old('ttl') !== null
        || old('priority') !== null;
@endphp

<div class="crumbs">
    <a href="{{ route('dns.index') }}">DNS zónák</a><span>›</span><span>{{ $zone->domain }}</span>
</div>

<details class="card fold-card">
    <summary>
        <div class="fold-main">
            <div class="card-title">Delegálás a regisztrátornál</div>
            <div class="card-sub">A zóna már él a szerver BIND-jében; a nyilvános DNS akkor vált, ha a domain névkiszolgálói ide mutatnak</div>
        </div>
        <div class="fold-side">
            <span class="icon-chip blue"><svg class="ic"><use href="#i-dns"></use></svg></span>
            <svg class="ic fold-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
        </div>
    </summary>
    <div class="card-body">
        <div class="grid-half">
            <div class="ns-box">
                <span class="muted">Névkiszolgálók (NS)</span>
                <code>{{ $zone->nameservers()[0] }}</code>
                <code>{{ $zone->nameservers()[1] }}</code>
                <span class="note">A regisztrátor „egyéni névkiszolgálók” beállításánál ezeket add meg.</span>
            </div>
            <div class="ns-box">
                <span class="muted">Glue rekordok (ha a névkiszolgálók a domain alatt vannak)</span>
                <code>ns1.{{ $zone->domain }} → a szerver IPv4 címe</code>
                <code>ns2.{{ $zone->domain }} → a szerver IPv4 címe</code>
                <span class="note">A glue rekordok a regisztrátornál (pl. Porkbun: Domain Details → Glue Records) vehetők fel. Az NS csere után a régi szolgáltató DNS-e már nem használatos.</span>
            </div>
        </div>
    </div>
</details>

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-dns"></use></svg>Rekordok</div>
            <div class="card-sub">Minden módosítás előtt a zóna átmegy a BIND saját ellenőrzésén (named-checkzone, named-checkconf)</div>
        </div>
        <div class="grow"></div>
        <button type="button" class="btn primary" data-sheet-open="dns-record-new" aria-haspopup="dialog" aria-controls="dns-record-new">
            <svg class="ic"><use href="#i-plus"></use></svg>Új rekord
        </button>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Név</th><th>Típus</th><th>TTL</th><th>Prioritás</th><th>Érték</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($zone->records as $record)
                    <tr>
                        <td data-label="Név"><span class="badge gray mono">{{ $record->name }}</span></td>
                        <td data-label="Típus"><span class="badge {{ in_array($record->type, ['A', 'AAAA']) ? 'green' : (in_array($record->type, ['CNAME', 'MX', 'NS']) ? 'blue' : 'violet') }}">{{ $record->type }}</span></td>
                        <td class="mono" data-label="TTL">{{ $record->ttl }}</td>
                        <td class="mono" data-label="Prioritás">{{ $record->priority ?? '—' }}</td>
                        <td class="mono break-any" data-label="Érték">{{ $record->content }}</td>
                        <td data-label="">
                            <div class="row-actions">
                                <form method="POST" action="{{ route('dns.records.destroy', [$zone, $record]) }}" class="inline-form" data-confirm="Biztosan törlöd a(z) {{ $record->type }} {{ $record->name }} rekordot?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-action" type="submit" title="Rekord törlése" aria-label="Rekord törlése"><svg class="ic"><use href="#i-stop"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="note">Nincs rekord a zónában.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ $zone->records->count() }} rekord</span>
        <span>SOA és NS rekordokat a rendszer automatikusan kezel</span>
    </div>
</div>

<div class="card danger-zone">
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-alert"></use></svg>Zóna törlése</div>
            <div class="card-sub">Törli a zónafájlt és a BIND konfigurációból is eltávolítja a zónát.</div>
        </div>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('dns.destroy', $zone) }}" data-confirm="Biztosan törlöd a(z) {{ $zone->domain }} zónát? Ez nem visszavonható." data-submit-once>
            @csrf
            @method('DELETE')
            <button type="submit" class="btn danger">Zóna törlése</button>
        </form>
    </div>
</div>

<x-sheet id="dns-record-new" title="Új DNS rekord" subtitle="A zóna a hozzáadás után azonnal újratöltődik" icon="i-plus" :open="$openNewRecord">
    <form method="POST" action="{{ route('dns.records.store', $zone) }}" data-submit-once autocomplete="off">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="name">Név</label>
                <input id="name" name="name" type="text" class="input mono" value="{{ old('name') }}" placeholder="@ vagy www" required maxlength="253" spellcheck="false" data-sheet-autofocus>
                @error('name') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="type">Típus</label>
                <select id="type" name="type" class="input">
                    @foreach (\App\Models\DnsRecord::TYPES as $type)
                        <option value="{{ $type }}" @selected(old('type', 'A') === $type)>{{ $type }}</option>
                    @endforeach
                </select>
                @error('type') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="ttl">TTL (mp)</label>
                <input id="ttl" name="ttl" type="number" class="input" value="{{ old('ttl', 300) }}" min="30" max="86400">
                @error('ttl') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field">
                <label for="priority">Prioritás</label>
                <input id="priority" name="priority" type="number" class="input" value="{{ old('priority') }}" min="0" max="65535" placeholder="MX-hez">
                @error('priority') <span class="error-text">{{ $message }}</span> @enderror
            </div>
            <div class="field field-wide">
                <label for="content">Érték</label>
                <input id="content" name="content" type="text" class="input mono" value="{{ old('content') }}" placeholder="pl. 1.2.3.4, pelda.hu, szöveg" required maxlength="2048" spellcheck="false">
                @error('content') <span class="error-text">{{ $message }}</span> @enderror
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn primary">Hozzáadás</button>
            <button type="button" class="btn" data-sheet-close>Mégse</button>
        </div>
        <details class="help-details">
            <summary>
                <svg class="ic"><use href="#i-file"></use></svg>
                <span class="help-details-title">Rekordtípusok súgója</span>
                <svg class="ic help-chev" aria-hidden="true"><use href="#i-chev"></use></svg>
            </summary>
            <div class="help-details-body">
                <p><strong>A / AAAA:</strong> IPv4 vagy IPv6 cím · <strong>CNAME / NS:</strong> hosztnév (a pontot a rendszer pótolja) · <strong>MX:</strong> prioritás + cél hosztnév · <strong>TXT / SPF / DKIM / DMARC:</strong> szöveg (a rendszer idézőjelekbe teszi és 255 karakterenként darabolja) · <strong>CAA:</strong> pl. <span class="mono">0 issue letsencrypt.org</span>.</p>
                <p>A név lehet <span class="mono">@</span> (a zóna csúcsa), <span class="mono">*</span> (wildcard) vagy relatív név, pl. <span class="mono">_dmarc</span>.</p>
            </div>
        </details>
    </form>
</x-sheet>
@endsection
