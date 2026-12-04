<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\HasAdvancedFilter;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read Product|null $product
 * @property-read Warehouse|null $warehouse
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransferDetails advancedFilter($data)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransferDetails newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransferDetails newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransferDetails query()
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
class TransferDetails extends Model
{
    use HasAdvancedFilter;
    use HasFactory;

    protected const ATTRIBUTES = [
        'id',
        'product_id',
        'warehouse_id',
        'quantity',
        'created_at',
        'updated_at',
    ];

    public array $orderable = self::ATTRIBUTES;

    public array $filterable = self::ATTRIBUTES;

    protected $fillable = [
        'transfer_id',
        'product_id',
        'warehouse_id',
        'quantity',
        'is_counted',
        'pack_id',
        'quantity_base',
        'received_quantity',
    ];

    protected function casts(): array
    {
        return ['is_counted' => 'boolean', 'quantity_base' => 'decimal:3'];
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class);
    }

    /** Base amount per pack on this line. */
    public function netPerPack(): float
    {
        return $this->quantity > 0 ? (float) $this->quantity_base / $this->quantity : 0.0;
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'id');
    }
}
