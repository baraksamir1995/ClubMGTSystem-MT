<?php

namespace App\Http\Middleware;

use App\Support\GymAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates the members-export endpoints on the super-admin "Allow Members
 * Export" switch. Runs after RequireGymId (so the gym is known to be
 * active) and alongside the caller's own permission middleware — this only
 * ever removes access, it never grants it.
 */
class RequireMembersExport
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! GymAccess::bypasses($user)
            && ! (GymAccess::forGym($user?->gym_id)['members_export_enabled'] ?? false)) {
            return GymAccess::exportDisabledResponse();
        }

        return $next($request);
    }
}
