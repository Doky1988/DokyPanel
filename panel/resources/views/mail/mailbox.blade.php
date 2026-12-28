@extends('layouts.app')
@section('title', $mailbox->email)
@section('subtitle', 'Postafiók beállításai · '.$domain->domain)

@section('content')
<div class="crumbs">
    <a href="{{ route('mail.index') }}">Levelezés</a><span>›</span><a href="{{ route('mail.show', $domain) }}">{{ $domain->domain }}</a><span>›</span><span>{{ $mailbox->email }}</span>
</div>

<div class="card cap-lg">
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-user"></use></svg>{{ $mailbox->email }}</div>
            <div class="card-sub">Kvóta, jelszó, állapot és automatikus válasz</div>
        </div>
        <span class="badge {{ $mailbox->active ? 'green' : 'amber' }}"><span class="dot"></span>{{ $mailbox->active ? 'Aktív' : 'Letiltva' }}</span>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('mail.mailboxes.update', [$domain, $mailbox]) }}" data-submit-once autocomplete="off">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <div class="field">
                    <label for="name">Megjelenített név</label>
                    <input id="name" name="name" type="text" class="input" value="{{ old('name', $mailbox->name) }}" maxlength="120" placeholder="pl. Adminisztrátor">
                    @error('name') <span class="error-text">{{ $message }}</span> @enderror
                </div>
                <div class="field">
                    <label for="quota_mb">Kvóta (MB)</label>
                    <input id="quota_mb" name="quota_mb" type="number" class="input" value="{{ old('quota_mb', $mailbox->quota_mb) }}" min="64" max="102400" step="64" required>
                    @error('quota_mb') <span class="error-text">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="password">Új jelszó (opcionális)</label>
                    <input id="password" name="password" type="text" class="input mono" value="" placeholder="Ha üresen hagyod, a jelszó nem változik" minlength="12" maxlength="100" autocomplete="new-password" spellcheck="false">
                    @error('password') <span class="error-text">{{ $message }}</span> @enderror
                    <span class="hint">Az új jelszó mentés után egyszer jelenik meg. Ez a jelszó érvényes a webmailre, IMAP-ra, POP3-ra és az SMTP hitelesítésre is.</span>
                </div>
                <div class="field">
                    <span class="label">Állapot</span>
                    <label class="check"><input type="checkbox" name="active" value="1" @checked(old('active', $mailbox->active))> Postafiók aktív (be tud jelentkezni, fogad levelet)</label>
                </div>
            </div>

            <div class="divider"></div>
            <div class="card-title mb-2">Automatikus válasz</div>
            <div class="field">
                <label class="check"><input type="checkbox" name="autoresponder_enabled" value="1" @checked(old('autoresponder_enabled', $mailbox->autoresponder_enabled))> Automatikus válasz bekapcsolva (szabadság, távollét)</label>
                <span class="hint">A választ Sieve szűrő küldi, legfeljebb naponta egyszer ugyanannak a feladónak. A spamekre nem válaszol.</span>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="autoresponder_subject">Tárgy</label>
                    <input id="autoresponder_subject" name="autoresponder_subject" type="text" class="input" value="{{ old('autoresponder_subject', $mailbox->autoresponder_subject) }}" maxlength="200" placeholder="Automatikus válasz">
                    @error('autoresponder_subject') <span class="error-text">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="field">
                <label for="autoresponder_body">Üzenet szövege</label>
                <textarea id="autoresponder_body" name="autoresponder_body" class="input" rows="5" maxlength="5000" placeholder="Köszönöm a leveled, hamarosan válaszolok.">{{ old('autoresponder_body', $mailbox->autoresponder_body) }}</textarea>
                @error('autoresponder_body') <span class="error-text">{{ $message }}</span> @enderror
            </div>

            <div class="form-actions">
                <button type="submit" class="btn primary">Változások mentése</button>
                <a class="btn" href="{{ route('mail.show', $domain) }}">Vissza</a>
            </div>
        </form>
    </div>
</div>

<div class="card danger-zone cap-lg">
    <div class="card-head">
        <div>
            <div class="card-title"><svg class="ic"><use href="#i-stop"></use></svg>Postafiók törlése</div>
            <div class="card-sub">Törli a postafiókot az adatbázisból és a leveleit a lemezről ({{ '/var/vmail/'.$domain->domain.'/'.$mailbox->local_part }}).</div>
        </div>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('mail.mailboxes.destroy', [$domain, $mailbox]) }}" data-confirm="Biztosan törlöd a(z) {{ $mailbox->email }} postafiókot és az összes levelét? Ez nem visszavonható." data-submit-once>
            @csrf
            @method('DELETE')
            <button type="submit" class="btn danger">Postafiók törlése</button>
        </form>
    </div>
</div>
@endsection
