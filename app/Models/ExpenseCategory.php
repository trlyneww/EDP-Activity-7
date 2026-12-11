<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    public const DEFAULT_CATEGORIES = [
        'Fuel / Gas',
        'Meals',
        'Tolls & Parking',
        'Helper / Labor',
        'Vehicle / Repair',
        'Nursery Supplies',
        'Utilities',
        'Packaging',
        'Other',
    ];

    protected $fillable = ['name'];

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
