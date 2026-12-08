<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierCatalogItem extends Model
{
    protected $fillable = [
        'supplier_id',
        'name',
        'size',
        'unit_price',
        'plant_id',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function suggestedPlantName(): string
    {
        $size = trim((string) $this->size);
        if ($size === '' || strcasecmp($size, 'Medium') === 0) {
            return $this->name;
        }

        return "{$this->name} {$size}";
    }
}
