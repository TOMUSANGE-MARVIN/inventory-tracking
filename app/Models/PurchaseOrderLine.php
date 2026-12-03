<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderLine extends Model
{
    protected $fillable = ['purchase_order_id', 'product_id', 'quantity', 'external_id', 'pack_external_id', 'ordered_packs', 'unit_cost_per_pack', 'received_packs'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
