<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A manufacturer (general) barcode: the same on every unit of a product. */
class ProductBarcode extends Model
{
    protected $fillable = ['product_id', 'barcode'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
