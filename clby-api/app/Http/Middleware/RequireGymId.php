<?php

namespace App\Http\Middleware;

use App\Support\GymAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entry gate for every gym-scoped route group (member, admin, coach).
 *
 * Besides requiring a gym association it is the central enforcement point
 * for gym suspension: a suspended gym is treated as unreachable for all of
 * its users — owners, staff, coaches and members alike. Because users carry
 * a single gym_id, this blocks only the suspended gym and never the user's
 * account as such (auth, /me and logout live outside these groups).
 *
 * Super-admins bypass so they keep management access. System traffic that
 * must keep flowing (Paymob webhooks, scheduled jobs) never passes through
 * this middleware.
 */
class RequireGymId
{
    /**
     * Recovery operations a suspended gym's users may still perform. Account
     * deletion is a user right (App Store guideline 5.1.1(v)) that a gym
     * suspension must not take away.
     */
    private const SUSPENSION_ALLOWLIST = [
        'DELETE api/members/account',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->gym_id) {
            return response()->json(['message' => 'No gym association found.'], 403);
        }

        if (! GymAccess::bypasses($user)
            && ! in_array($request->method().' '.$request->path(), self::SUSPENSION_ALLOWLIST, true)
            && GymAccess::isSuspended($user->gym_id)) {
            return GymAccess::suspendedResponse($user);
        }

        return $next($request);
    }
}
