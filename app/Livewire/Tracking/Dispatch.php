<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Models\Product;
use App\Models\Warehouse;
use App\Services\StockTrackingService;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;
use Throwable;

#[Layout('layouts.app', ['plain' => true])]
#[Title('Dispatch to branch')]
class Dispatch extends Component
{
    public ?int $fromWarehouseId = null;

    public ?int $toWarehouseId = null;

    /** @var array<int, array{code:string, product:string}> units keyed by item id */
    public array $items = [];

    /** @var array<string, int> packs of counted (QUANTITY-tracked) products, per product id */
    public array $counted = [];

    public string $note = '';

    public ?array $flash = null;

    public function mount(StockTrackingService $service): void
    {
        abort_if(Gate::denies('transfer_create'), 403);

        $this->fromWarehouseId = Branches::isSuperAdmin() ? $service->headOffice()?->id : Branches::warehouses()->first()?->id;
    }

    public function updatedFromWarehouseId(): void
    {
        Branches::authorize((int) $this->fromWarehouseId);

        // Items are only valid for the location they were scanned at.
        $this->items = [];
        $this->counted = [];
    }

    public function scanned(string $code, StockTrackingService $service): void
    {
        $item = $service->findItem($code);

        if (! $item) {
            $product = $service->findProduct($code);

            if ($product?->isCounted()) {
                $this->setCounted((string) $product->id, ($this->counted[$product->id] ?? 0) + 1, $service);

                return;
            }

            $this->flash = ['type' => 'error', 'message' => $product
                ? __('That is the product barcode. Scan the item\'s own SP- label instead.')
                : __('No item found for code :code', ['code' => $code])];

            return;
        }

        if (isset($this->items[$item->id])) {
            $this->flash = ['type' => 'warning', 'message' => __(':code is already on this dispatch.', ['code' => $item->code])];

            return;
        }

        try {
            $service->assertDispatchable($item, (int) $this->fromWarehouseId);
        } catch (RuntimeException $runtimeException) {
            $this->flash = ['type' => 'error', 'message' => $runtimeException->getMessage()];

            return;
        }

        $this->items[$item->id] = ['code' => $item->code, 'product' => $item->product->name];
        $this->flash = ['type' => 'success', 'message' => __('Added :code – :name', ['code' => $item->code, 'name' => $item->product->name])];
    }

    /** Set how many packs of a counted product go (0 removes it), up to what the location holds. */
    public function setCounted(string $productId, int $packs, StockTrackingService $service): void
    {
        $product = Product::query()->find($productId);

        if (! $product?->isCounted()) {
            return;
        }

        if ($packs <= 0) {
            unset($this->counted[$productId]);

            return;
        }

        $available = $service->countedAvailable($product, (int) $this->fromWarehouseId)['packs'];

        if ($available <= 0) {
            unset($this->counted[$productId]);
            $this->flash = ['type' => 'error', 'message' => __('No :name at this location.', ['name' => $product->name])];

            return;
        }

        $this->counted[$productId] = min($packs, $available);
        $this->flash = $packs > $available
            ? ['type' => 'warning', 'message' => __('Only :n of :name at this location.', ['n' => $available, 'name' => $product->name])]
            : ['type' => 'success', 'message' => __(':name – :n', ['name' => $product->name, 'n' => $this->counted[$productId]])];
    }

    public function remove(int $itemId): void
    {
        unset($this->items[$itemId]);
    }

    public function dispatchTransfer(StockTrackingService $service): void
    {
        abort_if(Gate::denies('transfer_create'), 403);
        Branches::authorize((int) $this->fromWarehouseId);

        try {
            $transfer = $service->dispatch((int) $this->fromWarehouseId, (int) $this->toWarehouseId, array_keys($this->items), $this->note ?: null, $this->counted);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        session()->flash('tracking', ['type' => 'success', 'message' => __('Transfer :ref dispatched. The branch scans the items in to receive them.', ['ref' => $transfer->reference])]);

        $this->redirectRoute('tracking.transfers', navigate: true);
    }

    public function render()
    {
        return view('livewire.tracking.dispatch', [
            'fromWarehouses' => Branches::warehouses(),
            'warehouses' => Warehouse::query()->orderBy('id')->get(['id', 'name']),
            'grouped' => collect($this->items)->map(fn ($i, $id) => $i + ['id' => $id])->groupBy('product'),
            'countedProducts' => Product::query()->with('packs')->whereIn('id', array_keys($this->counted))->get()->keyBy('id'),
        ]);
    }
}
