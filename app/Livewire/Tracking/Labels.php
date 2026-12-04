<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Enums\ItemStatus;
use App\Models\Product;
use App\Models\StockItem;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Reprint item labels, e.g. when one is damaged or for stock already on the shelf. */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Print labels')]
class Labels extends Component
{
    #[Url]
    public string $productId = '';

    #[Url]
    public string $warehouseId = '';

    /** Barcode by default; a QR if the printer or scanner prefers it. */
    public string $type = 'barcode';

    public function render()
    {
        abort_if(Gate::denies('print_barcodes'), 403);

        $items = $this->productId === '' ? collect() : Branches::scope(StockItem::query())
            ->with('product:id,name')
            ->where('product_id', $this->productId)
            ->whereIn('status', [ItemStatus::IN_STOCK, ItemStatus::IN_USE, ItemStatus::FINISHED_REFILL])
            ->when($this->warehouseId !== '', fn ($q) => $q->where('warehouse_id', $this->warehouseId))
            ->orderBy('id')
            ->limit(200)
            ->get();

        return view('livewire.tracking.labels', [
            // Counted (QUANTITY-tracked) products have no unit labels.
            'products' => Product::query()->where(fn ($q) => $q->whereNull('tracking_mode')->orWhere('tracking_mode', '!=', Product::TRACK_QUANTITY))
                ->orderBy('name')->get(['id', 'name']),
            'warehouses' => Branches::warehouses(),
            'items' => $items,
        ]);
    }
}
