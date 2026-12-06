<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plant extends Model
{
    protected $fillable = [
        'classification_id',
        'name',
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
}
