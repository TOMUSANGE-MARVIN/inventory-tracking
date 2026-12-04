<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Models\EmergencyPurchase;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\EmergencyPurchases as Purchases;
use App\Services\ExistingSystem\Locations;
use App\Services\StockTrackingService;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Emergency purchases at a branch: request, approve (with a maximum), record
 * what was bought with its receipt, and – within the approved amount, or once
 * approved over it – into stock with labels to print.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Emergency purchases')]
class EmergencyPurchases extends Component
{
    use WithFileUploads;

    #[Url]
    public string $show = 'open'; // open | done | closed

    public ?array $flash = null;

    // New request
    public bool $requesting = false;

    public ?int $warehouseId = null;

    public string $productSearch = '';

    public ?string $productId = null;

    public ?int $packId = null;

    public int|string $packs = 1;

    public string $estimate = '';

    public string $reason = '';

    // Acting on one purchase: approve | reject | buy
    public ?int $actingId = null;

    public string $mode = '';

    public string $amount = '';

    public string $note = '';

    public string $supplierId = '';

    public bool $newSupplier = false;

    public string $supplierName = '';

    public string $supplierPhone = '';

    public string $supplierTin = '';

    public $receipt = null;

    public bool $missingReceipt = false;

    public string $missingReason = '';

    /** Labelled units from the last purchase put into stock, for printing. */
    public array $createdIds = [];

    public function mount(): void
    {
        abort_if(Gate::denies('transfer_access'), 403);
        $this->warehouseId = $this->branches()->first()?->id;
    }

    private function branches()
    {
        return Branches::scope(Warehouse::query()->orderBy('id'), 'id')->get(['id', 'name', 'external_id'])
            ->reject(fn (Warehouse $w) => $w->external_id === Locations::HEAD_OFFICE_EXTERNAL_ID)->values();
    }

    public function updatedProductSearch(): void
    {
        $this->productId = null;
        $this->packId = null;
    }

    public function pickProduct(string $productId): void
    {
        $product = Product::query()->with('packs')->findOrFail($productId);
        $this->productId = $product->id;
        $this->productSearch = $product->name;
        $this->packId = $product->defaultPack()?->id;
    }

    /** A product barcode scanned (or typed) picks the product. */
    public function scanned(string $code, StockTrackingService $tracking): void
    {
        $product = $tracking->findProduct($code);
        if (! $product) {
            $this->flash = ['type' => 'error', 'message' => __('No product found for code :code.', ['code' => $code])];

            return;
        }
        $this->requesting = true;
        $this->pickProduct($product->id);
    }

    public function submitRequest(Purchases $purchases): void
    {
        $product = $this->productId ? Product::query()->find($this->productId) : null;
        if (! $product || ! $this->warehouseId) {
            $this->flash = ['type' => 'error', 'message' => __('Pick the branch and the product.')];

            return;
        }

        try {
            $purchase = $purchases->request((int) $this->warehouseId, $product, $this->packId ? ProductPack::query()->find($this->packId) : null,
                (int) $this->packs, $this->reason, is_numeric($this->estimate) ? (float) $this->estimate : null);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = ['type' => 'success', 'message' => __(':ref requested. A branch admin or Head Office must approve it before buying.', ['ref' => $purchase->reference])];
        $this->reset('requesting', 'productSearch', 'productId', 'packId', 'packs', 'estimate', 'reason');
    }

    public function act(int $id, string $mode): void
    {
        $purchase = $this->find($id);
        $this->reset('amount', 'note', 'supplierId', 'newSupplier', 'supplierName', 'supplierPhone', 'supplierTin', 'receipt', 'missingReceipt', 'missingReason');
        $this->actingId = $purchase->id;
        $this->mode = in_array($mode, ['approve', 'reject', 'buy'], true) ? $mode : 'approve';
        $this->amount = match ($this->mode) {
            'approve' => $purchase->estimated_amount ? (string) (float) $purchase->estimated_amount : '',
            default => '',
        };
        $this->packs = $purchase->quantity_packs;
        $this->flash = null;
    }

    public function stopActing(): void
    {
        $this->reset('actingId', 'mode', 'amount', 'note', 'receipt');
    }

    public function confirm(Purchases $purchases): void
    {
        $purchase = $this->find((int) $this->actingId);

        try {
            match ($this->mode) {
                'approve' => $purchases->approve($purchase, is_numeric($this->amount) ? (float) $this->amount : 0.0, $this->note),
                'reject' => $purchases->reject($purchase, $this->note),
                'buy' => $this->buy($purchases, $purchase),
            };
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $purchase->refresh();
        $this->flash = ['type' => 'success', 'message' => match (true) {
            $this->mode === 'approve' => __(':ref approved, up to :max.', ['ref' => $purchase->reference, 'max' => number_format((float) $purchase->approved_maximum)]),
            $this->mode === 'reject' => __(':ref rejected.', ['ref' => $purchase->reference]),
            $purchase->status === EmergencyPurchase::OVER_LIMIT => __(':ref cost more than approved. An approver must accept the amount before it goes into stock.', ['ref' => $purchase->reference]),
            default => $this->postedMessage($purchase),
        }];
        $this->stopActing();
    }

    private function buy(Purchases $purchases, EmergencyPurchase $purchase): void
    {
        $path = null;
        if ($this->receipt) {
            $this->validate(['receipt' => 'image|max:8192']);
            $path = $this->receipt->store('receipts/emergency', 'local');
        }

        $purchases->recordPurchase($purchase, is_numeric($this->amount) ? (float) $this->amount : 0.0, (int) $this->packs,
            $this->newSupplier ? ['name' => $this->supplierName, 'phone' => $this->supplierPhone, 'tin' => $this->supplierTin] : ['id' => $this->supplierId],
            $path, $this->missingReceipt, $this->missingReason);
    }

    public function approveOverLimit(int $id, Purchases $purchases): void
    {
        $purchase = $this->find($id);

        try {
            $purchases->approveOverLimit($purchase);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = ['type' => 'success', 'message' => $this->postedMessage($purchase->refresh())];
    }

    public function cancel(int $id, Purchases $purchases): void
    {
        try {
            $purchases->cancel($this->find($id));
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];
        }
    }

    private function postedMessage(EmergencyPurchase $purchase): string
    {
        $this->createdIds = StockItem::query()->where('batch', $purchase->reference)->pluck('id')->all();

        return __(':ref is in stock at :branch.', ['ref' => $purchase->reference, 'branch' => $purchase->warehouse?->name])
            . ($this->createdIds ? ' ' . trans_choice('Stick a label on the :n unit.|Stick a label on each of the :n units.', count($this->createdIds), ['n' => count($this->createdIds)]) : '');
    }

    private function find(int $id): EmergencyPurchase
    {
        $purchase = EmergencyPurchase::query()->with('warehouse:id,name')->findOrFail($id);
        abort_unless(Branches::allows($purchase->warehouse_id), 403);

        return $purchase;
    }

    public function render()
    {
        $statuses = match ($this->show) {
            'done' => [EmergencyPurchase::POSTED],
            'closed' => [EmergencyPurchase::REJECTED, EmergencyPurchase::CANCELLED],
            default => [EmergencyPurchase::REQUESTED, EmergencyPurchase::APPROVED, EmergencyPurchase::OVER_LIMIT],
        };

        $product = $this->productId ? Product::query()->with('packs')->find($this->productId) : null;

        return view('livewire.tracking.emergency-purchases', [
            'purchases' => Branches::scope(EmergencyPurchase::query())
                ->with('warehouse:id,name', 'product:id,name,base_uom,reference_price', 'pack', 'supplier:id,name', 'submission', 'requester:id,name', 'approver:id,name', 'purchaser:id,name', 'overLimitApprover:id,name')
                ->whereIn('status', $statuses)->latest('id')->limit(100)->get(),
            'openCount' => Branches::scope(EmergencyPurchase::query())->whereIn('status', [EmergencyPurchase::REQUESTED, EmergencyPurchase::APPROVED, EmergencyPurchase::OVER_LIMIT])->count(),
            'branches' => $this->branches(),
            'matches' => $this->requesting && ! $this->productId && mb_strlen($this->productSearch) >= 2
                ? Product::query()->where('name', 'like', "%{$this->productSearch}%")->orderBy('name')->limit(8)->get(['id', 'name'])
                : collect(),
            'product' => $product,
            // Their supplier list (emergency suppliers first); only suppliers with their id can be posted.
            'suppliers' => Supplier::query()->where('status', true)->whereNotNull('external_id')->orderByDesc('is_emergency_supplier')->orderBy('name')->get(['id', 'name', 'is_emergency_supplier']),
            'created' => StockItem::query()->with('product:id,name')->whereIn('id', $this->createdIds)->orderBy('id')->get(),
        ]);
    }
}
