<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TransferStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A requisition or transfer raised in the existing system; dispatch scans are matched to it. */
class TransferRequest extends Model
{
    protected $fillable = ['external_id', 'reference', 'from_warehouse_id', 'to_warehouse_id', 'status', 'requested_at', 'kind'];

    public const REQUISITION = 'requisition';

    public const TRANSFER = 'transfer';

    protected function casts(): array
    {
        return ['requested_at' => 'date'];
    }

    /**
     * Requests a dispatch from $fromId can be tied to: in a dispatchable status
     * (config existing_system.dispatchable), raised in the last recent_days,
     * leaving from there (a requisition leaves from wherever it is sent from),
     * and not already tied to a dispatch that wasn't cancelled.
     */
    public function scopeDispatchableFrom(Builder $query, int $fromId): Builder
    {
        $statuses = config('existing_system.dispatchable', []);

        return $query
            ->where(fn ($q) => $q
                ->where(fn ($r) => $r->where('kind', self::REQUISITION)->whereIn('status', $statuses[self::REQUISITION] ?? []))
                ->orWhere(fn ($t) => $t->where('kind', self::TRANSFER)->whereIn('status', $statuses[self::TRANSFER] ?? [])))
            ->where(fn ($q) => $q->whereNull('from_warehouse_id')->orWhere('from_warehouse_id', $fromId))
            ->where(fn ($q) => $q->whereNull('to_warehouse_id')->orWhere('to_warehouse_id', '!=', $fromId))
            ->where(fn ($q) => $q->whereNull('requested_at')->orWhere('requested_at', '>=', today()->subDays((int) config('existing_system.sync.recent_days', 60))))
            ->whereDoesntHave('transfers', fn ($t) => $t->where('status', '!=', TransferStatus::CANCELLED));
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(Transfer::class);
    }

    public function kindLabel(): string
    {
        return $this->kind === self::TRANSFER ? __('Transfer order') : __('Requisition');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(TransferRequestLine::class);
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }
}
