<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A refillable container filled again: repacked from a bulk item, or a purchased refill. */
class ItemRefill extends Model
{
    public const REPACK = 'repack';

    public const PURCHASED = 'purchased';

    protected $fillable = [
        'stock_item_id', 'refill_no', 'type', 'quantity_base', 'source_item_id', 'source_product_id',
        'source_fill_no', 'warehouse_id', 'user_id', 'note',
    ];

    protected function casts(): array
    {
        return ['quantity_base' => 'decimal:3', 'refill_no' => 'integer', 'source_fill_no' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'source_item_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::REPACK => __('Repacked from bulk'),
            self::PURCHASED => __('Bought refill'),
            default => __('Refill'),
        };
    }
}
