<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlantLoss extends Model
{
    public const LOCATIONS = ['nursery', 'delivery'];

    protected $fillable = [
        'lost_at',
        'location',
        'delivery_id',
        'user_id',
        'stock_applied',
        'total_units',
        'total_cost',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'stock_applied' => 'boolean',
            'total_units' => 'integer',
            'total_cost' => 'decimal:2',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PlantLossItem::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
