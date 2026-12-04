<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Services\ExistingSystem\Postings;
use App\Support\Branches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something that did not arrive on a transfer: a labelled unit, or packs a counted line came up short. */
class MissingItem extends Model
{
    use RecordsActivity;

    public const OPEN = 'open';

    public const WRITTEN_OFF = 'written_off';

    public const RECOVERED = 'recovered';

    protected $fillable = [
        'transfer_id', 'product_id', 'stock_item_id', 'pack_id', 'packs', 'quantity_base', 'empty_container',
        'from_warehouse_id', 'to_warehouse_id', 'status', 'found_warehouse_id', 'decided_by', 'decided_at', 'reason',
    ];

    protected function casts(): array
    {
        return ['quantity_base' => 'decimal:3', 'decided_at' => 'datetime', 'packs' => 'integer', 'empty_container' => 'boolean'];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    /** Cases a user may see: all for Head Office, else those sent from or to their branches. */
    public function scopeVisible(Builder $query): Builder
    {
        $ids = Branches::ids();

        return $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q
            ->whereIn('to_warehouse_id', $ids)->orWhereIn('from_warehouse_id', $ids)));
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class);
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function foundWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'found_warehouse_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function label(): string
    {
        return $this->item?->code ?? trans_choice(':n pack (counted)|:n packs (counted)', $this->packs, ['n' => $this->packs]);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::WRITTEN_OFF => __('Written off'),
            self::RECOVERED => __('Found'),
            default => __('Awaiting decision'),
        };
    }

    /** Its posting to the existing system, once decided. */
    public function posting(): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', Postings::MISSING_CONFIRMATION)->where('natural_key', (string) $this->id)->first();
    }

    // ------------------------------------------------------------ Activity log

    protected function activityReference(): ?string
    {
        return $this->label();
    }

    protected function activityDescription(string $event): string
    {
        return $event === 'created'
            ? __('Not received: :what', ['what' => $this->label()])
            : __('Missing :what: :decision', ['what' => $this->label(), 'decision' => $this->statusLabel()]);
    }
}
