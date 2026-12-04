<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Goods received at Head Office against a purchase order. */
class GoodsReceipt extends Model
{
    use RecordsActivity;

    protected $fillable = ['reference', 'purchase_order_id', 'warehouse_id', 'received_by', 'received_at', 'delivery_note', 'note', 'reflected_at'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'reflected_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** Its posting to the existing system. */
    public function posting(): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', Postings::GOODS_RECEIPT)->where('natural_key', (string) $this->id)->first();
    }
}
