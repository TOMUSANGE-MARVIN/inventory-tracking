<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Models\StockTake;
use App\Models\StockTakeLine;
use App\Services\StockTakes as Takes;
use App\Services\StockTrackingService;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Count a location: scan every labelled unit, count the packs of counted
 * products, explain each difference against the official level, and send it
 * to Head Office for approval.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Stock take')]
class StockTakes extends Component
{
    #[Url(as: 'take')]
    public ?int $takeId = null;

    public ?int $warehouseId = null;

    /** @var array<string, string> reason per product id */
    public array $reasons = [];

    public string $note = '';

    public ?array $flash = null;

    public function mount(): void
    {
        abort_if(Gate::denies('transfer_access'), 403);

        $take = $this->takeId ? StockTake::query()->find($this->takeId) : null;
        if ($take && Branches::allows($take->warehouse_id)) {
            $this->warehouseId = $take->warehouse_id;
            $this->reasons = $take->lines()->whereNotNull('reason')->pluck('reason', 'product_id')->all();
        } else {
            $this->takeId = null;
            $this->warehouseId = Branches::warehouses()->first()?->id;
            $this->takeId = $this->openAt($this->warehouseId)?->id;
        }
    }

    public function updatedWarehouseId(): void
    {
        $this->takeId = $this->openAt((int) $this->warehouseId)?->id;
        $this->reset('reasons', 'flash');
    }

    private function openAt(?int $warehouseId): ?StockTake
    {
        return $warehouseId ? StockTake::query()->where('warehouse_id', $warehouseId)->whereIn('status', [StockTake::COUNTING, StockTake::SUBMITTED])->first() : null;
    }

    private function take(): ?StockTake
    {
        $take = $this->takeId ? StockTake::query()->with('warehouse:id,name', 'counter:id,name', 'approver:id,name')->find($this->takeId) : null;
        abort_if($take && ! Branches::allows($take->warehouse_id), 403);

        return $take;
    }

    public function open(int $id): void
    {
        $this->takeId = $id;
        $take = $this->take();
        $this->warehouseId = $take?->warehouse_id;
        $this->reasons = $take ? $take->lines()->whereNotNull('reason')->pluck('reason', 'product_id')->all() : [];
        $this->flash = null;
    }

    public function start(Takes $takes): void
    {
        $this->attempt(function () use ($takes) {
            $take = $takes->start((int) $this->warehouseId);
            $this->takeId = $take->id;

            return __(':ref started. Scan every labelled unit here; count the packs of counted products.', ['ref' => $take->reference]);
        });
    }

    public function scanned(string $code, StockTrackingService $tracking, Takes $takes): void
    {
        $take = $this->take();
        if (! $take || $take->status !== StockTake::COUNTING) {
            return;
        }

        $item = $tracking->findItem($code);
        if ($item) {
            $this->attempt(function () use ($takes, $take, $item) {
                $takes->scan($take, $item);

                return __(':code – :product counted (:left left).', ['code' => $item->code, 'product' => $item->product?->name, 'left' => \App\Support\Quantity::format($item->remainingQuantity(), $item->product?->baseUnit())])
                    . ($item->warehouse_id !== $take->warehouse_id ? ' ' . __('It is recorded at :where; it will be moved here on approval.', ['where' => $item->whereabouts() ?: __('no location')]) : '');
            });

            return;
        }

        $product = $tracking->findProduct($code);
        if ($product?->isCounted()) {
            // Each scan of a counted product's barcode is one more pack.
            $packs = (int) StockTakeLine::query()->where('stock_take_id', $take->id)->where('product_id', $product->id)->value('counted_packs') + 1;
            $this->attempt(function () use ($takes, $take, $product, $packs) {
                $takes->count($take, $product, $packs);

                return __(':name – :n packs counted.', ['name' => $product->name, 'n' => $packs]);
            });

            return;
        }

        $this->flash = ['type' => 'error', 'message' => $product
            ? __('That is the product barcode of :name. Scan each unit\'s SP- label instead.', ['name' => $product->name])
            : __('No item or product found for code :code.', ['code' => $code])];
    }

    public function setPacks(string $productId, $packs, Takes $takes): void
    {
        $take = $this->take();
        $product = \App\Models\Product::query()->findOrFail($productId);
        $this->attempt(function () use ($takes, $take, $product, $packs) {
            $takes->count($take, $product, max(0, (int) $packs));

            return null;
        });
    }

    public function unscan(int $itemId, Takes $takes): void
    {
        $this->attempt(function () use ($takes, $itemId) {
            $takes->unscan($this->take(), $itemId);

            return null;
        });
    }

    public function submit(Takes $takes): void
    {
        $this->attempt(function () use ($takes) {
            $take = $takes->submit($this->take(), $this->reasons);

            return __(':ref sent to Head Office for approval.', ['ref' => $take->reference]);
        });
    }

    public function cancel(Takes $takes): void
    {
        $this->attempt(function () use ($takes) {
            $takes->cancel($this->take());
            $this->takeId = null;

            return __('Stock take cancelled.');
        });
    }

    public function approve(Takes $takes): void
    {
        $this->attempt(function () use ($takes) {
            $take = $takes->approve($this->take());

            return __(':ref approved. Stock at :where now matches the count, and the differences are sent to the existing system.', ['ref' => $take->reference, 'where' => $take->warehouse?->name]);
        });
    }

    public function reject(Takes $takes): void
    {
        $this->attempt(function () use ($takes) {
            $take = $takes->reject($this->take(), $this->note);
            $this->note = '';

            return __(':ref rejected.', ['ref' => $take->reference]);
        });
    }

    private function attempt(callable $action): void
    {
        try {
            $message = $action();
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = $message ? ['type' => 'success', 'message' => $message] : null;
    }

    public function render(Takes $takes)
    {
        $take = $this->take();
        $summary = $take ? ($take->status === StockTake::COUNTING ? $takes->summary($take) : null) : null;

        return view('livewire.tracking.stock-takes', [
            'take' => $take,
            'locations' => Branches::warehouses(),
            'lines' => $summary['lines'] ?? ($take ? $take->lines()->with('product')->get()->sortBy('product.name')->values() : collect()),
            'unscanned' => $summary['unscanned'] ?? collect(),
            'scanned' => $take ? $take->scanned()->with('item:id,code,product_id,warehouse_id,status', 'item.product:id,name,base_uom')->latest('id')->limit(15)->get() : collect(),
            'canApprove' => $take ? Takes::canApprove($take) : false,
            'recent' => Branches::scope(StockTake::query())->with('warehouse:id,name', 'counter:id,name')->latest('id')->limit(15)->get(),
        ]);
    }
}
