<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryStockLot extends Model
{
    protected $fillable = [
        'plant_id',
        'supplier_id',
        'restock_item_id',
        'source_label',
        'received_at',
        'initial_qty',
        'remaining_qty',
        'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'initial_qty' => 'integer',
            'remaining_qty' => 'integer',
            'unit_cost' => 'decimal:2',
        ];
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function restockItem(): BelongsTo
    {
        return $this->belongsTo(RestockItem::class);
    }
}
