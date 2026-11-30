<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class FuelTerminal extends Model
{
    protected $hidden = ['pairing_hash', 'credential_hash'];

    protected $casts = [
        'pairing_expires_at' => 'datetime',
        'credential_expires_at' => 'datetime',
        'paired_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function pumps(): BelongsToMany
    {
        return $this->belongsToMany(FuelPump::class, 'fuel_terminal_pumps', 'terminal_id', 'pump_id');
    }

    public function status(): string
    {
        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        if ($this->credential_expires_at !== null) {
            return $this->credential_expires_at->isFuture() ? 'paired' : 'expired';
        }

        return 'pending';
    }

    public function clearCredentials(): void
    {
        $this->forceFill([
            'pairing_hash' => null,
            'pairing_expires_at' => null,
            'credential_hash' => null,
            'credential_expires_at' => null,
        ]);
    }

    public function activePumpIds(): array
    {
        return $this->pumps()->where('fuel_pumps.is_active', true)
            ->orderBy('fuel_pumps.id')->pluck('fuel_pumps.id')->all();
    }
}
