<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramRoute extends Model
{
    public const DEFAULT_ROUTES = [
        ['route_key' => 'pickup', 'label' => 'Pick-up (Will Pickup)'],
        ['route_key' => 'no_address', 'label' => 'No Address (Will Order)'],
        ['route_key' => 'area:Albay', 'label' => 'Albay'],
        ['route_key' => 'area:Sorsogon', 'label' => 'Sorsogon'],
        ['route_key' => 'area:Camarines Sur', 'label' => 'Camarines Sur'],
        ['route_key' => 'area:Camarines Sur (Partido)', 'label' => 'Camarines Sur (Partido)'],
        ['route_key' => 'area:Camarines Norte', 'label' => 'Camarines Norte'],
        ['route_key' => 'area:Catanduanes', 'label' => 'Catanduanes'],
        ['route_key' => 'area:Masbate', 'label' => 'Masbate'],
        ['route_key' => 'area:Other', 'label' => 'Other Areas'],
    ];

    protected $fillable = [
        'route_key',
        'label',
        'chat_id',
        'chat_title',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }
}
