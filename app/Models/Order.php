<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'customer_id',
        'personnel_id',
        'secondary_personnel_id',
        'delivery_id',
        'ordered_at',
        'delivered_at',
        'status',
        'stock_deducted',
        'order_discount',
        'shipping_fee',
        'price_type',
        'commission_amount',
        'commission_rate',
        'secondary_commission_amount',
        'secondary_commission_rate',
    ];

    protected function casts(): array
    {
        return [
            'stock_deducted' => 'boolean',
            'order_discount' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'commission_rate' => 'decimal:4',
            'secondary_commission_amount' => 'decimal:2',
            'secondary_commission_rate' => 'decimal:4',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class);
    }

    public function secondaryPersonnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class, 'secondary_personnel_id');
    }

    public function totalCommissionAmount(): float
    {
        return round((float) ($this->commission_amount ?? 0) + (float) ($this->secondary_commission_amount ?? 0), 2);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function deliveryOrderItems(): HasMany
    {
        return $this->hasMany(DeliveryOrderItem::class);
    }
}
