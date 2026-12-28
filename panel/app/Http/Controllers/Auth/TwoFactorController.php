<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\AuthLog;
use App\Support\LoginChallenge;
use App\Support\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $pending = LoginChallenge::pendingUser($request);
        if ($pending && $pending->hasTwoFactor()) {
            return view('auth.two-factor');
        }
        if ($pending) {
            LoginChallenge::clear($request);
        }

        $user = $request->user();
        if ($user && $user->hasTwoFactor()) {
            $passed = $request->session()->get('2fa_passed', false) === true;
            $state = (string) $request->session()->get('2fa_state', '');
            if ($passed && hash_equals($user->twoFactorSessionState(), $state)) {
                return redirect()->route('dashboard');
            }

            if (Auth::guard('web')->viaRemember()) {
                $device = TrustedDevices::validate($request, $user);
                if ($device !== null) {
                    $request->session()->put([
                        '2fa_passed' => true,
                        '2fa_state' => $user->twoFactorSessionState(),
                    ]);
                    AuditLogger::log('login.trusted_device', $user->email, $device->browserLabel());

                    return redirect()->intended(route('dashboard'));
                }
            }

            TrustedDevices::logoutBrowser($request, $user);

            return redirect()->route('login')
                ->with('error', 'Jelentkezz be újra e-mail címmel, jelszóval és kétfaktoros kóddal.');
        }

        return redirect()->route($user ? 'dashboard' : 'login');
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        $user = LoginChallenge::pendingUser($request);
        if (! $user || ! $user->hasTwoFactor()) {
            if (Auth::check() && ! ($request->session()->get('2fa_passed') === true)) {
                TrustedDevices::logoutBrowser($request, $request->user());
            }

            return redirect()->route('login')
                ->with('error', 'A belépési folyamat lejárt. Jelentkezz be újra e-mail címmel és jelszóval.');
        }

        $ipKey = 'two-factor:'.$request->ip();
        $accountKey = 'two-factor-account:'.$user->id;
        if (RateLimiter::tooManyAttempts($ipKey, 6) || RateLimiter::tooManyAttempts($accountKey, 20)) {
            $seconds = max(
                RateLimiter::availableIn($ipKey),
                RateLimiter::availableIn($accountKey),
            );
            throw ValidationException::withMessages([
                'code' => "Túl sok hibás kód. Próbáld újra {$seconds} másodperc múlva.",
            ]);
        }

        $code = trim((string) $request->input('code'));
        $method = $user->consumeSecondFactor($code);

        if ($method === null) {
            RateLimiter::hit($ipKey, 60);
            RateLimiter::hit($accountKey, 900);
            AuthLog::twoFactorFailed($request, $user->email);
            AuditLogger::log('login.2fa_failed', $user->email);
            throw ValidationException::withMessages([
                'code' => 'Hibás hitelesítő kód.',
            ]);
        }

        RateLimiter::clear($ipKey);
        $remember = (bool) $request->session()->pull('login_remember', false);
        LoginChallenge::clear($request);

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put([
            '2fa_passed' => true,
            '2fa_state' => $user->twoFactorSessionState(),
        ]);
        if ($remember && $user->hasTwoFactor()) {
            TrustedDevices::issue($user, $request);
        }
        $user->markLogin($request->ip());
        AuditLogger::log('login.success', $user->email, 'Második faktor: '.$method);

        return redirect()->intended(route('dashboard'));
    }
}
