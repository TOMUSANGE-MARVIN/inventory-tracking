<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderLine extends Model
{
    protected $fillable = ['purchase_order_id', 'product_id', 'quantity', 'external_id', 'pack_external_id', 'ordered_packs', 'unit_cost_per_pack', 'received_packs'];

    protected function casts(): array
    {
        return ['ordered_packs' => 'decimal:3', 'received_packs' => 'decimal:3', 'unit_cost_per_pack' => 'decimal:4'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** The pack size ordered, matched to the existing system's pack id. */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class, 'pack_external_id', 'external_id');
    }

    public function receiptLines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    /**
     * Packs received so far: what their system has posted, plus our receipts
     * it has not confirmed yet (once confirmed, they are in received_packs).
     */
    public function receivedPacks(): float
    {
        return (float) $this->received_packs + $this->unconfirmedPacks();
    }

    public function outstandingPacks(): float
    {
        return max(0.0, (float) $this->ordered_packs - $this->receivedPacks());
    }

    /**
     * Our receipt lines their received_packs does not show yet: everything not
     * yet picked up by a purchase-order sync after their system accepted it.
     * Rejected receipts were not posted, so they do not count.
     */
    private function unconfirmedPacks(): float
    {
        $rejected = OutboundTransaction::query()->where('type', \App\Services\ExistingSystem\Postings::GOODS_RECEIPT)
            ->where('status', OutboundTransaction::REJECTED)->pluck('natural_key');

        return (float) $this->receiptLines()
            ->whereHas('receipt', fn ($q) => $q->whereNull('reflected_at')->whereNotIn('id', $rejected))
            ->sum('accepted_packs');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
