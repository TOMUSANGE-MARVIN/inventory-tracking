<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A pack size a product comes in, e.g. a 1,000 ml bottle; net_quantity is in the product's base unit. */
class ProductPack extends Model
{
    protected $fillable = ['external_id', 'product_id', 'package_type', 'net_quantity', 'is_default', 'is_active'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean', 'net_quantity' => 'decimal:3'];
    }

    /** e.g. "Bottle · 1 L" */
    public function label(): string
    {
        return trim(($this->package_type ?: __('Pack')) . ' · ' . \App\Support\Quantity::format((float) $this->net_quantity, $this->product?->baseUnit()));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
