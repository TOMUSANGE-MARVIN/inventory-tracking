<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product in a stock take: official level, what the module had, what was counted. */
class StockTakeLine extends Model
{
    protected $fillable = ['stock_take_id', 'product_id', 'expected_base', 'expected_version', 'module_base', 'counted_packs', 'counted_base', 'delta_base', 'reason'];

    protected function casts(): array
    {
        return [
            'expected_base' => 'decimal:3',
            'module_base' => 'decimal:3',
            'counted_base' => 'decimal:3',
            'delta_base' => 'decimal:3',
            'counted_packs' => 'integer',
        ];
    }

    public function stockTake(): BelongsTo
    {
        return $this->belongsTo(StockTake::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
