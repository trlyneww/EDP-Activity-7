<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Delivery extends Model
{
    public const AREAS = [
        'Albay',
        'Camarines Norte',
        'Camarines Sur',
        'Camarines Sur (Partido)',
        'Catanduanes',
        'Masbate',
        'Sorsogon',
        'Other',
    ];

    public const STATUSES = ['scheduled', 'completed', 'cancelled'];

    protected $fillable = [
        'delivery_date',
        'area',
        'personnel_id',
        'driver_fee',
        'other_expenses',
        'status',
        'notes',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'driver_fee' => 'decimal:2',
            'other_expenses' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function sourcingItems(): HasMany
    {
        return $this->hasMany(DeliverySourcingItem::class);
    }

    public function deliveryOrderItems(): HasMany
    {
        return $this->hasMany(DeliveryOrderItem::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function plantLosses(): HasMany
    {
        return $this->hasMany(PlantLoss::class);
    }
}
