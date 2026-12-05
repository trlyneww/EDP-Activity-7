<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Classification extends Model
{
    protected $fillable = [
        'name',
    ];

    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class);
    }
}
