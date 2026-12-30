<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Staff\StaffAuthController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires password + TOTP re-verification within the configured window; the typed form is restored
 * afterwards. People without two-factor sign-in are sent to My account to turn it on first.
 */
class RequireStepUp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->hasMfa()) {
            return StaffAuthController::mfaRequired();
        }
        $at = (int) $request->session()->get('step_up_at', 0);
        if (now()->timestamp - $at > config('rbac.step_up_minutes') * 60) {
            if ($request->isMethod('GET')) {
                $request->session()->put('url.intended', $request->fullUrl());
            } else {
                $request->session()->put('url.intended', url()->previous());
                // Keep what was typed (never passwords, keys or tokens), so the form is filled in again after the check.
                $keep = collect($request->except(['_token', '_method']))->reject(fn ($v, $k) => preg_match('/password|secret|_key$|^key$|token$|^code$|otp/i', (string) $k))->all();
                $request->session()->put('step_up_input', $keep);
            }

            return redirect()->route('staff.step-up')->with('status', 'Please confirm your identity to continue.');
        }

        return $next($request);
    }
}
