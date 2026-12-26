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
        if ($user && $user->hasTwoFactor() && ! $request->session()->get('2fa_passed', false)) {
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('two-factor.show');
        }

        return $next($request);
    }
}
