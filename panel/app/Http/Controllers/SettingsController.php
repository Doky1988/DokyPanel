<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\Totp;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(Request $request, AgentClient $agent): View
    {
        $setup = null;
        if ($secret = $request->session()->get('totp_setup_secret')) {
            $user = $request->user();
            $uri = Totp::otpauthUri($secret, $user->email, 'DokyPanel');
            $setup = [
                'secret' => $secret,
                'uri' => $uri,
                'qr' => $this->qrSvg($uri),
            ];
        }

        $laravelInstalled = app()->version();
        $laravelMajor = explode('.', ltrim($laravelInstalled, 'v'))[0] ?? '12';
        $laravelInfo = null;
        $laravelError = null;
        try {
            $laravelInfo = $agent->laravelInfo($laravelMajor);
        } catch (AgentException $e) {
            $laravelError = $e->getMessage();
        }
        $laravelLatest = is_array($laravelInfo) ? (string) ($laravelInfo['latest'] ?? '') : '';
        $laravelUpdate = $laravelLatest !== ''
            && ! empty($laravelInfo['reachable'])
            && version_compare($laravelLatest, $laravelInstalled, '>');

        return view('settings.index', [
            'user' => $request->user(),
            'setup' => $setup,
            'newRecoveryCodes' => $request->session()->get('new_recovery_codes'),
            'laravelInstalled' => $laravelInstalled,
            'laravelInfo' => $laravelInfo,
            'laravelError' => $laravelError,
            'laravelUpdate' => $laravelUpdate,
        ]);
    }

    private function qrSvg(string $data): string
    {
        $renderer = new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd);
        $writer = new Writer($renderer);

        return $writer->writeString($data);
    }

    private function requirePassword(Request $request): void
    {
        $request->validate(['current_password' => ['required', 'string']]);
        if (! Hash::check((string) $request->input('current_password'), $request->user()->password)) {
            throw ValidationException::withMessages(['current_password' => 'A jelenlegi jelszó nem megfelelő.']);
        }
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $this->requirePassword($request);

        $data = $request->validate([
            'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()],
        ]);

        $user = $request->user();
        $user->password = $data['password'];
        $user->setRememberToken(Str::random(60));
        $user->save();
        $request->session()->regenerate();
        AuditLogger::log('settings.password_changed', $user->email);

        return redirect()->route('settings.index')->with('success', 'A jelszó megváltozott.');
    }

    public function updateEmail(Request $request): RedirectResponse
    {
        $this->requirePassword($request);

        $data = $request->validate([
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:190',
                Rule::unique('users', 'email')->ignore($request->user()->id),
            ],
        ], [
            'email.unique' => 'Ezzel az e-mail címmel már létezik felhasználó.',
        ]);

        $user = $request->user();
        $old = $user->email;
        $user->email = strtolower(trim($data['email']));
        $user->save();

        AuditLogger::log('settings.email_changed', $user->email, 'Korábbi cím: '.$old);

        return redirect()->route('settings.index')->with('success', 'A belépési e-mail cím megváltozott. Mostantól ezzel az e-mail címmel jelentkezhetsz be.');
    }

    public function totpInit(Request $request): RedirectResponse
    {
        $this->requirePassword($request);
        $request->session()->put('totp_setup_secret', Totp::generateSecret());

        return redirect()->route('settings.index')->with('success', 'Olvasd be a QR-kódot a hitelesítő alkalmazásba, majd írd be az ott megjelenő 6 jegyű kódot.');
    }

    public function totpCancel(Request $request): RedirectResponse
    {
        $request->session()->forget('totp_setup_secret');

        return redirect()->route('settings.index');
    }

    public function totpEnable(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $secret = (string) $request->session()->get('totp_setup_secret');
        if ($secret === '') {
            return redirect()->route('settings.index')->with('error', 'Nincs folyamatban lévő kétfaktoros beállítás.');
        }

        $user = $request->user();
        if (! Totp::verify($secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'A kód nem megfelelő. Ellenőrizd az eszközön megjelenő aktuális kódot.']);
        }

        $plainCodes = Totp::recoveryCodes();
        $hashed = array_map(fn ($c) => password_hash(str_replace('-', '', $c), PASSWORD_BCRYPT), $plainCodes);

        $user->forceFill([
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'recovery_codes' => $hashed,
        ])->save();

        $request->session()->forget('totp_setup_secret');
        $request->session()->flash('new_recovery_codes', $plainCodes);
        AuditLogger::log('settings.2fa_enabled', $user->email);

        return redirect()->route('settings.index')->with('success', 'A kétfaktoros hitelesítés bekapcsolva. Őrizd meg a helyreállítási kódokat!');
    }

    public function totpDisable(Request $request): RedirectResponse
    {
        $this->requirePassword($request);
        $user = $request->user();
        $user->forceFill([
            'totp_secret' => null,
            'totp_enabled_at' => null,
            'recovery_codes' => null,
        ])->save();
        $request->session()->forget(['totp_setup_secret', 'new_recovery_codes']);
        AuditLogger::log('settings.2fa_disabled', $user->email);

        return redirect()->route('settings.index')->with('success', 'A kétfaktoros hitelesítés kikapcsolva.');
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $this->requirePassword($request);
        $user = $request->user();
        if (! $user->hasTwoFactor()) {
            return redirect()->route('settings.index')->with('error', 'A kétfaktoros hitelesítés nincs bekapcsolva.');
        }
        $plainCodes = Totp::recoveryCodes();
        $hashed = array_map(fn ($c) => password_hash(str_replace('-', '', $c), PASSWORD_BCRYPT), $plainCodes);
        $user->forceFill(['recovery_codes' => $hashed])->save();
        $request->session()->flash('new_recovery_codes', $plainCodes);
        AuditLogger::log('settings.recovery_codes_regenerated', $user->email);

        return redirect()->route('settings.index')->with('success', 'Új helyreállítási kódok generálva. A korábbiak érvénytelenek.');
    }
}
