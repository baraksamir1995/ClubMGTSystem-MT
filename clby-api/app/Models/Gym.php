<?php

namespace App\Models;

use App\Casts\PostgresArray;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Gym extends Model
{
    use HasUuids;

    protected $table = 'gyms';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'name', 'description', 'address', 'city', 'country',
        'phone', 'email', 'website', 'logo_url', 'timezone', 'language',
        'owner_id', 'saas_tier', 'branding_config',
        'mobile_payments_enabled', 'session_transfer_enabled', 'operating_hours', 'max_branches',
        'price_per_branch', 'capacity_feature_enabled', 'max_capacity',
        'category', 'latitude', 'longitude', 'services', 'is_listed',
        'cover_image_url', 'app_layout',
    ];

    /**
     * Internal to CLBY: the tenant-facing GymController returns the whole
     * model to the gym's own admins, who must never see why or by whom
     * their gym was suspended. Super-admin endpoints add these back
     * explicitly. operational_status / suspended_at / members_export_enabled
     * stay visible (the dashboard needs them) but, like is_active, are NOT
     * in $fillable so a gym can never change them itself.
     */
    protected $hidden = ['suspension_reason', 'suspended_by'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'members_export_enabled' => 'boolean',
            'suspended_at' => 'datetime',
            'mobile_payments_enabled' => 'boolean',
            'session_transfer_enabled' => 'boolean',
            'capacity_feature_enabled' => 'boolean',
            'is_listed' => 'boolean',
            'branding_config' => 'array',
            'operating_hours' => 'array',
            'app_layout' => 'array',
            'services' => PostgresArray::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'avg_rating' => 'float',
            'price_per_branch' => 'float',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(GymMember::class);
    }

    public function classes(): HasMany
    {
        return $this->hasMany(ClassModel::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function membershipPlans(): HasMany
    {
        return $this->hasMany(MembershipPlan::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function promoCodes(): HasMany
    {
        return $this->hasMany(PromoCode::class);
    }
}
