<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A labelled unit found during a stock take. */
class StockTakeItem extends Model
{
    protected $fillable = ['stock_take_id', 'stock_item_id', 'remaining_base'];

    protected function casts(): array
    {
        return ['remaining_base' => 'decimal:3'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }
}
