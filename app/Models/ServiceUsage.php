<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An item used on a service line: one usage event in the existing system. */
class ServiceUsage extends Model
{
    use RecordsActivity;

    public const POSTED = 'posted';

    public const REVERSED = 'reversed';

    protected $fillable = [
        'service_line_id', 'stock_item_id', 'fill_no', 'product_id', 'warehouse_id', 'stock_scan_id', 'user_id',
        'service_quantity_base', 'quantity_base', 'allocation_group_size',
        'status', 'reversed_by', 'reversed_at', 'reversal_reason',
    ];

    protected function casts(): array
    {
        return [
            'service_quantity_base' => 'decimal:3',
            'quantity_base' => 'decimal:3',
            'allocation_group_size' => 'integer',
            'reversed_at' => 'datetime',
        ];
    }

    public function scopePosted(Builder $query): Builder
    {
        return $query->where('status', self::POSTED);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(ServiceLine::class, 'service_line_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function posting(): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', Postings::SERVICE_USAGE)->where('natural_key', (string) $this->id)->first();
    }

    // ------------------------------------------------------------ Activity log

    /** The booking scan itself is logged as a scan; only a reversal is logged here. */
    protected function activityLogsCreation(): bool
    {
        return false;
    }

    protected function activityDescription(string $event): string
    {
        return __('Service usage reversed: :reason', ['reason' => $this->reversal_reason]);
    }
}
