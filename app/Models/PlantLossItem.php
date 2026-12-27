<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlantLossItem extends Model
{
    protected $fillable = [
        'plant_loss_id',
        'plant_id',
        'quantity',
        'unit_cost',
        'line_total',
        'previous_stock',
        'new_stock',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_cost' => 'decimal:2',
            'line_total' => 'decimal:2',
            'previous_stock' => 'integer',
            'new_stock' => 'integer',
        ];
    }

    public function plantLoss(): BelongsTo
    {
        return $this->belongsTo(PlantLoss::class);
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function lotAllocations(): HasMany
    {
        return $this->hasMany(PlantLossLotAllocation::class);
    }
}
