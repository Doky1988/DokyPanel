@extends('layouts.app')
@section('title', 'Szabály szerkesztése')
@section('subtitle', 'Tűzfal · #'.$rule['number'].' · '.($customName ?: $service['name']).' · '.$rule['action'].' · '.$rule['from'])

@section('content')
<div class="alert info">
    <svg class="ic"><use href="#i-firewall"></use></svg>
    <div>
        A módosítás az UFW-ben úgy történik, hogy az új szabály a régi helyére kerül: előbb felvételre kerül az új, majd törlődik a régi (és annak IPv6-os párja is, ha van). Hiba esetén a régi szabály visszaáll.
        A módosított szabály a lista végére kerül, ami csak átfedő szabályoknál számít. Az SSH portjára (<strong>{{ $sshPort }}/tcp</strong>) tiltó szabály nem adható meg.
    </div>
</div>

<div class="card cap-md">
    <div class="card-head">
        <div>
            <div class="card-title">Szabály szerkesztése</div>
            <div class="card-sub">#{{ $rule['number'] }} – {{ $rule['to'] }} ({{ $rule['action'] }}, {{ $rule['from'] }})</div>
            <div class="card-sub">
                @if ($customName)
                    <strong>{{ $customName }}</strong> – saját megnevezés (automatikus: {{ $service['name'] }})
                @else
                    <strong>{{ $service['name'] }}</strong> – {{ $service['desc'] }}
                @endif
            </div>
        </div>
        <span class="icon-chip teal"><svg class="ic"><use href="#i-gear"></use></svg></span>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('firewall.update', $rule['number']) }}" data-submit-once autocomplete="off">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <div class="field">
                    <label for="action">Művelet</label>
                    <select id="action" name="action" class="input">
                        <option value="allow" @selected(old('action', $rule['mode'] ?? 'allow') === 'allow')>Engedélyezés (allow)</option>
                        <option value="limit" @selected(old('action', $rule['mode'] ?? 'allow') === 'limit')>Engedélyezés korlátozással (limit – brute-force védelem)</option>
                        <option value="deny" @selected(old('action', $rule['mode'] ?? 'allow') === 'deny')>Tiltás (deny)</option>
                    </select>
                    @error('action') <span class="error-text">{{ $message }}</span> @enderror
                </div>
                <div class="field">
                    <label for="port">Port vagy porttartomány</label>
                    <input id="port" name="port" type="text" class="input mono" value="{{ old('port', $rule['port'] ?? '') }}" placeholder="pl. 8443 vagy 40110:40210" required maxlength="20" spellcheck="false">
                    <span class="note">Jelenlegi szolgáltatás: {{ $service['name'] }} ({{ $service['desc'] }}). Ha más portot írsz be, ami nem ismert szolgáltatásé, „Saját szabály” lesz.</span>
                    @error('port') <span class="error-text">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="proto">Protokoll</label>
                    <select id="proto" name="proto" class="input">
                        <option value="tcp" @selected(old('proto', $rule['proto'] ?? 'tcp') === 'tcp')>TCP</option>
                        <option value="udp" @selected(old('proto', $rule['proto'] ?? 'tcp') === 'udp')>UDP</option>
                    </select>
                    @error('proto') <span class="error-text">{{ $message }}</span> @enderror
                </div>
                <div class="field">
                    <label for="from">Forrás (opcionális)</label>
                    <input id="from" name="from" type="text" class="input mono" value="{{ old('from', $rule['source'] ?? '') }}" placeholder="pl. 203.0.113.7 vagy 203.0.113.0/24" maxlength="100" spellcheck="false">
                    <span class="note">Üresen hagyva mindenhonnan érvényes.</span>
                    @error('from') <span class="error-text">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="name">Szolgáltatás neve</label>
                    <input id="name" name="name" type="text" class="input" value="{{ old('name', $customName ?: $service['name']) }}" placeholder="pl. Saját portál" maxlength="80">
                    <span class="note">Ez a név jelenik meg a Tűzfal táblázatában. Az automatikus felirat: {{ $service['name'] }} – {{ $service['desc'] }}. Ha üresen hagyod vagy visszaírod az automatikus nevet, az automatikus felirat tér vissza; a név módosítása nem változtatja meg az UFW-szabályt.</span>
                    @error('name') <span class="error-text">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn primary">Módosítás mentése</button>
                <a class="btn" href="{{ route('firewall.index') }}">Mégse</a>
            </div>
        </form>
    </div>
</div>
@endsection
