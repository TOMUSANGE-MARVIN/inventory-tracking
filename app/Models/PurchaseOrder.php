<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A purchase order raised in the existing system; items are scanned in against it. */
class PurchaseOrder extends Model
{
    protected $fillable = ['external_id', 'reference', 'supplier_name', 'warehouse_id', 'status', 'ordered_at', 'supplier_external_id', 'total_cost'];

    protected function casts(): array
    {
        return ['ordered_at' => 'date'];
    }

    public const ORDERED = 'ORDERED';

    public const PARTIALLY_RECEIVED = 'PARTIALLY_RECEIVED';

    public const RECEIVED = 'RECEIVED';

    /** Orders Head Office can still receive against. */
    public function scopeOpen($query)
    {
        return $query->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', [self::ORDERED, self::PARTIALLY_RECEIVED]));
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
