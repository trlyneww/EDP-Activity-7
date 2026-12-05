<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $fillable = [
        'first_name',
        'last_name',
        'contact_no',
        'address',
        'lead_status',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
