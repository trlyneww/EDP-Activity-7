<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramSetting extends Model
{
    protected $fillable = [
        'enabled',
        'bot_token',
        'bot_username',
        'bot_name',
        'last_detected_chats',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'bot_token' => 'encrypted',
            'last_detected_chats' => 'array',
        ];
    }

    public static function current(): self
    {
        return self::query()->first() ?? self::create([
            'enabled' => false,
            'last_detected_chats' => [],
        ]);
    }
}
