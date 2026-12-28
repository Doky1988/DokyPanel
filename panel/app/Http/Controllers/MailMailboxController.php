<?php

namespace App\Http\Controllers;

use App\Models\MailDomain;
use App\Models\MailMailbox;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MailMailboxController extends Controller
{
    private const LOCAL_REGEX = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

    public function store(Request $request, MailDomain $mailDomain, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'local_part' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:120'],
            'quota_mb' => ['nullable', 'integer', 'min:64', 'max:102400'],
            'password' => ['nullable', 'string', 'min:12', 'max:100'],
        ]);

        $local = strtolower(trim($data['local_part']));
        if (! preg_match(self::LOCAL_REGEX, $local)) {
            throw ValidationException::withMessages([
                'local_part' => 'A postafiók neve 1-64 karakter legyen: kisbetű, szám, pont, alulvonás, kötőjel; betűvel vagy számmal kezdődjön.',
            ]);
        }
        $email = $local.'@'.$mailDomain->domain;
        if (MailMailbox::where('email', $email)->exists()) {
            throw ValidationException::withMessages(['local_part' => 'Ilyen postafiók már létezik: '.$email]);
        }

        $password = $data['password'] ?: Str::password(16, symbols: false);

        $mailbox = MailMailbox::create([
            'domain_id' => $mailDomain->id,
            'email' => $email,
            'local_part' => $local,
            'name' => $data['name'] ?? null,
            'password_hash' => MailMailbox::hashPassword($password),
            'quota_mb' => (int) ($data['quota_mb'] ?? 1024),
            'active' => true,
        ]);

        // Make sure the Maildir home exists (also validates the agent path).
        try {
            $agent->applyMailSieve($email, '');
        } catch (AgentException $e) {
            // delivery creates the directory on first use; not fatal
        }

        AuditLogger::log('mail.mailbox.create', $email, 'kvóta: '.$mailbox->quota_mb.' MB');

        return redirect()->route('mail.show', $mailDomain)->with('success',
            "A(z) {$email} postafiók létrejött. Jelszó: {$password} – jegyezd fel most, mert többé nem jelenik meg. Bejelentkezés: IMAP/SMTP a mail.{$mailDomain->domain} szerveren, vagy a webmailen.");
    }

    public function edit(MailDomain $mailDomain, MailMailbox $mailbox): View
    {
        abort_unless($mailbox->domain_id === $mailDomain->id, 404);
        $mailbox->setRelation('domain', $mailDomain);

        return view('mail.mailbox', ['domain' => $mailDomain, 'mailbox' => $mailbox]);
    }

    public function update(Request $request, MailDomain $mailDomain, MailMailbox $mailbox, AgentClient $agent): RedirectResponse
    {
        abort_unless($mailbox->domain_id === $mailDomain->id, 404);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'quota_mb' => ['required', 'integer', 'min:64', 'max:102400'],
            'password' => ['nullable', 'string', 'min:12', 'max:100'],
            'autoresponder_subject' => ['nullable', 'string', 'max:200', 'required_if:autoresponder_enabled,1'],
            'autoresponder_body' => ['nullable', 'string', 'max:5000', 'required_if:autoresponder_enabled,1'],
        ]);

        $mailbox->name = $data['name'] ?? null;
        $mailbox->quota_mb = (int) $data['quota_mb'];
        $mailbox->active = $request->boolean('active');
        $mailbox->autoresponder_enabled = $request->boolean('autoresponder_enabled');
        $mailbox->autoresponder_subject = $data['autoresponder_subject'] ?? null;
        $mailbox->autoresponder_body = $data['autoresponder_body'] ?? null;

        $newPassword = null;
        if (! empty($data['password'])) {
            $newPassword = $data['password'];
            $mailbox->password_hash = MailMailbox::hashPassword($newPassword);
        }

        // Apply (or remove) the personal Sieve script before saving.
        try {
            $agent->applyMailSieve($mailbox->email, $mailbox->sieveScript());
        } catch (AgentException $e) {
            return back()->withInput($request->except(['password']))->with('error', 'A mentés sikertelen (levelezési szűrő): '.$e->getMessage());
        }

        $mailbox->save();
        $details = 'kvóta: '.$mailbox->quota_mb.' MB · '.($mailbox->active ? 'aktív' : 'letiltva');
        if ($mailbox->autoresponder_enabled) {
            $details .= ' · automatikus válasz';
        }
        AuditLogger::log('mail.mailbox.update', $mailbox->email, $details);

        $message = 'A(z) '.$mailbox->email.' postafiók beállításai mentve.';
        if ($newPassword !== null) {
            $message .= ' Új jelszó: '.$newPassword.' – jegyezd fel most, mert többé nem jelenik meg.';
        }

        return redirect()->route('mail.show', $mailDomain)->with('success', $message);
    }

    public function destroy(MailDomain $mailDomain, MailMailbox $mailbox, AgentClient $agent): RedirectResponse
    {
        abort_unless($mailbox->domain_id === $mailDomain->id, 404);
        $email = $mailbox->email;

        try {
            $res = $agent->deleteMailbox($email);
        } catch (AgentException $e) {
            return back()->with('error', 'A törlés sikertelen: '.$e->getMessage());
        }

        $mailbox->delete();
        AuditLogger::log('mail.mailbox.delete', $email);

        $redirect = redirect()->route('mail.show', $mailDomain)
            ->with('success', 'A(z) '.$email.' postafiók, a levelei és a webmail-beállításai törölve.');
        if (! empty($res['warning'])) {
            $redirect->with('warning', (string) $res['warning']);
        }

        return $redirect;
    }
}
