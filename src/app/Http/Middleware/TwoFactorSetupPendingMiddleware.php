<?php

namespace App\Http\Middleware;

use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class TwoFactorSetupPendingMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            return $next($request);
        }

        if (
            ! $request->session()->exists('login.id') ||
            ! $request->session()->exists('login.setup')
        ) {
            throw new InvalidMultiFactorAuthException(
                'Challenged User is missing from setup session'
            );
        }

        return $next($request);
    }
}
