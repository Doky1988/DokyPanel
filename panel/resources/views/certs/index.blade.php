@extends('layouts.app')
@section('title', 'Tanúsítványok')
@section('subtitle', count($certs).' Let&rsquo;s Encrypt tanúsítvány · automatikus megújítás')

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
            <div class="card-title">Tanúsítványok</div>
            <div class="card-sub">A panel és a weboldalak tanúsítványai a certbot kezelésében; a megújításról a certbot.timer gondoskodik</div>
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
                        <td>
                            <div class="domain-cell">
                                <span class="site-avatar sa-teal"><svg class="ic"><use href="#i-lock"></use></svg></span>
                                <div>
                                    <div class="domain-name">{{ $cert['name'] }}</div>
                                    <div class="domain-path">{{ $cert['valid'] ? 'érvényes' : 'lejárt / nem érvényes' }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="mono break">{{ implode(', ', $cert['domains'] ?? []) }}</td>
                        <td>{{ $cert['issuer'] }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($cert['not_after'])->timezone('Europe/Budapest')->format('Y. m. d. H:i') }}</td>
                        <td style="min-width:140px">
                            <span class="badge {{ $cert['days_left'] < 15 ? 'amber' : 'green' }}">{{ $cert['days_left'] }} nap</span>
                            <div class="bar {{ $cert['days_left'] < 15 ? 'warn' : '' }}" style="margin-top:6px"><span style="width:{{ max(3, min(100, (int) round($cert['days_left'] / 90 * 100))) }}%"></span></div>
                        </td>
                        <td>
                            <div class="row-actions">
                                <form method="POST" action="{{ route('certs.renew', $cert['name']) }}" class="inline-form" data-submit-once>
                                    @csrf
                                    <button class="icon-action" type="submit" title="Megújítás ellenőrzése (certbot)" aria-label="Megújítás ellenőrzése"><svg class="ic"><use href="#i-refresh"></use></svg></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="note" style="padding:10px 0">Még nincs tanúsítvány. A panel tanúsítványa a telepítéskor készül el; weboldalakhoz a weboldal létrehozásakor vagy szerkesztésekor igényelhetsz Let&rsquo;s Encrypt tanúsítványt.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ count($certs) }} tanúsítvány</span>
        <span>Let&rsquo;s Encrypt · HTTP-01 webroot kihívás · automatikus megújítás</span>
    </div>
</div>
<p class="note">A tanúsítványok megújítását a <span class="mono">certbot.timer</span> végzi; megújításkor az Apache automatikusan újratöltődik. A „Megújítás ellenőrzése” gomb a certbot-ot futtatja az adott tanúsítványra: ha még nem járt le, nem történik változás.</p>
@endsection
