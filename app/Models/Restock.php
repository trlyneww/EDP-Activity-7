<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Restock extends Model
{
    protected $fillable = [
        'restocked_at',
        'supplier_id',
        'user_id',
        'source',
        'notes',
        'stock_applied',
        'total_units',
        'total_cost',
    ];

    protected function casts(): array
    {
        return [
            'stock_applied' => 'boolean',
            'total_units' => 'integer',
            'total_cost' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RestockItem::class);
    }
}
