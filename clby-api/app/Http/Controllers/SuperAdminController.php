<?php

namespace App\Http\Controllers;

use App\Models\Gym;
use App\Models\User;
use App\Services\GymProvisioningService;
use App\Support\GymAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SuperAdminController extends Controller
{
    /**
     * List all gyms with stats.
     */
    public function index(): JsonResponse
    {
        $gyms = Gym::withCount(['members', 'branches'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn (Gym $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'city' => $g->city,
                'country' => $g->country,
                'logo_url' => $g->logo_url,
                'is_active' => $g->is_active,
                'operational_status' => $g->operational_status ?? GymAccess::STATUS_ACTIVE,
                'members_export_enabled' => (bool) ($g->members_export_enabled ?? true),
                'members_count' => $g->members_count,
                'branches_count' => $g->branches_count,
                'max_branches' => $g->max_branches,
                'created_at' => $g->created_at,
            ]);

        return response()->json(['data' => $gyms]);
    }

    /**
     * Show a single gym with its admin.
     */
    public function show(string $id): JsonResponse
    {
        $gym = Gym::withCount(['members', 'branches', 'classes', 'membershipPlans'])
            ->findOrFail($id);

        $admin = User::where('gym_id', $id)
            ->where('role', 'gym_admin')
            ->first(['id', 'full_name', 'email', 'phone', 'created_at']);

        return response()->json([
            'data' => $gym,
            'admin' => $admin,
            'access_controls' => $this->accessControls($gym),
        ]);
    }

    // ─── Access & feature controls ──────────────────────────────────────────

    /**
     * Suspend a gym. Blocks every gym-scoped API call for its owners, staff,
     * coaches and members (RequireGymId) from their next request on. Touches
     * no business data: memberships, bookings, payments and their dates are
     * left exactly as they are, and system flows (Paymob webhooks, scheduled
     * jobs) keep running.
     */
    public function suspend(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);
        $reason = trim($validated['reason'] ?? '') ?: null;

        return DB::transaction(function () use ($request, $id, $reason) {
            $gym = Gym::lockForUpdate()->findOrFail($id);

            if (($gym->operational_status ?? GymAccess::STATUS_ACTIVE) === GymAccess::STATUS_SUSPENDED) {
                return response()->json(['error' => 'Gym is already suspended.', 'code' => 'ALREADY_SUSPENDED'], 409);
            }

            $gym->forceFill([
                'operational_status' => GymAccess::STATUS_SUSPENDED,
                'suspended_at' => now(),
                'suspended_by' => $request->user()->id,
                'suspension_reason' => $reason,
            ])->save();

            $this->logControlEvent($request, $gym, 'gym_suspended', GymAccess::STATUS_ACTIVE, GymAccess::STATUS_SUSPENDED, $reason);

            return response()->json(['data' => $this->accessControls($gym->fresh())]);
        });
    }

    /**
     * Lift a suspension. Restores access exactly as it was: feature switches
     * (e.g. members export) are independent and are not reset.
     */
    public function reactivate(Request $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id) {
            $gym = Gym::lockForUpdate()->findOrFail($id);

            if (($gym->operational_status ?? GymAccess::STATUS_ACTIVE) !== GymAccess::STATUS_SUSPENDED) {
                return response()->json(['error' => 'Gym is not suspended.', 'code' => 'NOT_SUSPENDED'], 409);
            }

            // Keep the suspension's reason in the audit trail, not on the row.
            $previousReason = $gym->suspension_reason;

            $gym->forceFill([
                'operational_status' => GymAccess::STATUS_ACTIVE,
                'suspended_at' => null,
                'suspended_by' => null,
                'suspension_reason' => null,
            ])->save();

            $this->logControlEvent($request, $gym, 'gym_reactivated', GymAccess::STATUS_SUSPENDED, GymAccess::STATUS_ACTIVE, $previousReason);

            return response()->json(['data' => $this->accessControls($gym->fresh())]);
        });
    }

    /** Gym-level feature switches owned by CLBY (currently: members export). */
    public function updateFeatures(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'members_export_enabled' => 'required|boolean',
        ]);

        return DB::transaction(function () use ($request, $id, $validated) {
            $gym = Gym::lockForUpdate()->findOrFail($id);

            $previous = (bool) ($gym->members_export_enabled ?? true);
            $next = (bool) $validated['members_export_enabled'];

            if ($previous !== $next) {
                $gym->forceFill(['members_export_enabled' => $next])->save();
                $this->logControlEvent(
                    $request, $gym,
                    $next ? 'members_export_enabled' : 'members_export_disabled',
                    $previous ? 'enabled' : 'disabled',
                    $next ? 'enabled' : 'disabled',
                );
            }

            return response()->json(['data' => $this->accessControls($gym->fresh())]);
        });
    }

    public function controlEvents(string $id): JsonResponse
    {
        // Allowed for deleted gyms too: the trail outlives the gym.
        $events = DB::table('gym_control_events')
            ->where('gym_id', $id)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'gym_id', 'gym_name', 'action', 'previous_value', 'new_value', 'actor_id', 'actor_name', 'reason', 'created_at']);

        return response()->json(['data' => $events]);
    }

    private function accessControls(Gym $gym): array
    {
        $suspendedBy = $gym->suspended_by
            ? User::where('id', $gym->suspended_by)->first(['id', 'full_name', 'email'])
            : null;

        return [
            'operational_status' => $gym->operational_status ?? GymAccess::STATUS_ACTIVE,
            'suspended_at' => $gym->suspended_at,
            'suspension_reason' => $gym->suspension_reason,
            'suspended_by' => $suspendedBy ? [
                'id' => $suspendedBy->id,
                'full_name' => $suspendedBy->full_name,
                'email' => $suspendedBy->email,
            ] : null,
            'members_export_enabled' => (bool) ($gym->members_export_enabled ?? true),
        ];
    }

    /**
     * Append-only. Runs inside the caller's transaction on purpose: unlike
     * activity logs, a control change must not land without its audit row.
     */
    private function logControlEvent(Request $request, Gym $gym, string $action, ?string $previous, ?string $new, ?string $reason = null): void
    {
        DB::table('gym_control_events')->insert([
            'gym_id' => $gym->id,
            'gym_name' => $gym->name,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_id' => $request->user()->id,
            'actor_name' => $request->user()->full_name ?? $request->user()->email,
            'reason' => $reason,
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    /**
     * Create a new gym with admin account, default branch, studio, and schedule settings.
     */
    public function store(Request $request, GymProvisioningService $provisioning): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'admin_email' => 'required|email|unique:profiles,email',
            'admin_password' => 'required|string|min:6',
            'admin_name' => 'required|string|max:255',
            'city' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:20',
            'timezone' => 'nullable|string|max:50',
            'currency' => 'nullable|string|max:10',
            'max_branches' => 'nullable|integer|min:1|max:100',
        ]);

        // Shared with self-onboarding approval so both paths build the same tenant.
        $gym = $provisioning->provision($validated)['gym'];

        return response()->json(['data' => $gym], 201);
    }

    /**
     * Toggle gym active status.
     */
    public function toggleActive(string $id): JsonResponse
    {
        $gym = Gym::findOrFail($id);
        // is_active is deliberately not in Gym::$fillable (tenant-facing
        // GymController::update must never flip it), so update() silently
        // dropped it and this toggle was a no-op. Set it explicitly.
        $gym->forceFill(['is_active' => ! $gym->is_active])->save();

        return response()->json(['data' => $gym]);
    }

    /**
     * Update gym settings (e.g. max_branches).
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $gym = Gym::findOrFail($id);

        $validated = $request->validate([
            'max_branches' => 'sometimes|integer|min:1|max:100',
            'name' => 'sometimes|string|max:255',
        ]);

        $gym->update($validated);

        return response()->json(['data' => $gym]);
    }

    /**
     * Delete a gym and all associated data.
     */
    public function destroy(string $id): JsonResponse
    {
        $gym = Gym::findOrFail($id);
        $gymName = $gym->name;

        DB::transaction(function () use ($id) {
            // Delete in dependency order
            DB::table('attendance_logs')->whereIn('gym_member_id', function ($q) use ($id) {
                $q->select('id')->from('gym_members')->where('gym_id', $id);
            })->delete();
            DB::table('payments')->where('gym_id', $id)->delete();
            DB::table('member_memberships')->whereIn('gym_member_id', function ($q) use ($id) {
                $q->select('id')->from('gym_members')->where('gym_id', $id);
            })->delete();
            DB::table('gym_members')->where('gym_id', $id)->delete();
            DB::table('class_sessions')->whereIn('class_id', function ($q) use ($id) {
                $q->select('id')->from('classes')->where('gym_id', $id);
            })->delete();
            DB::table('classes')->where('gym_id', $id)->delete();
            DB::table('studios')->where('gym_id', $id)->delete();
            DB::table('branches')->where('gym_id', $id)->delete();
            DB::table('membership_plans')->where('gym_id', $id)->delete();
            DB::table('schedule_settings')->where('gym_id', $id)->delete();
            DB::table('staff_members')->where('gym_id', $id)->delete();
            DB::table('trainer_profiles')->where('gym_id', $id)->delete();
            DB::table('profiles')->where('gym_id', $id)->delete();

            Gym::destroy($id);
        });

        return response()->json(['message' => "Gym '{$gymName}' deleted"]);
    }
}
