<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ScanAction;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockScan extends Model
{
    use RecordsActivity;

    protected $fillable = [
        'product_id',
        'stock_item_id',
        'warehouse_id',
        'transfer_id',
        'action',
        'quantity',
        'quantity_base',
        'code',
        'user_id',
        'station',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'action' => ScanAction::class,
            'quantity_base' => 'decimal:3',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ------------------------------------------------------------ Activity log

    protected function activityStatusField(): ?string
    {
        return null;
    }

    protected function activityAction(string $event): string
    {
        return 'scan.' . strtolower((string) ($this->getAttributes()['action'] ?? 'other'));
    }

    protected function activityName(): string
    {
        return $this->action?->label() ?? __('Scan');
    }

    protected function activityDescription(string $event): string
    {
        static $names = [];
        $product = $names[$this->product_id] ??= (string) Product::query()->whereKey($this->product_id)->value('name');

        return $this->code
            ? "{$this->activityName()}: {$this->code} ({$product})"
            : "{$this->activityName()}: " . trans_choice(':n pack|:n packs', (int) $this->quantity, ['n' => (int) $this->quantity]) . " ({$product})";
    }
}
