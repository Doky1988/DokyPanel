<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\SupportAccess;
use App\Support\SupportAudit;
use App\Support\Totp;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
        return $this->settingsView($request, $agent);
    }

    private function settingsView(Request $request, AgentClient $agent, array $overrides = []): View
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

        $support = $overrides['support'] ?? null;
        $supportError = $overrides['support_error'] ?? null;
        if ($support === null && $supportError === null) {
            try {
                $support = $agent->supportStatus();
                SupportAudit::syncLastEnded($support);
            } catch (AgentException $e) {
                $support = null;
                $supportError = $e->getMessage();
            }
        }
        $support = is_array($support) ? $support : null;
        $supportPrivateKey = isset($overrides['private_key']) ? (string) $overrides['private_key'] : null;
        if ($supportPrivateKey === '') {
            $supportPrivateKey = null;
        }
        $supportPackage = $support && $supportPrivateKey
            ? SupportAccess::connectionPackage($support, $supportPrivateKey)
            : null;

        return view('settings.index', [
            'user' => $request->user(),
            'setup' => $setup,
            'newRecoveryCodes' => $request->session()->get('new_recovery_codes'),
            'laravelInstalled' => $laravelInstalled,
            'laravelInfo' => $laravelInfo,
            'laravelError' => $laravelError,
            'laravelUpdate' => $laravelUpdate,
            'support' => $support,
            'supportError' => $supportError,
            'supportPrivateKey' => $supportPrivateKey,
            'supportPackage' => $supportPackage,
            'supportFingerprint' => SupportAccess::fingerprint($support),
        ]);
    }

    public function supportStart(Request $request, AgentClient $agent): View|RedirectResponse|Response
    {
        $this->requirePassword($request);

        $data = $request->validate([
            'mode' => ['required', Rule::in(array_keys(SupportAccess::MODES))],
            'duration_hours' => ['required', 'integer', Rule::in(SupportAccess::DURATIONS)],
            'confirm_fix' => ['nullable', 'boolean'],
        ], [
            'mode.required' => 'Válassz támogatási módot.',
            'mode.in' => 'Érvénytelen támogatási mód.',
            'duration_hours.required' => 'Válassz időtartamot.',
            'duration_hours.integer' => 'Az időtartam 1, 2, 4, 8 vagy 12 óra lehet.',
            'duration_hours.in' => 'Az időtartam 1, 2, 4, 8 vagy 12 óra lehet.',
            'confirm_fix.boolean' => 'Érvénytelen megerősítés.',
        ], [
            'mode' => 'mód',
            'duration_hours' => 'időtartam',
            'confirm_fix' => 'megerősítés',
        ]);

        $mode = (string) $data['mode'];
        if ($mode === 'fix' && ! $request->boolean('confirm_fix')) {
            throw ValidationException::withMessages([
                'confirm_fix' => 'A javítási módhoz külön meg kell erősítened, hogy ideiglenes teljes sudo hozzáférést engedélyezel.',
            ]);
        }

        try {
            $res = $agent->supportStart($mode, (int) $data['duration_hours']);
        } catch (AgentException $e) {
            return redirect()->route('settings.index')
                ->withInput($request->only('mode', 'duration_hours', 'confirm_fix'))
                ->with('error', 'A támogatási hozzáférés nem indítható el: '.$e->getMessage());
        }

        $support = is_array($res['support'] ?? null) ? $res['support'] : null;
        $privateKey = (string) ($res['private_key'] ?? '');
        if (! $support || empty($support['active']) || $privateKey === '') {
            return redirect()->route('settings.index')
                ->with('error', 'Az agent hiányos választ adott a támogatási hozzáférés indításakor.');
        }

        SupportAudit::logStart($support, (int) $data['duration_hours'], $mode);
        $request->session()->flash('success', 'A támogatási hozzáférés elindult. A privát kulcs csak ezen az oldalon, most látható – később már nem jelenik meg újra.');

        $view = $this->settingsView($request, $agent, [
            'support' => $support,
            'private_key' => $privateKey,
        ]);

        return response()->view('settings.index', $view->getData())
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    public function supportStop(Request $request, AgentClient $agent): RedirectResponse
    {
        try {
            $res = $agent->supportStop();
        } catch (AgentException $e) {
            AuditLogger::log('settings.support.stop', 'Hiba', mb_substr($e->getMessage(), 0, 500));

            return redirect()->route('settings.index')
                ->with('error', 'A támogatási hozzáférés megszakítása sikertelen: '.$e->getMessage());
        }

        if (! empty($res['stopped'])) {
            $ended = is_array($res['ended'] ?? null)
                ? $res['ended']
                : (is_array($res['support']['last_ended'] ?? null) ? $res['support']['last_ended'] : null);
            if ($ended) {
                SupportAudit::logEnded($ended, 'Azonnali megszakítás a panelről.');
            } else {
                AuditLogger::log('settings.support.stop', 'Megszakítva', 'Azonnali megszakítás a panelről.');
            }

            return redirect()->route('settings.index')
                ->with('success', 'A támogatási hozzáférés megszakítva. A kulcs és a sudo-engedély azonnal törlődött, az aktív kapcsolatok lezárultak.');
        }

        // Mindig GET-es oldalra irányítunk vissza: a támogatás indítása POST
        // válaszként jeleníti meg a kulcsot, ezért a back() a POST-os címre
        // vinne vissza, ami 405 Method Not Allowed hibát okozna.
        return redirect()->route('settings.index')
            ->with('warning', 'Jelenleg nincs aktív támogatási munkamenet.');
    }

    public function supportStatus(Request $request, AgentClient $agent): JsonResponse
    {
        try {
            $support = $agent->supportStatus();
            SupportAudit::syncLastEnded($support);
        } catch (AgentException $e) {
            return response()->json(['error' => $e->getMessage()], 503)
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        $active = ! empty($support['active']);

        return response()->json([
            'active' => $active,
            'connected' => ! empty($support['connected']),
            'remaining_seconds' => SupportAccess::remainingSeconds($support),
            'fingerprint' => SupportAccess::fingerprint($support),
            'card_html' => view('settings._support_card', [
                'support' => $support,
                'supportError' => null,
            ])->render(),
            'banner_html' => $active
                ? view('partials.support-banner', ['support' => $support])->render()
                : '',
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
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
