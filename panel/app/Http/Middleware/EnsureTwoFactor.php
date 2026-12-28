<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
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

        $request->session()->put('url.intended', $request->fullUrl());

        return redirect()->route('two-factor.show');
    }
}
