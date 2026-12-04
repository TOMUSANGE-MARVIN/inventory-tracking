<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a client asked for that the salon does not stock (e.g. earrings),
 * bought for that client and paid for by them. It never becomes stock and is
 * not a business cost, so nothing is sent to the existing system: the client's
 * payment goes through their till as usual (its receipt number is kept here).
 */
class ClientRequest extends Model
{
    use RecordsActivity;

    public const REQUESTED = 'requested';

    public const ORDERED = 'ordered';

    public const ARRIVED = 'arrived';

    public const COLLECTED = 'collected';

    public const CANCELLED = 'cancelled';

    public const OPEN = [self::REQUESTED, self::ORDERED, self::ARRIVED];

    protected $fillable = [
        'reference', 'warehouse_id', 'client_name', 'client_phone', 'item', 'product_id', 'quantity', 'quoted_price', 'deposit', 'note',
        'status', 'requested_by', 'ordered_by', 'ordered_at', 'cost', 'bought_from', 'arrived_by', 'arrived_at',
        'collected_by', 'collected_at', 'amount_paid', 'receipt_no', 'cancelled_by', 'cancelled_at', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'quoted_price' => 'decimal:2', 'deposit' => 'decimal:2', 'cost' => 'decimal:2', 'amount_paid' => 'decimal:2',
            'ordered_at' => 'datetime', 'arrived_at' => 'datetime', 'collected_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::REQUESTED => __('To buy'),
            self::ORDERED => __('Ordered'),
            self::ARRIVED => __('Waiting for the client'),
            self::COLLECTED => __('Collected'),
            self::CANCELLED => __('Cancelled'),
            default => (string) $this->status,
        };
    }

    /** What the client still owes once it has arrived: the quote (or the cost) less the deposit. */
    public function balanceDue(): ?float
    {
        $price = $this->quoted_price ?? $this->cost;

        return $price === null ? null : max(0.0, (float) $price - (float) $this->deposit);
    }

    /** Paid by the client less what the salon paid; below zero means the salon carried part of it. */
    public function difference(): ?float
    {
        return $this->amount_paid === null || $this->cost === null ? null : (float) $this->amount_paid - (float) $this->cost;
    }
}
