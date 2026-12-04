<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ManualBillingControl extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'sale_id', 'status', 'snapshot', 'reason', 'resolved_by', 'resolved_at'];
    protected $casts = ['snapshot' => 'array', 'resolved_at' => 'datetime'];
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }
    public function resolver(): BelongsTo { return $this->belongsTo(User::class, 'resolved_by'); }
    public function items(): HasMany { return $this->hasMany(ManualBillingControlItem::class); }
}
