<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $fillable = [
        'first_name',
        'last_name',
        'fb_name',
        'contact_no',
        'address',
        'landmark',
        'lead_status',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function realName(): string
    {
        $parts = array_filter([
            trim((string) ($this->first_name ?? '')),
            trim((string) ($this->last_name ?? '')),
        ], static fn (string $v): bool => $v !== '' && strtoupper($v) !== 'N/A');

        return implode(' ', $parts);
    }

    public function displayName(): string
    {
        $fb = trim((string) ($this->fb_name ?? ''));
        if ($fb !== '' && strtoupper($fb) !== 'N/A') {
            return $fb;
        }

        $real = $this->realName();

        return $real !== '' ? $real : 'Unknown Customer';
    }

    public function secondaryName(): ?string
    {
        $fb = trim((string) ($this->fb_name ?? ''));
        if ($fb === '' || strtoupper($fb) === 'N/A') {
            return null;
        }

        $real = $this->realName();
        if ($real === '' || mb_strtolower($real) === mb_strtolower($fb)) {
            return null;
        }

        return $real;
    }
}
