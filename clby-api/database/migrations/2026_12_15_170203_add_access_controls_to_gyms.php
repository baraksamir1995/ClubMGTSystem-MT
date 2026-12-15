<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Super-admin access & feature controls (gym suspension + members export).
 *
 * gyms.operational_status is deliberately NOT gyms.is_active. is_active has
 * only ever meant "listed in the public directory / open to self-register"
 * and was never enforced on access, so some gyms are inactive today while
 * fully in use. Reusing it would lock those gyms out on deploy. Every
 * existing gym starts 'active' with export enabled (export has always been
 * available to everyone who can open the Members page).
 *
 * gym_control_events is the platform-level audit trail for these changes.
 * Not staff_activity_logs: that table is readable by the gym's own staff
 * (Staff → Activity), and suspension reasons are internal to CLBY. gym_name
 * is snapshotted so the trail stays readable after a gym is deleted.
 *
 * Additive + idempotent; no CHECK constraints or index builds that could
 * fail on existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            if (! Schema::hasColumn('gyms', 'operational_status')) {
                $table->string('operational_status', 16)->default('active'); // active | suspended
            }
            if (! Schema::hasColumn('gyms', 'suspended_at')) {
                $table->timestampTz('suspended_at')->nullable();
            }
            if (! Schema::hasColumn('gyms', 'suspended_by')) {
                $table->uuid('suspended_by')->nullable();
            }
            if (! Schema::hasColumn('gyms', 'suspension_reason')) {
                $table->text('suspension_reason')->nullable();
            }
            if (! Schema::hasColumn('gyms', 'members_export_enabled')) {
                $table->boolean('members_export_enabled')->default(true);
            }
        });

        if (! Schema::hasTable('gym_control_events')) {
            Schema::create('gym_control_events', function (Blueprint $table) {
                // Sequential id so same-second events read back in order.
                $table->id();
                $table->uuid('gym_id');
                $table->text('gym_name');
                $table->string('action', 64);   // gym_suspended | gym_reactivated | members_export_enabled | members_export_disabled
                $table->text('previous_value')->nullable();
                $table->text('new_value')->nullable();
                $table->uuid('actor_id')->nullable();
                $table->text('actor_name')->nullable();
                $table->text('reason')->nullable();
                $table->string('ip_address', 64)->nullable();
                $table->timestampTz('created_at')->nullable();

                $table->index(['gym_id', 'id'], 'idx_gym_control_events_gym');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_control_events');
        Schema::table('gyms', function (Blueprint $table) {
            foreach (['operational_status', 'suspended_at', 'suspended_by', 'suspension_reason', 'members_export_enabled'] as $col) {
                if (Schema::hasColumn('gyms', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
