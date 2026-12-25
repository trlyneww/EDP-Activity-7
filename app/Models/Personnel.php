<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Personnel extends Model
{
    public const ROLES = ['sales_handler', 'driver', 'family_helper'];

    public const DEFAULT_DRIVER_TRIP_FEE = 1000.00;

    protected $table = 'personnel';

    protected $fillable = [
        'first_name',
        'last_name',
        'role',
        'default_commission_rate',
        'default_trip_fee',
        'contact_no',
        'email',
        'address',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'default_commission_rate' => 'decimal:4',
            'default_trip_fee' => 'decimal:2',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function secondaryOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'secondary_personnel_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'personnel_id');
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(PersonnelPayout::class);
    }
}
