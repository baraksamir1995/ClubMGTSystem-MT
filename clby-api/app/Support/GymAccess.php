<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for the super-admin access controls on a gym:
 * operational status (active / suspended) and the members-export feature.
 *
 * Read straight from the gyms row on every call — never cached and never
 * taken from the token or the client — so a suspension applies to sessions
 * that are already signed in on their very next request.
 */
final class GymAccess
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    public const CODE_SUSPENDED = 'GYM_SUSPENDED';
    public const CODE_EXPORT_DISABLED = 'MEMBERS_EXPORT_DISABLED';

    /** Shown to dashboard users (owners, staff, coaches). */
    public const MESSAGE_SUSPENDED_STAFF = 'Access to this gym has been temporarily suspended. Please contact CLBY support for further assistance.';
    /** Shown to members (mobile app). */
    public const MESSAGE_SUSPENDED_MEMBER = 'Access to this gym has been temporarily suspended. Please contact your gym management for further assistance.';
    public const MESSAGE_EXPORT_DISABLED = 'Members export has been disabled for this gym. Please contact CLBY support for assistance.';

    /** @return array{status: string, members_export_enabled: bool}|null */
    public static function forGym(?string $gymId): ?array
    {
        if (! $gymId) {
            return null;
        }

        $row = DB::table('gyms')->where('id', $gymId)->first();

        if (! $row) {
            return null;
        }

        // `?? default` keeps a missing column (pre-migration schema, hand-built
        // test tables) on the safe side: active, export available.
        return [
            'status' => ($row->operational_status ?? null) ?: self::STATUS_ACTIVE,
            'members_export_enabled' => (bool) ($row->members_export_enabled ?? true),
        ];
    }

    public static function isSuspended(?string $gymId): bool
    {
        return (self::forGym($gymId)['status'] ?? self::STATUS_ACTIVE) === self::STATUS_SUSPENDED;
    }

    /** Super-admins manage suspended gyms; nobody else is exempt. */
    public static function bypasses(mixed $user): bool
    {
        return ($user->role ?? null) === 'super_admin';
    }

    public static function suspendedResponse(mixed $user): JsonResponse
    {
        $message = in_array($user->role ?? null, ['gym_admin', 'staff', 'trainer'], true)
            ? self::MESSAGE_SUSPENDED_STAFF
            : self::MESSAGE_SUSPENDED_MEMBER;

        return response()->json([
            'success' => false,
            'code' => self::CODE_SUSPENDED,
            'message' => $message,
        ], 403);
    }

    public static function exportDisabledResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => self::CODE_EXPORT_DISABLED,
            'message' => self::MESSAGE_EXPORT_DISABLED,
        ], 403);
    }
}
