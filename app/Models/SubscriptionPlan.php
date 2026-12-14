<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    protected $table = 'subscription_plans';

    protected $guarded = ['id'];

    protected $casts = [
        'price_monthly'        => 'integer',
        'price_monthly_usd'    => 'integer',
        'seat_limit'           => 'integer',
        'storage_gb'           => 'integer',
        'cloud_retention_days' => 'integer',
        'sort_order'           => 'integer',
        'daily_local_backup'   => 'boolean',
        'cloud_backup'         => 'boolean',
        'all_features'         => 'boolean',
        'is_popular'           => 'boolean',
        'is_active'            => 'boolean',
        'features'             => 'array',
        'included'             => 'array',
        'excluded'             => 'array',
    ];

    /**
     * Shape this row the same way config/plans.php defined a plan, so all existing
     * plan-consuming code works unchanged.
     */
    public function toConfigArray(): array
    {
        return [
            'name'                 => $this->name,
            'tagline'              => $this->tagline,
            'price'                => $this->price_label,
            'price_monthly'        => (int) $this->price_monthly,
            'price_monthly_usd'    => (int) $this->price_monthly_usd,
            'currency'             => $this->currency ?: 'PKR',
            'seat_limit'           => (int) $this->seat_limit,
            'storage_gb'           => (int) $this->storage_gb,
            'backup_mode'          => $this->backup_mode,
            'daily_local_backup'   => (bool) $this->daily_local_backup,
            'cloud_backup'         => (bool) $this->cloud_backup,
            'cloud_retention_days' => $this->cloud_retention_days,
            'features'             => $this->all_features ? '*' : array_values((array) $this->features),
            'included'             => array_values((array) $this->included),
            'excluded'             => array_values((array) $this->excluded),
            'is_popular'           => (bool) $this->is_popular,
        ];
    }
}
