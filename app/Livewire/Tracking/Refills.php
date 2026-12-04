<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Models\ItemRefill;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Services\StockTrackingService;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Refillable items that are used up, waiting to be refilled. Scanning one (or
 * tapping Refill) opens the refill: repacked from a bulk item (scan it too) or
 * a bought refill, and how much went in. It goes back into stock where it is,
 * with the same barcode.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Refills')]
class Refills extends Component
{
    #[Url]
    public string $warehouse = '';

    #[Url]
    public string $search = '';

    public ?array $flash = null;

    /** The container being refilled, and how. */
    public ?int $refillingId = null;

    public string $type = ItemRefill::REPACK;

    public string $quantity = '';

    public string $sourceCode = '';

    public string $note = '';

    public function mount(): void
    {
        abort_if(Gate::denies('transfer_access'), 403);
    }

    public function scanned(string $code, StockTrackingService $service): void
    {
        $item = $service->findItem($code);

        if (! $item) {
            $this->flash = ['type' => 'error', 'message' => __('No item found for code :code.', ['code' => $code])];

            return;
        }

        // While repacking, the next item scanned is the bulk one it is filled from.
        if ($this->refillingId && $this->type === ItemRefill::REPACK && $item->id !== $this->refillingId) {
            $this->sourceCode = $item->code;
            $this->flash = ['type' => 'success', 'message' => __('Refilling from :code – :product (:left left).', [
                'code' => $item->code, 'product' => $item->product?->name, 'left' => \App\Support\Quantity::format($item->remainingQuantity(), $item->product?->baseUnit()),
            ])];

            return;
        }

        $this->start($item->id);
    }

    public function refill(int $itemId): void
    {
        $this->start($itemId);
    }

    public function start(int $itemId): void
    {
        abort_if(Gate::denies('transfer_access'), 403);
        $item = StockItem::query()->with('product', 'pack')->findOrFail($itemId);

        if (! Branches::allows($item->warehouse_id)) {
            $this->flash = ['type' => 'error', 'message' => __(':code is not at your branch (:where).', ['code' => $item->code, 'where' => $item->whereabouts() ?: '—'])];

            return;
        }
        if ($item->status !== ItemStatus::FINISHED_REFILL) {
            $this->flash = ['type' => 'error', 'message' => __(':code is :status – only items waiting for a refill can be refilled.', ['code' => $item->code, 'status' => mb_strtolower($item->status->label())])];

            return;
        }

        $this->refillingId = $item->id;
        $this->type = ItemRefill::REPACK;
        $this->quantity = rtrim(rtrim(number_format($item->capacity(), 3, '.', ''), '0'), '.');
        $this->sourceCode = '';
        $this->note = '';
        $this->flash = null;
    }

    public function cancel(): void
    {
        $this->reset('refillingId', 'type', 'quantity', 'sourceCode', 'note');
    }

    public function save(StockTrackingService $service): void
    {
        abort_if(Gate::denies('transfer_access'), 403);
        $item = StockItem::query()->findOrFail($this->refillingId);
        Branches::authorize($item->warehouse_id);

        $source = null;
        if ($this->type === ItemRefill::REPACK && trim($this->sourceCode) !== '') {
            $source = $service->findItem(trim($this->sourceCode));
            if (! $source) {
                $this->flash = ['type' => 'error', 'message' => __('No item found for code :code.', ['code' => $this->sourceCode])];

                return;
            }
        }

        try {
            $service->refill($item, trim($this->note) ?: null, $this->type, is_numeric($this->quantity) ? (float) $this->quantity : 0.0, $source);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $item->refresh();
        $this->flash = ['type' => 'success', 'message' => __(':code – :product refilled with :amount at :where and back in stock (refill no. :n).', [
            'code' => $item->code, 'product' => $item->product->name, 'where' => $item->warehouse?->name, 'n' => $item->refill_count,
            'amount' => \App\Support\Quantity::format((float) $item->initial_quantity, $item->product->baseUnit()),
        ])];
        $this->cancel();
    }

    public function render()
    {
        abort_if(Gate::denies('transfer_access'), 403);

        $locations = Branches::warehouses();
        $warehouse = $this->warehouse !== '' && Branches::allows((int) $this->warehouse) ? (int) $this->warehouse : null;

        $waiting = Branches::scope(StockItem::query())
            ->with('product:id,name,code,unit', 'warehouse:id,name')
            ->where('status', ItemStatus::FINISHED_REFILL)
            ->when($warehouse, fn ($q) => $q->where('warehouse_id', $warehouse))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('code', 'like', "%{$this->search}%")
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$this->search}%"))))
            ->orderBy('warehouse_id')
            ->get();

        // When each item was emptied, and how many clients its last fill served.
        $emptied = StockScan::query()->where('action', ScanAction::RETURNED_FOR_REFILL)
            ->whereIn('stock_item_id', $waiting->pluck('id'))
            ->selectRaw('stock_item_id, MAX(created_at) as at')->groupBy('stock_item_id')->pluck('at', 'stock_item_id');
        // Order by time, then id for scans made in the same second.
        $order = fn ($scan) => $scan->created_at->format('YmdHis') . str_pad((string) $scan->id, 12, '0', STR_PAD_LEFT);
        $opened = StockScan::query()->where('action', ScanAction::IN_USE)
            ->whereIn('stock_item_id', $waiting->pluck('id'))
            ->get(['id', 'stock_item_id', 'created_at'])->groupBy('stock_item_id')
            ->map(fn ($g) => $g->map($order)->max());
        $served = StockScan::query()->where('action', ScanAction::SERVED_CLIENT)
            ->whereIn('stock_item_id', $waiting->pluck('id'))
            ->get(['id', 'stock_item_id', 'quantity', 'created_at'])->groupBy('stock_item_id');

        $rows = $waiting->map(fn (StockItem $item) => [
            'item' => $item,
            'emptied_at' => isset($emptied[$item->id]) ? \Illuminate\Support\Carbon::parse($emptied[$item->id]) : null,
            'clients' => (int) $served->get($item->id, collect())
                ->filter(fn ($s) => $order($s) > ($opened[$item->id] ?? ''))->sum('quantity'),
        ]);

        $refilled = Branches::scope(ItemRefill::query())
            ->with('item:id,code,product_id', 'item.product:id,name,base_uom', 'source:id,code', 'warehouse:id,name', 'user:id,name')
            ->latest('id')->limit(10)->get();

        $refilling = $this->refillingId ? StockItem::query()->with('product', 'pack', 'warehouse:id,name')->find($this->refillingId) : null;
        $source = $refilling && $this->sourceCode !== '' ? app(StockTrackingService::class)->findItem($this->sourceCode) : null;

        return view('livewire.tracking.refills', [
            'locations' => $locations,
            'rows' => $rows,
            'byLocation' => $rows->groupBy(fn ($r) => $r['item']->warehouse?->name ?? '—'),
            'refilled' => $refilled,
            'refilling' => $refilling,
            'source' => $source,
            'refilledThisMonth' => Branches::scope(StockScan::query())->where('action', ScanAction::REFILLED)->where('created_at', '>=', today()->startOfMonth())->count(),
            'hqId' => app(StockTrackingService::class)->headOffice()?->id,
        ]);
    }
}
