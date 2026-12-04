<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A count of everything at one location, set against the official levels. */
class StockTake extends Model
{
    use RecordsActivity;

    public const COUNTING = 'counting';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['reference', 'warehouse_id', 'status', 'counted_by', 'started_at', 'submitted_at', 'approved_by', 'approved_at', 'decision_note'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockTakeLine::class);
    }

    public function scanned(): HasMany
    {
        return $this->hasMany(StockTakeItem::class);
    }

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::COUNTING => __('Counting'),
            self::SUBMITTED => __('Awaiting approval'),
            self::APPROVED => __('Approved'),
            self::REJECTED => __('Rejected – count again'),
            self::CANCELLED => __('Cancelled'),
            default => (string) $this->status,
        };
    }

    public function posting(): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', Postings::STOCK_ADJUSTMENT)->where('natural_key', $this->reference)->first();
    }

    /** Their system refused it because its stock changed after the count: count again. */
    public function needsRecount(): bool
    {
        $posting = $this->posting();

        return $posting?->status === OutboundTransaction::REJECTED && str_contains((string) $posting->last_error, 'CONFLICT_VERSION');
    }
}
