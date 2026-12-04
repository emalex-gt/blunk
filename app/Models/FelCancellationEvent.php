<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class FelCancellationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'kind', 'data', 'document'];

    protected $hidden = ['document'];

    protected $casts = ['data' => 'array', 'document' => 'encrypted'];
}
