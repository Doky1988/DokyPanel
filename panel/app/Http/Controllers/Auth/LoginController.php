<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\AuthLog;
use App\Support\LoginChallenge;
use App\Support\PmaSession;
use App\Support\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    private const LOGIN_ATTEMPTS_PER_EMAIL = 5;

    private const LOGIN_ATTEMPTS_PER_IP = 20;

    private const LOGIN_DECAY_SECONDS = 60;

    public function show(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:200'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $emailKey = Str::lower($data['email']);
        $throttleKey = 'login:'.$emailKey.'|'.$request->ip();
        $ipThrottleKey = 'login-ip:'.$request->ip();
        $accountThrottleKey = 'login-account:'.hash('sha256', $emailKey);
        $emailBlocked = RateLimiter::tooManyAttempts($throttleKey, self::LOGIN_ATTEMPTS_PER_EMAIL);
        $ipBlocked = RateLimiter::tooManyAttempts($ipThrottleKey, self::LOGIN_ATTEMPTS_PER_IP);
        $accountBlocked = RateLimiter::tooManyAttempts($accountThrottleKey, 30);
        if ($emailBlocked || $ipBlocked || $accountBlocked) {
            $seconds = max(
                $emailBlocked ? RateLimiter::availableIn($throttleKey) : 0,
                $ipBlocked ? RateLimiter::availableIn($ipThrottleKey) : 0,
                $accountBlocked ? RateLimiter::availableIn($accountThrottleKey) : 0,
            );

            throw ValidationException::withMessages([
                'email' => "Túl sok sikertelen próbálkozás. Próbáld újra {$seconds} másodperc múlva.",
            ]);
        }

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);
            RateLimiter::hit($ipThrottleKey, self::LOGIN_DECAY_SECONDS);
            RateLimiter::hit($accountThrottleKey, 900);
            AuthLog::loginFailed($request, $data['email']);
            AuditLogger::log('login.failed', $data['email']);
            throw ValidationException::withMessages([
                'email' => 'Hibás e-mail cím vagy jelszó.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($ipThrottleKey);
        $remember = (bool) ($data['remember'] ?? false);

        if ($user->hasTwoFactor()) {
            $request->session()->regenerate();
            $request->session()->forget(['2fa_passed', '2fa_state']);
            LoginChallenge::start($request, $user, $remember);

            return redirect()->route('two-factor.show');
        }

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put([
            '2fa_passed' => true,
            '2fa_state' => $user->twoFactorSessionState(),
        ]);
        $user->markLogin($request->ip());
        AuditLogger::log('login.success', $user->email, 'Kétfaktoros hitelesítés nélkül');

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        PmaSession::destroy($request->session()->get('pma_session_id'));
        PmaSession::forgetCookie();
        if ($user = $request->user()) {
            AuditLogger::log('logout', $user->email);
            $user->trustedDevices()->delete();
        }
        TrustedDevices::logoutBrowser($request);

        return redirect()->route('login');
    }
}
