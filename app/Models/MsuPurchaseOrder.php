<?php

namespace App\Models;

use App\Enums\Procurement\MsuPurchaseOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MsuPurchaseOrder extends Model
{
    protected $fillable = [
        'po_number',
        'po_date',
        'delivery_date',
        'date_of_commencement',
        'vendor_id',
        'branch_id',
        'employee_master_id',
        'department_id',
        'shipping_detail_id',
        'shipping_address',
        'shipping_gst',
        'shipping_contact_person',
        'remarks',
        'payment_term_id',
        'miscellaneous_charge_id',
        'total_value',
        'miscellaneous_charges',
        'miscellaneous_tax',
        'sgst',
        'cgst',
        'igst',
        'grand_total',
        'status',
        'cancel_reason',
        'created_by',
    ];

    protected $casts = [
        'po_date' => 'date',
        'delivery_date' => 'date',
        'date_of_commencement' => 'date',
        'total_value' => 'decimal:2',
        'miscellaneous_charges' => 'decimal:2',
        'miscellaneous_tax' => 'decimal:2',
        'sgst' => 'decimal:2',
        'cgst' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'status' => MsuPurchaseOrderStatus::class,
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function employeeMaster(): BelongsTo
    {
        return $this->belongsTo(EmployeeMaster::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function shippingDetail(): BelongsTo
    {
        return $this->belongsTo(ShippingDetail::class);
    }

    public function paymentTerm(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class);
    }

    public function miscellaneousCharge(): BelongsTo
    {
        return $this->belongsTo(MiscellaneousCharge::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MsuPurchaseOrderItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(MsuPurchaseOrderCharge::class);
    }

    public function grns(): HasMany
    {
        return $this->hasMany(MsuGrn::class);
    }

    /**
     * Miscellaneous charges still available on a new GRN.
     * Amount and max_amount are the balance left after earlier GRNs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function availableGrnCharges(): array
    {
        $this->loadMissing('charges');

        $legacyConsumed = false;
        $usedById = [];
        $usedByName = [];

        foreach ($this->grns()->with('charges')->get() as $grn) {
            if ($grn->charges->isNotEmpty()) {
                foreach ($grn->charges as $charge) {
                    $cents = (int) round(((float) $charge->amount) * 100);
                    if ($charge->msu_purchase_order_charge_id) {
                        $id = (int) $charge->msu_purchase_order_charge_id;
                        $usedById[$id] = ($usedById[$id] ?? 0) + $cents;
                    } else {
                        $key = mb_strtolower(trim((string) $charge->charge_name));
                        $usedByName[$key] = ($usedByName[$key] ?? 0) + $cents;
                    }
                }
                continue;
            }

            if ((float) $grn->miscellaneous_charges > 0) {
                $legacyConsumed = true;
            }
        }

        if ($this->charges->isEmpty()) {
            $poCents = (int) round(((float) $this->miscellaneous_charges) * 100);
            if ($poCents <= 0 || $legacyConsumed) {
                return [];
            }

            $used = min($poCents, (int) array_sum($usedByName));
            $remaining = $poCents - $used;
            if ($remaining <= 0) {
                return [];
            }

            $poAmount = $poCents / 100;

            return [[
                'id' => null,
                'charge_name' => 'Miscellaneous Charges',
                'po_amount' => round($poAmount, 2),
                'used_amount' => round($used / 100, 2),
                'amount' => round($remaining / 100, 2),
                'max_amount' => round($remaining / 100, 2),
                'tax_percentage' => $poAmount > 0
                    ? round(((float) $this->miscellaneous_tax / $poAmount) * 100, 2)
                    : 0,
            ]];
        }

        if ($legacyConsumed) {
            return [];
        }

        $rows = [];
        foreach ($this->charges as $charge) {
            $poCents = (int) round(((float) $charge->amount) * 100);
            if ($poCents <= 0) {
                continue;
            }

            $nameKey = mb_strtolower(trim((string) $charge->charge_name));
            $used = (int) ($usedById[$charge->id] ?? 0);
            $pool = (int) ($usedByName[$nameKey] ?? 0);
            $take = min($pool, max(0, $poCents - $used));
            $used += $take;
            $usedByName[$nameKey] = $pool - $take;

            $remaining = max(0, $poCents - $used);
            if ($remaining <= 0) {
                continue;
            }

            $rows[] = [
                'id' => $charge->id,
                'charge_name' => $charge->charge_name,
                'po_amount' => round($poCents / 100, 2),
                'used_amount' => round($used / 100, 2),
                'amount' => round($remaining / 100, 2),
                'max_amount' => round($remaining / 100, 2),
                'tax_percentage' => round((float) $charge->tax_percentage, 2),
            ];
        }

        return $rows;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recalculateTotals(): void
    {
        $aggregates = MsuPurchaseOrderItem::query()
            ->where('msu_purchase_order_id', $this->id)
            ->selectRaw('COALESCE(SUM(quantity * price), 0) as base, COALESCE(SUM((quantity * price) * (tax / 100)), 0) as tax')
            ->first();

        $lineBase = (float) $aggregates->base;
        $lineTax = (float) $aggregates->tax;

        $miscChargesAggregates = MsuPurchaseOrderCharge::query()
            ->where('msu_purchase_order_id', $this->id)
            ->selectRaw('COALESCE(SUM(amount), 0) as total_amount, COALESCE(SUM(amount * (tax_percentage / 100)), 0) as total_tax')
            ->first();

        $miscAmount = round((float) $miscChargesAggregates->total_amount, 2);
        $miscTaxAmount = round((float) $miscChargesAggregates->total_tax, 2);
        
        $this->miscellaneous_charges = $miscAmount;
        $this->miscellaneous_tax = $miscTaxAmount;

        $totalTax = $lineTax + $miscTaxAmount; // Items tax + misc charge tax
        $halfTax = round($totalTax / 2, 2);

        $this->loadMissing(['branch', 'vendor']);
        
        $isInterState = false;
        if ($this->branch && $this->vendor) {
            $branchState = trim(strtolower((string)$this->branch->state));
            $vendorState = trim(strtolower((string)$this->vendor->state));
            
            // If branch state is empty, assume base state 'karnataka'
            if ($branchState === '') $branchState = 'karnataka';
            if ($vendorState === '') $vendorState = 'karnataka';
            
            if ($branchState !== $vendorState) {
                $isInterState = true;
            }
        }

        $this->total_value = round($lineBase, 2);
        
        if ($isInterState) {
            $this->igst = round($totalTax, 2);
            $this->cgst = 0;
            $this->sgst = 0;
        } else {
            $this->igst = 0;
            $this->sgst = $halfTax;
            $this->cgst = round($totalTax - $halfTax, 2);
        }
        
        $this->grand_total = round(
            (float) $this->total_value
            + $miscAmount
            + $totalTax,
            2
        );
        $this->save();
    }

    public function getMiscellaneousTaxAmountAttribute(): float
    {
        return (float) $this->miscellaneous_tax;
    }

    public function getMiscellaneousTotalAttribute(): float
    {
        return round((float) $this->miscellaneous_charges + (float) $this->miscellaneous_tax, 2);
    }

    public function statusEnum(): MsuPurchaseOrderStatus
    {
        if ($this->status instanceof MsuPurchaseOrderStatus) {
            return $this->status;
        }

        return MsuPurchaseOrderStatus::fromLegacy(is_string($this->status) ? $this->status : null);
    }

    /**
     * Update PO status from GRN / receipt activity on line items.
     * Call this after any GRN receipt updates received_quantity on items.
     */
    public function syncStatusFromReceipts(): void
    {
        if ($this->statusEnum() === MsuPurchaseOrderStatus::Cancelled) {
            return;
        }

        $this->loadMissing('items');

        if ($this->items->isEmpty()) {
            $this->update(['status' => MsuPurchaseOrderStatus::PoCreated]);

            return;
        }

        $anyReceived = $this->items->contains(fn ($item) => (float) $item->received_quantity > 0);
        $fullyReceived = $this->items->every(
            fn ($item) => (float) $item->received_quantity >= (float) $item->quantity
        );

        $hasGrns = $this->grns()->exists();

        $status = match (true) {
            $fullyReceived && ($anyReceived || $hasGrns) => MsuPurchaseOrderStatus::GrnReceived,
            $anyReceived || $hasGrns => MsuPurchaseOrderStatus::GrnPartiallyReceived,
            default => MsuPurchaseOrderStatus::PoCreated,
        };

        if ($this->statusEnum() !== $status) {
            $this->update(['status' => $status]);
        }
    }

    public function cancel(): bool
    {
        if (! $this->statusEnum()->canCancel()) {
            return false;
        }

        $this->update(['status' => MsuPurchaseOrderStatus::Cancelled]);

        return true;
    }
}
