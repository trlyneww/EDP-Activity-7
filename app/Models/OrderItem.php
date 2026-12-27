<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'plant_id',
        'quantity',
        'delivered_quantity',
        'stock_deducted_qty',
        'unit_price',
        'item_discount',
        'is_freebie',
        'cost_price',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'delivered_quantity' => 'integer',
            'stock_deducted_qty' => 'integer',
            'unit_price' => 'decimal:2',
            'item_discount' => 'decimal:2',
            'is_freebie' => 'boolean',
            'cost_price' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function lotAllocations(): HasMany
    {
        return $this->hasMany(OrderItemLotAllocation::class);
    }

    public function deliveryOrderItems(): HasMany
    {
        return $this->hasMany(DeliveryOrderItem::class);
    }
}
