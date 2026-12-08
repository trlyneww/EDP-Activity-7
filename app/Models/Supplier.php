<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    public const STATUSES = ['active', 'inactive'];

    protected $fillable = [
        'name',
        'contact_no',
        'location',
        'status',
        'notes',
    ];

    public function plantPrices(): HasMany
    {
        return $this->hasMany(SupplierPlantPrice::class);
    }

    public function catalogItems(): HasMany
    {
        return $this->hasMany(SupplierCatalogItem::class);
    }

    public function stockLots(): HasMany
    {
        return $this->hasMany(InventoryStockLot::class);
    }

    public function restocks(): HasMany
    {
        return $this->hasMany(Restock::class);
    }

    public function deliverySourcingItems(): HasMany
    {
        return $this->hasMany(DeliverySourcingItem::class);
    }
}
