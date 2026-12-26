<?php

namespace App\Http\Controllers;

use App\Models\MailAlias;
use App\Models\MailDomain;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MailAliasController extends Controller
{
    public function store(Request $request, MailDomain $mailDomain): RedirectResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:64'],
            'destination' => ['required', 'string', 'max:1000'],
        ]);

        $source = strtolower(trim($data['source']));
        $source = rtrim($source, '.');
        if ($source === '') {
            throw ValidationException::withMessages(['source' => 'Add meg az alias nevét, vagy @ jelet a catch-all-hoz.']);
        }
        // Accept a full address in the domain or a local part ("@" alone is the catch-all).
        if ($source !== '@' && str_contains($source, '@')) {
            [$local, $dom] = explode('@', $source, 2);
            if ($dom !== $mailDomain->domain) {
                throw ValidationException::withMessages(['source' => 'Az alias a(z) '.$mailDomain->domain.' domainhez kell tartozzon.']);
            }
            $source = $local;
        }
        if ($source !== '@' && ! preg_match('/^[a-z0-9][a-z0-9._+-]{0,63}$/', $source)) {
            throw ValidationException::withMessages(['source' => 'Érvénytelen alias név (kisbetű, szám, pont, kötőjel, alulvonás, plusz).']);
        }

        $fullSource = $source === '@' ? '@'.$mailDomain->domain : $source.'@'.$mailDomain->domain;
        if (MailAlias::where('domain_id', $mailDomain->id)->where('source', $fullSource)->exists()) {
            throw ValidationException::withMessages(['source' => 'Ehhez a névhez már létezik alias: '.$fullSource]);
        }

        $destinations = [];
        foreach (preg_split('/[\s,;]+/', $data['destination'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $dest) {
            $dest = strtolower(trim($dest));
            if (! filter_var($dest, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['destination' => 'Érvénytelen cél e-mail cím: '.$dest]);
            }
            $destinations[$dest] = $dest;
        }
        if (! $destinations) {
            throw ValidationException::withMessages(['destination' => 'Adj meg legalább egy érvényes cél e-mail címet.']);
        }

        $alias = MailAlias::create([
            'domain_id' => $mailDomain->id,
            'source' => $fullSource,
            'destination' => implode(', ', array_values($destinations)),
            'active' => true,
        ]);

        AuditLogger::log('mail.alias.create', $alias->source, 'cél: '.$alias->destination);

        return redirect()->route('mail.show', $mailDomain)->with('success', 'A(z) '.$fullSource.' alias létrejött: → '.$alias->destination);
    }

    public function destroy(MailDomain $mailDomain, MailAlias $alias): RedirectResponse
    {
        abort_unless($alias->domain_id === $mailDomain->id, 404);
        $source = $alias->source;
        $alias->delete();
        AuditLogger::log('mail.alias.delete', $source);

        return redirect()->route('mail.show', $mailDomain)->with('success', 'A(z) '.$source.' alias törölve.');
    }
}
