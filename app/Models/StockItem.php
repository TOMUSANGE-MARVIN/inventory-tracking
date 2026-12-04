<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockItem extends Model
{
    protected $fillable = [
        'code',
        'product_id',
        'pack_id',
        'goods_receipt_line_id',
        'initial_quantity',
        'used_quantity',
        'warehouse_id',
        'status',
        'refill_count',
        'transfer_id',
        'batch',
    ];

    protected function casts(): array
    {
        return [
            'status' => ItemStatus::class,
            'initial_quantity' => 'decimal:3',
            'used_quantity' => 'decimal:3',
        ];
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class);
    }

    /**
     * What is left in it, in the product's base unit. used_quantity grows as
     * services deduct from it; when it is finished, the leftover is written
     * off and it counts as fully used (until a refill starts a new fill).
     */
    /** The fill this item is on: 1 as received, 2 after its first refill … */
    public function fillNo(): int
    {
        return (int) $this->refill_count + 1;
    }

    /** What a full container holds, in base units: its pack size. */
    public function capacity(): float
    {
        return (float) ($this->pack?->net_quantity ?? $this->product?->netQuantity() ?? $this->initial_quantity);
    }

    public function remainingQuantity(): float
    {
        return max(0.0, (float) $this->initial_quantity - (float) $this->used_quantity);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(StockScan::class);
    }

    /** Where the item is, in words: a location, or on its way to one. */
    public function whereabouts(): string
    {
        return match ($this->status) {
            ItemStatus::IN_TRANSIT => __('On the way to :name', ['name' => $this->transfer?->toWarehouse?->name]),
            ItemStatus::MISSING => __('Missing'),
            ItemStatus::WRITTEN_OFF => __('Written off'),
            default => (string) $this->warehouse?->name,
        };
    }
}
