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

        // Ha az emlékező süti hozta vissza a felhasználót, egy érvényes
        // megbízható eszköz token ugyanazzal a lejárattal folytatja a belépést.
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
            // Ha az emlékező süti érvényes, de a megbízható eszköz nem, a 2FA
            // sikere után újra ki kell adni mindkettőt a közös lejárattal.
            $request->session()->put('login_remember', true);
        }

        $request->session()->put('url.intended', $request->fullUrl());

        return redirect()->route('two-factor.show');
    }
}
