<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExportHistory extends Model
{
    protected $table = 'export_history';

    protected $fillable = [
        'file_name',
        'report_type',
        'file_data',
        'exported_by_user_id',
        'exported_at',
    ];

    protected $hidden = [
        'file_data',
    ];

    protected function casts(): array
    {
        return [
            'exported_at' => 'datetime',
        ];
    }

    public function exporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by_user_id');
    }
}
