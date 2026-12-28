@extends('layouts.app')
@section('title', 'Naplók')
@section('subtitle', 'Műveletek naplója · '.$logs->total().' bejegyzés')

@php use App\Support\Format; @endphp

@section('content')
@include('partials.log-tabs')

<div class="card table-card">
    <div class="toolbar">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-file"></use></svg>Műveletek naplója</div>
            <div class="card-sub">Bejelentkezések, szolgáltatás-műveletek és beállításváltozások</div>
        </div>
        <div class="grow"></div>
        <form method="GET" action="{{ route('audit.index') }}" class="search-form">
            <label class="search">
                <svg class="ic"><use href="#i-search"></use></svg>
                <input type="text" name="q" value="{{ $search }}" placeholder="Keresés a naplóban..." aria-label="Keresés">
            </label>
            <button class="btn sm" type="submit">Keresés</button>
            @if ($search !== '')
                <a class="btn sm" href="{{ route('audit.index') }}">Törlés</a>
            @endif
        </form>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Időpont</th><th>Művelet</th><th>Alany</th><th>Részletek</th><th>Felhasználó</th><th>IP</th></tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td class="mono cell-time" data-label="Időpont">{{ $log->created_at?->timezone('Europe/Budapest')->format('Y. m. d. H:i:s') }}</td>
                        <td data-label="Művelet">
                            <span class="badge {{ $log->action === 'login.failed' || $log->action === 'login.2fa_failed' ? 'red' : (str_starts_with($log->action, 'settings.') ? 'violet' : (str_starts_with($log->action, 'service.') ? 'blue' : 'green')) }}">
                                {{ Format::actionLabel($log->action) }}
                            </span>
                        </td>
                        <td class="mono" data-label="Alany">{{ $log->subject ?: '—' }}</td>
                        <td data-label="Részletek"><span class="audit-details break-any">{{ $log->details ?: '—' }}</span></td>
                        <td data-label="Felhasználó">{{ $log->user?->email ?? '—' }}</td>
                        <td class="mono" data-label="IP">{{ $log->ip ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="muted">Nincs a keresésnek megfelelő naplóbejegyzés.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-foot">
        <span>{{ $logs->firstItem() ?? 0 }}–{{ $logs->lastItem() ?? 0 }} / {{ $logs->total() }} megjelenítve</span>
        {{ $logs->links('partials.pagination') }}
    </div>
</div>
@endsection
