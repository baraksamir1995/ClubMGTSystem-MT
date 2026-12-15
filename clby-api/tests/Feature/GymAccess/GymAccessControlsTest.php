<?php

namespace Tests\Feature\GymAccess;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Super-admin access & feature controls: gym suspension (enforced centrally
 * in RequireGymId) and the per-gym "Allow Members Export" switch.
 *
 * Legacy tables are built by hand (sqlite), the real access-controls
 * migration runs on top so its portability is checked too.
 */
class GymAccessControlsTest extends TestCase
{
    private string $gymA;
    private string $gymB;
    private User $superAdmin;
    private User $adminA;
    private User $memberA;
    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSchema();

        $this->gymA = $this->makeGym('Gym A');
        $this->gymB = $this->makeGym('Gym B');

        $this->superAdmin = $this->makeUser('super_admin', null, 'Platform Owner');
        $this->adminA = $this->makeUser('gym_admin', $this->gymA);
        $this->memberA = $this->makeUser('member', $this->gymA);
        $this->adminB = $this->makeUser('gym_admin', $this->gymB);
    }

    private function buildSchema(): void
    {
        Schema::create('gyms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('city')->nullable();
            $t->string('country')->nullable();
            $t->string('logo_url')->nullable();
            $t->string('cover_image_url')->nullable();
            $t->text('description')->nullable();
            $t->string('category')->nullable();
            $t->text('services')->nullable();
            $t->string('timezone')->default('UTC');
            $t->boolean('is_active')->default(true);
            $t->integer('max_branches')->default(1);
            $t->timestampsTz();
        });
        Schema::create('profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->string('email');
            $t->string('password')->nullable();
            $t->string('full_name')->nullable();
            $t->string('phone')->nullable();
            $t->string('photo_url')->nullable();
            $t->date('date_of_birth')->nullable();
            $t->string('gender')->nullable();
            $t->string('role')->default('member');
            $t->uuid('gym_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('email_verified')->default(true);
            $t->boolean('must_reset_password')->default(false);
            $t->softDeletesTz();
            $t->timestampsTz();
        });
        Schema::create('gym_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('gym_id');
            $t->uuid('user_id')->nullable();
            $t->string('member_number')->nullable();
            $t->string('status')->default('active');
            $t->text('notes')->nullable();
            $t->timestampTz('joined_at')->nullable();
            $t->softDeletesTz();
            $t->timestampsTz();
        });
        Schema::create('membership_plans', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('gym_id');
            $t->string('name')->default('Plan');
            $t->string('plan_type')->default('duration');
            $t->softDeletesTz();
        });
        Schema::create('branches', function ($t) { $t->uuid('id')->primary(); $t->uuid('gym_id'); });
        Schema::create('classes', function ($t) { $t->uuid('id')->primary(); $t->uuid('gym_id'); });
        Schema::create('member_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('gym_id')->nullable();
            $t->uuid('gym_member_id');
            $t->uuid('plan_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->uuid('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('staff_activity_logs', function ($t) {
            $t->uuid('id')->nullable(); $t->uuid('gym_id')->nullable(); $t->uuid('staff_id')->nullable();
            $t->string('staff_name')->nullable(); $t->string('action')->nullable(); $t->string('action_type')->nullable();
            $t->string('module')->nullable(); $t->text('description')->nullable(); $t->string('entity')->nullable();
            $t->string('entity_id')->nullable(); $t->text('details')->nullable(); $t->string('ip_address')->nullable();
            $t->timestampTz('created_at')->nullable();
        });

        Schema::create('gym_saas_invoices', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('gym_id')->nullable();
            $t->uuid('saas_tier_id')->nullable();
            $t->decimal('amount', 10, 2)->nullable();
            $t->string('currency')->default('EGP');
            $t->string('status')->default('pending');
            $t->timestampTz('billing_period_start')->nullable();
            $t->timestampTz('billing_period_end')->nullable();
            $t->timestampTz('paid_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        (require database_path('migrations/2026_10_03_100000_create_saas_invoice_settlement_requests.php'))->up();

        (require database_path('migrations/2026_12_15_170203_add_access_controls_to_gyms.php'))->up();
    }

    private function makeGym(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('gyms')->insert(['id' => $id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function makeUser(string $role, ?string $gymId, ?string $name = null): User
    {
        $id = (string) Str::uuid();
        DB::table('profiles')->insert([
            'id' => $id,
            'email' => $id.'@example.test',
            'password' => bcrypt('secret123'),
            'full_name' => $name ?? ucfirst($role),
            'role' => $role,
            'gym_id' => $gymId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::findOrFail($id);
    }

    private function suspend(string $gymId, ?string $reason = 'Unpaid invoice'): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->superAdmin);

        return $this->postJson("/api/super-admin/gyms/{$gymId}/suspend", ['reason' => $reason]);
    }

    private function gym(string $id): object
    {
        return DB::table('gyms')->where('id', $id)->first();
    }

    /* ── Defaults / migration ───────────────────────────────────── */

    public function test_existing_gyms_default_to_active_with_export_enabled(): void
    {
        $gym = $this->gym($this->gymA);
        $this->assertSame('active', $gym->operational_status);
        $this->assertTrue((bool) $gym->members_export_enabled);
    }

    /* ── Super-admin dashboard endpoints ────────────────────────── */

    public function test_super_admin_suspends_gym_and_it_is_audited(): void
    {
        $this->suspend($this->gymA)
            ->assertOk()
            ->assertJsonPath('data.operational_status', 'suspended')
            ->assertJsonPath('data.suspension_reason', 'Unpaid invoice')
            ->assertJsonPath('data.suspended_by.full_name', 'Platform Owner');

        $gym = $this->gym($this->gymA);
        $this->assertSame('suspended', $gym->operational_status);
        $this->assertSame($this->superAdmin->id, $gym->suspended_by);
        $this->assertNotNull($gym->suspended_at);

        $event = DB::table('gym_control_events')->where('gym_id', $this->gymA)->first();
        $this->assertSame('gym_suspended', $event->action);
        $this->assertSame('Gym A', $event->gym_name);
        $this->assertSame('active', $event->previous_value);
        $this->assertSame('suspended', $event->new_value);
        $this->assertSame($this->superAdmin->id, $event->actor_id);
        $this->assertSame('Unpaid invoice', $event->reason);

        // Show endpoint returns the controls; history endpoint the trail.
        $this->getJson("/api/super-admin/gyms/{$this->gymA}")
            ->assertOk()
            ->assertJsonPath('access_controls.operational_status', 'suspended');
        $this->getJson("/api/super-admin/gyms/{$this->gymA}/control-events")
            ->assertOk()
            ->assertJsonPath('data.0.action', 'gym_suspended');
    }

    public function test_suspending_twice_conflicts_and_reactivating_active_gym_conflicts(): void
    {
        $this->suspend($this->gymA)->assertOk();
        $this->suspend($this->gymA)->assertStatus(409)->assertJsonPath('code', 'ALREADY_SUSPENDED');

        $this->postJson("/api/super-admin/gyms/{$this->gymB}/reactivate")
            ->assertStatus(409)->assertJsonPath('code', 'NOT_SUSPENDED');
    }

    public function test_only_super_admins_can_change_controls(): void
    {
        foreach ([$this->adminA, $this->memberA] as $user) {
            Sanctum::actingAs($user);
            $this->postJson("/api/super-admin/gyms/{$this->gymA}/suspend")->assertForbidden();
            $this->postJson("/api/super-admin/gyms/{$this->gymA}/reactivate")->assertForbidden();
            $this->patchJson("/api/super-admin/gyms/{$this->gymA}/features", ['members_export_enabled' => false])->assertForbidden();
            $this->getJson("/api/super-admin/gyms/{$this->gymA}/control-events")->assertForbidden();
        }

        $gym = $this->gym($this->gymA);
        $this->assertSame('active', $gym->operational_status);
        $this->assertTrue((bool) $gym->members_export_enabled);
    }

    public function test_gym_admin_cannot_override_controls_through_settings(): void
    {
        DB::table('gyms')->where('id', $this->gymA)->update(['members_export_enabled' => false]);

        Sanctum::actingAs($this->adminA);
        $this->patchJson('/api/settings', [
            'members_export_enabled' => true,
            'operational_status' => 'active',
        ]);

        $this->assertFalse((bool) $this->gym($this->gymA)->members_export_enabled);
    }

    /* ── Suspension enforcement ─────────────────────────────────── */

    public function test_suspended_gym_blocks_admin_and_member_requests_with_structured_error(): void
    {
        $this->suspend($this->gymA)->assertOk();

        Sanctum::actingAs($this->adminA);
        $this->getJson('/api/members')
            ->assertForbidden()
            ->assertExactJson([
                'success' => false,
                'code' => 'GYM_SUSPENDED',
                'message' => 'Access to this gym has been temporarily suspended. Please contact CLBY support for further assistance.',
            ]);
        $this->postJson('/api/members', ['full_name' => 'X'])->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');
        $this->getJson('/api/exports/members')->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');

        Sanctum::actingAs($this->memberA);
        $this->getJson('/api/bookings')
            ->assertForbidden()
            ->assertJsonPath('code', 'GYM_SUSPENDED')
            ->assertJsonPath('message', 'Access to this gym has been temporarily suspended. Please contact your gym management for further assistance.');
        $this->postJson('/api/bookings', [])->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');
        $this->postJson('/api/memberships/purchase', [])->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');
        $this->postJson('/api/qr-token/generate', [])->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');
    }

    public function test_suspension_does_not_touch_business_data(): void
    {
        $memberId = (string) Str::uuid();
        DB::table('gym_members')->insert(['id' => $memberId, 'gym_id' => $this->gymA, 'user_id' => $this->memberA->id, 'status' => 'active']);
        DB::table('member_memberships')->insert(['id' => (string) Str::uuid(), 'gym_id' => $this->gymA, 'gym_member_id' => $memberId, 'status' => 'active']);
        $before = [DB::table('gym_members')->get()->toArray(), DB::table('member_memberships')->get()->toArray()];

        $this->suspend($this->gymA)->assertOk();
        $this->postJson("/api/super-admin/gyms/{$this->gymA}/reactivate")->assertOk();

        $this->assertEquals($before, [DB::table('gym_members')->get()->toArray(), DB::table('member_memberships')->get()->toArray()]);
    }

    public function test_me_stays_reachable_and_reports_suspension(): void
    {
        $this->suspend($this->gymA)->assertOk();

        Sanctum::actingAs($this->memberA);
        $res = $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('gym_access.status', 'suspended')
            ->assertJsonPath('gym_access.members_export_enabled', true);

        // The internal reason never reaches the gym's own users.
        $this->assertStringNotContainsString('Unpaid invoice', $res->getContent());
    }

    public function test_tenant_facing_gym_json_hides_suspension_reason(): void
    {
        $this->suspend($this->gymA)->assertOk();
        $gym = \App\Models\Gym::find($this->gymA)->toArray();

        $this->assertArrayNotHasKey('suspension_reason', $gym);
        $this->assertArrayNotHasKey('suspended_by', $gym);
    }

    public function test_existing_token_is_blocked_on_its_next_request(): void
    {
        $token = $this->adminA->createToken('dashboard')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->getJson('/api/members', $headers)->assertOk();

        DB::table('gyms')->where('id', $this->gymA)->update(['operational_status' => 'suspended']);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/members', $headers)->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');
        // Sign-out still works.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/logout', [], $headers)->assertOk();
    }

    public function test_other_gyms_are_unaffected(): void
    {
        $this->suspend($this->gymA)->assertOk();

        Sanctum::actingAs($this->adminB);
        $this->getJson('/api/members')->assertOk();
        $this->getJson('/api/exports/members')->assertOk();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('gym_access.status', 'active');
    }

    public function test_super_admin_attached_to_a_suspended_gym_keeps_access(): void
    {
        DB::table('profiles')->where('id', $this->superAdmin->id)->update(['gym_id' => $this->gymA]);
        $this->suspend($this->gymA)->assertOk();

        Sanctum::actingAs($this->superAdmin->fresh());
        $this->getJson('/api/members')->assertOk();
    }

    public function test_reactivation_restores_access_and_keeps_export_setting(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/super-admin/gyms/{$this->gymA}/features", ['members_export_enabled' => false])->assertOk();
        $this->suspend($this->gymA)->assertOk();

        $this->postJson("/api/super-admin/gyms/{$this->gymA}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.operational_status', 'active')
            ->assertJsonPath('data.suspension_reason', null)
            ->assertJsonPath('data.members_export_enabled', false);

        $event = DB::table('gym_control_events')->where('action', 'gym_reactivated')->first();
        $this->assertSame('Unpaid invoice', $event->reason);

        Sanctum::actingAs($this->adminA);
        $this->getJson('/api/members')->assertOk();
        $this->getJson('/api/exports/members')->assertForbidden()->assertJsonPath('code', 'MEMBERS_EXPORT_DISABLED');
    }

    /* ── Members export ─────────────────────────────────────────── */

    public function test_export_disabled_blocks_export_endpoints_only(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/super-admin/gyms/{$this->gymA}/features", ['members_export_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.members_export_enabled', false);

        $event = DB::table('gym_control_events')->where('gym_id', $this->gymA)->first();
        $this->assertSame('members_export_disabled', $event->action);
        $this->assertSame('enabled', $event->previous_value);
        $this->assertSame('disabled', $event->new_value);

        Sanctum::actingAs($this->adminA);
        foreach (['/api/exports/members', '/api/exports/memberships'] as $path) {
            $this->getJson($path)->assertForbidden()->assertExactJson([
                'success' => false,
                'code' => 'MEMBERS_EXPORT_DISABLED',
                'message' => 'Members export has been disabled for this gym. Please contact CLBY support for assistance.',
            ]);
        }
        // Normal member management is untouched.
        $this->getJson('/api/members')->assertOk();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('gym_access.members_export_enabled', false);

        // Another gym's switch is independent.
        Sanctum::actingAs($this->adminB);
        $this->getJson('/api/exports/members')->assertOk();
    }

    public function test_export_enabled_still_requires_the_existing_permission(): void
    {
        // Members cannot reach the admin export route even with export on.
        Sanctum::actingAs($this->memberA);
        $this->getJson('/api/exports/members')->assertForbidden();

        Sanctum::actingAs($this->adminA);
        $this->getJson('/api/exports/members')->assertOk();
    }

    public function test_feature_toggle_is_idempotent_and_only_audits_changes(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/super-admin/gyms/{$this->gymA}/features", ['members_export_enabled' => true])->assertOk();
        $this->assertSame(0, DB::table('gym_control_events')->count());

        $this->patchJson("/api/super-admin/gyms/{$this->gymA}/features", [])->assertStatus(422);
    }

    /* ── Review fixes ───────────────────────────────────────────── */

    public function test_suspended_owner_can_still_see_and_settle_platform_invoices(): void
    {
        $invoiceId = (string) Str::uuid();
        DB::table('gym_saas_invoices')->insert([
            'id' => $invoiceId, 'gym_id' => $this->gymA, 'status' => 'overdue',
            'billing_period_start' => now()->subMonth(), 'billing_period_end' => now(), 'created_at' => now(),
        ]);
        // A 24h snooze from before the suspension must not hide it.
        DB::table('gym_saas_invoices')->where('id', $invoiceId)->update(['reminder_dismissed_until' => now()->addDay()]);

        $this->suspend($this->gymA)->assertOk();

        Sanctum::actingAs($this->adminA);
        $this->getJson('/api/billing/reminders')->assertOk()->assertJsonPath('data.0.id', $invoiceId);
        $this->postJson("/api/billing/reminders/{$invoiceId}/settle")->assertSuccessful();
        $this->assertSame('awaiting_confirmation', DB::table('gym_saas_invoices')->where('id', $invoiceId)->value('status'));

        // Everything else in the gym stays blocked, and members still can't reach billing.
        $this->getJson('/api/members')->assertForbidden()->assertJsonPath('code', 'GYM_SUSPENDED');
        Sanctum::actingAs($this->memberA);
        $this->getJson('/api/billing/reminders')->assertForbidden();
    }

    public function test_members_list_is_capped_and_picker_is_slim(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $uid = (string) Str::uuid();
            DB::table('profiles')->insert(['id' => $uid, 'email' => "m{$i}@example.test", 'full_name' => "M{$i}", 'phone' => "PHONE-{$i}", 'role' => 'member', 'gym_id' => $this->gymA]);
            DB::table('gym_members')->insert(['id' => (string) Str::uuid(), 'gym_id' => $this->gymA, 'user_id' => $uid, 'member_number' => (string) $i, 'status' => 'active']);
        }

        Sanctum::actingAs($this->adminA);
        $this->getJson('/api/members?per_page=100000')->assertOk()->assertJsonCount(100, 'data')->assertJsonPath('per_page', 100);
        $this->getJson('/api/exports/members?per_page=100000')->assertOk()->assertJsonCount(100, 'data');

        $picker = $this->getJson('/api/member-picker')->assertOk()->assertJsonCount(105, 'data');
        $row = $picker->json('data.0');
        $this->assertArrayHasKey('full_name', $row);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertStringNotContainsString('PHONE-', $picker->getContent());

        // Members can't use the picker; a suspension blocks it like everything else.
        Sanctum::actingAs($this->memberA);
        $this->getJson('/api/member-picker')->assertForbidden();
    }
}
