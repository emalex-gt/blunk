<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class ManualBillingAdjustment extends Model { protected $fillable=['business_id','branch_id','product_id','idempotency_key','quantity','reason','reversal_of_id','created_by']; protected $casts=['quantity'=>'decimal:4']; }
