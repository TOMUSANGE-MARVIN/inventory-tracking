<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product at or below its minimum at a location: raised once when it drops, cleared when it is back above. */
class StockAlert extends Model
{
    use RecordsActivity;

    /** Where the minimum came from. */
    public const FROM_EXISTING_SYSTEM = 'existing';

    public const FROM_PRODUCT = 'product';

    protected $fillable = ['warehouse_id', 'product_id', 'minimum_base', 'level_base', 'minimum_source', 'raised_at', 'emailed_at', 'cleared_at', 'cleared_level_base'];

    protected function casts(): array
    {
        return [
            'minimum_base' => 'decimal:3', 'level_base' => 'decimal:3', 'cleared_level_base' => 'decimal:3',
            'raised_at' => 'datetime', 'emailed_at' => 'datetime', 'cleared_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('cleared_at');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function level(): string
    {
        return Quantity::format((float) $this->level_base, $this->product?->baseUnit());
    }

    public function minimum(): string
    {
        return Quantity::format((float) $this->minimum_base, $this->product?->baseUnit());
    }

    // ------------------------------------------------------------ Activity log

    protected function activityStatusField(): ?string
    {
        return 'cleared_at';
    }

    protected function activityAction(string $event): string
    {
        return $event === 'created' ? 'stock_alert.raised' : 'stock_alert.cleared';
    }

    protected function activityReference(): ?string
    {
        return Product::query()->whereKey($this->product_id)->value('name');
    }

    protected function activityDescription(string $event): string
    {
        $product = $this->activityReference();

        return $event === 'created'
            ? __('Low stock: :product down to :level (minimum :min)', ['product' => $product, 'level' => $this->level(), 'min' => $this->minimum()])
            : __('Back in stock: :product at :level', ['product' => $product, 'level' => Quantity::format((float) $this->cleared_level_base, $this->product?->baseUnit())]);
    }
}
