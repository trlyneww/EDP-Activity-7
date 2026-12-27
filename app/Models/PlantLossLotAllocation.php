<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlantLossLotAllocation extends Model
{
    protected $fillable = [
        'plant_loss_item_id',
        'stock_lot_id',
        'supplier_id',
        'source_label',
        'quantity',
        'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_cost' => 'decimal:2',
        ];
    }

    public function plantLossItem(): BelongsTo
    {
        return $this->belongsTo(PlantLossItem::class);
    }

    public function stockLot(): BelongsTo
    {
        return $this->belongsTo(InventoryStockLot::class, 'stock_lot_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
