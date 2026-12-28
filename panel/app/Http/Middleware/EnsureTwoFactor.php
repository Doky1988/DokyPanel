<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Support\TrustedDevices;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->hasTwoFactor()) {
            return $next($request);
        }

        $passed = $request->session()->get('2fa_passed', false) === true;
        $state = (string) $request->session()->get('2fa_state', '');
        if ($passed && hash_equals($user->twoFactorSessionState(), $state)) {
            return $next($request);
        }

        // Ha az emlékező süti hozta vissza a felhasználót, csak érvényes
        // megbízható eszköz token esetén folytatódhat a belépés. Ha a token
        // hiányzik, lejárt vagy visszavonták, nem 2FA-t kérünk külön: a teljes
        // belépés (jelszó + 2FA) szükséges, mindkét süti törlésével.
        if (Auth::guard('web')->viaRemember()) {
            $device = TrustedDevices::validate($request, $user);
            if ($device !== null) {
                $request->session()->put([
                    '2fa_passed' => true,
                    '2fa_state' => $user->twoFactorSessionState(),
                ]);
                AuditLogger::log('login.trusted_device', $user->email, $device->browserLabel());

                return $next($request);
            }
        }

        TrustedDevices::logoutBrowser($request, $user);

        return redirect()->route('login')
            ->with('error', 'A megbízható eszköz már nem érvényes. Jelentkezz be újra e-mail címmel, jelszóval és kétfaktoros kóddal.');
    }
}
