<?php

namespace App\Http\Controllers;

use App\Models\FtpUser;
use App\Models\Site;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class FtpController extends Controller
{
    private const USERNAME_REGEX = '/^[a-z0-9][a-z0-9._-]{2,31}$/';

    public function index(): View
    {
        $users = FtpUser::with('site')->orderBy('username')->get();
        $sites = Site::orderBy('domain')->get();

        return view('ftp.index', compact('users', 'sites'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer', 'exists:sites,id'],
            'username' => ['required', 'string', 'max:32'],
            'password' => ['nullable', 'string', 'min:12', 'max:64'],
        ]);

        $username = strtolower(trim($data['username']));
        if (! preg_match(self::USERNAME_REGEX, $username)) {
            throw ValidationException::withMessages([
                'username' => 'A felhasználónév 3-32 karakter legyen: kisbetű, szám, pont, alulvonás, kötőjel; betűvel vagy számmal kezdődjön.',
            ]);
        }
        if (FtpUser::where('username', $username)->exists()) {
            throw ValidationException::withMessages(['username' => 'Ez az FTP felhasználónév már létezik.']);
        }

        $password = $data['password'] ?: Str::password(16, symbols: false);
        $site = Site::findOrFail($data['site_id']);

        // ProFTPD SQL auth needs the numeric uid/gid, home directory and shell.
        $uid = $site->uid;
        $gid = $site->gid;
        if (! $uid) {
            $pw = @posix_getpwnam($site->user);
            if (is_array($pw)) {
                $uid = (int) $pw['uid'];
                $gid = (int) $pw['gid'];
                $site->forceFill(['uid' => $uid, 'gid' => $gid])->save();
            }
        }
        if (! $uid) {
            return back()->withInput($request->except(['password']))->with('error', 'A weboldal rendszerfelhasználója ('.$site->user.') nem található, ezért FTP fiók nem hozható létre.');
        }

        FtpUser::create([
            'site_id' => $site->id,
            'username' => $username,
            'password' => FtpUser::hashPassword($password),
            'active' => true,
            'uid' => $uid,
            'gid' => $gid,
            'homedir' => $site->docroot(),
            'shell' => '/usr/sbin/nologin',
        ]);

        AuditLogger::log('ftp.create', $username, 'weboldal: '.$site->domain);

        return redirect()->route('ftp.index')->with('success',
            "Az FTP fiók létrejött. Felhasználó: {$username} · Jelszó: {$password} · Weboldal: {$site->domain} – jegyezd fel most, mert a jelszó többé nem jelenik meg. Kapcsolódás: FTPS (explicit AUTH TLS), 21-es port; a fiók közvetlenül a weboldal public/ mappájába van zárva.");
    }

    public function update(Request $request, FtpUser $ftp): RedirectResponse
    {
        $data = $request->validate([
            'active' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:12', 'max:64'],
        ]);

        $ftp->active = $request->boolean('active');
        $newPassword = null;
        if (! empty($data['password'])) {
            $newPassword = $data['password'];
            $ftp->password = FtpUser::hashPassword($newPassword);
        }
        $ftp->save();
        AuditLogger::log('ftp.update', $ftp->username, $ftp->active ? 'aktív' : 'letiltva');

        $message = 'A(z) '.$ftp->username.' FTP fiók frissítve.';
        if ($newPassword !== null) {
            $message .= ' Új jelszó: '.$newPassword.' – jegyezd fel most, mert többé nem jelenik meg.';
        }

        return redirect()->route('ftp.index')->with('success', $message);
    }

    public function destroy(FtpUser $ftp): RedirectResponse
    {
        $username = $ftp->username;
        $ftp->delete();
        AuditLogger::log('ftp.delete', $username);

        return redirect()->route('ftp.index')->with('success', 'A(z) '.$username.' FTP fiók törölve.');
    }
}
