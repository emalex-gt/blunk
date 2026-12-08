<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FelFiscalIdentityEvidence extends Model
{
    public $timestamps = false;

    protected $table = 'fel_fiscal_identity_evidence';

    protected $fillable = ['recorded_by', 'source', 'xml_sha256', 'xml_base64', 'identity', 'recorded_at'];

    protected $hidden = ['xml_base64'];

    protected $casts = ['identity' => 'array', 'recorded_at' => 'immutable_datetime'];
}
