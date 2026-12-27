<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\AuthLog;
use App\Support\Totp;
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
        if (! $request->session()->has('login_user_id')) {
            return redirect()->route('login');
        }

        return view('auth.two-factor');
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        $userId = $request->session()->get('login_user_id');
        if (! $userId) {
            return redirect()->route('login');
        }

        $key = 'two-factor:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 6)) {
            $seconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages([
                'code' => "Túl sok hibás kód. Próbáld újra {$seconds} másodperc múlva.",
            ]);
        }

        $user = User::find($userId);
        if (! $user) {
            $request->session()->forget(['login_user_id', 'login_remember']);

            return redirect()->route('login');
        }

        $code = trim((string) $request->input('code'));
        $valid = Totp::verify((string) $user->totp_secret, $code);
        $method = 'TOTP';

        if (! $valid && str_contains($code, '-')) {
            $valid = $user->useRecoveryCode($code);
            $method = 'helyreállítási kód';
        }

        if (! $valid) {
            RateLimiter::hit($key, 60);
            AuthLog::twoFactorFailed($request, $user->email);
            AuditLogger::log('login.2fa_failed', $user->email);
            throw ValidationException::withMessages([
                'code' => 'Hibás hitelesítő kód.',
            ]);
        }

        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull('login_remember', false);
        $request->session()->forget('login_user_id');

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put('2fa_passed', true);
        $user->markLogin($request->ip());
        AuditLogger::log('login.success', $user->email, 'Második faktor: '.$method);

        return redirect()->intended(route('dashboard'));
    }
}
