<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plant extends Model
{
    public const SIZES = ['Small', 'Medium', 'Large', 'XL'];

    protected $attributes = [
        'stock_quantity' => 0,
        'size' => 'Medium',
    ];

    protected $fillable = [
        'classification_id',
        'name',
        'size',
        'price',
        'cost_price',
        'pickup_price',
        'discounted_price',
        'previous_cost_price',
        'stock_quantity',
        'last_restocked_at',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'pickup_price' => 'decimal:2',
            'discounted_price' => 'decimal:2',
            'previous_cost_price' => 'decimal:2',
            'stock_quantity' => 'integer',
            'last_restocked_at' => 'datetime',
        ];
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function restockItems(): HasMany
    {
        return $this->hasMany(RestockItem::class);
    }

    public function plantLossItems(): HasMany
    {
        return $this->hasMany(PlantLossItem::class);
    }

    public function supplierPrices(): HasMany
    {
        return $this->hasMany(SupplierPlantPrice::class);
    }

    public function deliverySourcingItems(): HasMany
    {
        return $this->hasMany(DeliverySourcingItem::class);
    }

    public function stockLots(): HasMany
    {
        return $this->hasMany(InventoryStockLot::class);
    }

    public function activeStockLots(): HasMany
    {
        return $this->hasMany(InventoryStockLot::class)
            ->where('remaining_qty', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id');
    }
}
