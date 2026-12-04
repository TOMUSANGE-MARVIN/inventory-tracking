<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The end of one fill of an item: what it held, what services and repacks
 * took out of it, and the residual written off (or, if negative, written back).
 */
class ItemDisposal extends Model
{
    public const DISPOSED = 'disposed';

    public const NEEDS_REFILL = 'needs_refill';

    protected $fillable = [
        'stock_item_id', 'fill_no', 'outcome', 'warehouse_id', 'initial_quantity', 'service_deductions',
        'repacked_out', 'residual', 'above_tolerance', 'reason', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'initial_quantity' => 'decimal:3',
            'service_deductions' => 'decimal:3',
            'repacked_out' => 'decimal:3',
            'residual' => 'decimal:3',
            'above_tolerance' => 'boolean',
            'fill_no' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Residual as a share of what the fill held, in percent. */
    public function residualPercent(): ?float
    {
        return (float) $this->initial_quantity > 0 ? round((float) $this->residual / (float) $this->initial_quantity * 100, 1) : null;
    }

    public function posting(): ?OutboundTransaction
    {
        return $this->item
            ? OutboundTransaction::query()->where('type', Postings::ITEM_DISPOSAL)->where('natural_key', "{$this->item->code}:{$this->fill_no}")->first()
            : null;
    }
}
