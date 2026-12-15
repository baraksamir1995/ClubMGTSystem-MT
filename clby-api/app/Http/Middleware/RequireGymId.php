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
     * Recovery operations a suspended gym's users may still perform, as
     * "METHOD path-regex". Account deletion is a user right (App Store
     * guideline 5.1.1(v)) that a suspension must not take away. The billing
     * reminders let the owner see and report payment of the CLBY invoices a
     * suspension is most often about (owner-only inside the controller).
     */
    private const SUSPENSION_ALLOWLIST = [
        'DELETE #^api/members/account$#',
        'GET #^api/billing/reminders$#',
        'POST #^api/billing/reminders/[^/]+/(settle|dismiss)$#',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->gym_id) {
            return response()->json(['message' => 'No gym association found.'], 403);
        }

        if (! GymAccess::bypasses($user)
            && ! $this->isRecoveryOperation($request)
            && GymAccess::isSuspended($user->gym_id)) {
            return GymAccess::suspendedResponse($user);
        }

        return $next($request);
    }

    private function isRecoveryOperation(Request $request): bool
    {
        foreach (self::SUSPENSION_ALLOWLIST as $entry) {
            [$method, $pattern] = explode(' ', $entry, 2);
            if ($request->method() === $method && preg_match($pattern, $request->path())) {
                return true;
            }
        }

        return false;
    }
}
