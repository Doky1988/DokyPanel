@extends('layouts.app')
@section('title', 'Tanúsítványok')
@section('subtitle', count($certs).' Let’s Encrypt tanúsítvány · automatikus megújítás')

@section('content')
@if ($agentError)
    <div class="alert error" role="alert">
        <svg class="ic"><use href="#i-alert"></use></svg>
        <div><strong>A DokyPanel agent nem érhető el.</strong> {{ $agentError }}</div>
    </div>
@endif

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-shield-check"></use></svg>Tanúsítványok</div>
            <div class="card-sub">A panel, a weboldalak és a ProFTPD FTPS tanúsítványai a certbot kezelésében; a megújításról a certbot.timer gondoskodik</div>
        </div>
        <div class="grow"></div>
        <a class="btn" href="{{ route('sites.index') }}"><svg class="ic"><use href="#i-globe"></use></svg>Weboldalak</a>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Tanúsítvány</th><th>Domainek</th><th>Kibocsátó</th><th>Lejárat</th><th>Hátralévő</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($certs as $cert)
                    <tr>
                        <td class="cell-main">
                            <div class="domain-cell">
                                <span class="site-avatar sa-teal"><svg class="ic"><use href="#i-lock"></use></svg></span>
                                <div>
                                    <div class="domain-name">{{ $cert['display_name'] ?? $cert['name'] }}</div>
                                    <div class="domain-path">{{ ! empty($cert['display_context']) ? $cert['display_context'].' · ' : '' }}{{ $cert['valid'] ? 'érvényes' : 'lejárt / nem érvényes' }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="mono break" data-label="Domainek">{{ implode(', ', $cert['domains'] ?? []) }}</td>
                        <td data-label="Kibocsátó">{{ $cert['issuer'] }}</td>
                        <td data-label="Lejárat">{{ \Illuminate\Support\Carbon::parse($cert['not_after'])->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</td>
                        <td class="col-meter" data-label="Hátralévő">
                            <span class="badge {{ $cert['days_left'] < 15 ? 'amber' : 'green' }}">{{ $cert['days_left'] }} nap</span>
                            <div class="bar {{ $cert['days_left'] < 15 ? 'warn' : '' }}"><span style="width:{{ max(3, min(100, (int) round($cert['days_left'] / 90 * 100))) }}%"></span></div>
                        </td>
                        <td data-label="">
                            <div class="row-actions">
                                <form method="POST" action="{{ route('certs.renew', $cert['name']) }}" class="inline-form" data-submit-once>
                                    @csrf
                                    <button class="icon-action" type="submit" title="Megújítás ellenőrzése (certbot)" aria-label="Megújítás ellenőrzése"><svg class="ic"><use href="#i-refresh"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="note">Még nincs tanúsítvány. A panel tanúsítványa a telepítéskor készül el; weboldalakhoz a weboldal létrehozásakor vagy szerkesztésekor igényelhetsz Let’s Encrypt tanúsítványt.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ count($certs) }} tanúsítvány</span>
        <span>Let’s Encrypt · HTTP-01 webroot kihívás · automatikus megújítás</span>
    </div>
</div>
<p class="note">A tanúsítványok megújítását a <span class="mono">certbot.timer</span> végzi; megújításkor az Apache és a ProFTPD automatikusan újratöltődik. A „Megújítás ellenőrzése” gomb a certbot-ot futtatja az adott tanúsítványra: ha még nem járt le, nem történik változás.</p>
@endsection
