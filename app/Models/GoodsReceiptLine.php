<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GoodsReceiptLine extends Model
{
    protected $fillable = [
        'goods_receipt_id', 'purchase_order_line_id', 'po_line_external_id', 'product_id', 'pack_id',
        'delivered_packs', 'rejected_packs', 'rejection_reason', 'accepted_packs', 'accepted_base_quantity',
        'unit_cost_per_pack', 'over_delivery_approved', 'over_delivery_approved_by', 'barcodes_generated', 'single_use_quantity',
    ];

    protected function casts(): array
    {
        return [
            'delivered_packs' => 'decimal:3', 'rejected_packs' => 'decimal:3', 'accepted_packs' => 'decimal:3',
            'accepted_base_quantity' => 'decimal:3', 'unit_cost_per_pack' => 'decimal:4', 'single_use_quantity' => 'decimal:3',
            'over_delivery_approved' => 'boolean',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockItem::class);
    }
}
