<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MsuGrnCharge extends Model
{
    protected $fillable = [
        'msu_grn_id',
        'msu_purchase_order_charge_id',
        'charge_name',
        'amount',
        'tax_percentage',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'tax_percentage' => 'decimal:2',
    ];

    public function grn(): BelongsTo
    {
        return $this->belongsTo(MsuGrn::class, 'msu_grn_id');
    }

    public function getTaxAmountAttribute(): float
    {
        return round((float) $this->amount * ((float) $this->tax_percentage / 100), 2);
    }
}
