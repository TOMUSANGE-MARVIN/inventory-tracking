<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockItem;
use App\Services\GoodsReceiving;
use App\Services\StockTrackingService;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Head Office receives a supplier delivery against a purchase order raised in
 * the existing system: scan or count what came per order line, reject damaged
 * packs with a reason, and print labels for the accepted ones.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Receive purchase order')]
class PurchaseOrders extends Component
{
    #[Url(as: 'order')]
    public ?int $orderId = null;

    /** @var array<int, array{delivered: int|string, rejected: int|string, reason: string, over_delivery_approved: bool}> per order line id */
    public array $lines = [];

    public string $deliveryNote = '';

    public string $note = '';

    public string $search = '';

    public ?array $flash = null;

    /** Labelled units created by the last receipt, for printing. */
    public array $createdIds = [];

    public ?int $lastReceiptId = null;

    public function mount(StockTrackingService $tracking): void
    {
        abort_if(Gate::denies('adjustment_create'), 403);
        abort_unless(Branches::allows($tracking->headOffice()?->id), 403, __('Purchase orders are received at Head Office.'));

        if ($this->orderId) {
            $this->open($this->orderId);
        }
    }

    public function open(int $orderId): void
    {
        $order = PurchaseOrder::query()->open()->find($orderId);

        if (! $order) {
            $this->orderId = null;
            $this->flash = ['type' => 'error', 'message' => __('That purchase order is not open for receiving.')];

            return;
        }

        $this->orderId = $order->id;
        $this->lines = $order->lines()->pluck('id')
            ->mapWithKeys(fn ($id) => [$id => ['delivered' => 0, 'rejected' => 0, 'reason' => '', 'over_delivery_approved' => false]])
            ->all();
        $this->reset('deliveryNote', 'note', 'flash');
    }

    public function close(): void
    {
        $this->reset('orderId', 'lines', 'deliveryNote', 'note');
    }

    /** Scanning a product barcode counts one more pack on its order line (the first with packs still to come). */
    public function scanned(string $code, StockTrackingService $tracking): void
    {
        $order = $this->order();

        if (! $order) {
            // Scanning the order number opens it.
            $match = PurchaseOrder::query()->open()->where('reference', trim($code))->orWhere('external_id', trim($code))->first();
            if ($match) {
                $this->open($match->id);
            } else {
                $this->flash = ['type' => 'error', 'message' => __('Pick a purchase order first.')];
            }

            return;
        }

        $product = $tracking->findProduct($code);
        $candidates = $product ? $order->lines->where('product_id', $product->id) : collect();

        if ($candidates->isEmpty()) {
            $this->flash = ['type' => 'error', 'message' => $product
                ? __(':name is not on :ref. Keep it aside and tell the buyer.', ['name' => $product->name, 'ref' => $order->reference])
                : __('No product found for code :code.', ['code' => $code])];

            return;
        }

        $line = $candidates->first(fn (PurchaseOrderLine $l) => (int) $this->lines[$l->id]['delivered'] < $l->outstandingPacks()) ?? $candidates->first();
        $this->lines[$line->id]['delivered'] = (int) $this->lines[$line->id]['delivered'] + 1;
        $this->flash = ['type' => 'success', 'message' => __(':name – :n delivered', ['name' => $product->name, 'n' => $this->lines[$line->id]['delivered']])];
    }

    public function save(GoodsReceiving $receiving): void
    {
        $order = $this->order();
        abort_unless($order !== null, 404);

        try {
            $receipt = $receiving->receive($order, $this->lines, $this->deliveryNote, $this->note);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $receipt->load('lines');
        $this->createdIds = StockItem::query()->whereIn('goods_receipt_line_id', $receipt->lines->pluck('id'))->pluck('id')->all();
        $this->lastReceiptId = $receipt->id;

        $labelled = count($this->createdIds);
        $counted = (int) $receipt->lines->sum('single_use_quantity');
        $rejected = (int) $receipt->lines->sum('rejected_packs');
        $this->flash = ['type' => 'success', 'message' => collect([
            __(':ref recorded against :order.', ['ref' => $receipt->reference, 'order' => $order->reference]),
            $labelled ? trans_choice(':n unit labelled – stick a barcode on each.|:n units labelled – stick a barcode on each.', $labelled, ['n' => $labelled]) : null,
            $counted ? trans_choice(':n counted pack added to stock.|:n counted packs added to stock.', $counted, ['n' => $counted]) : null,
            $rejected ? trans_choice(':n pack rejected.|:n packs rejected.', $rejected, ['n' => $rejected]) : null,
        ])->filter()->join(' ')];

        $this->reset('orderId', 'lines', 'deliveryNote', 'note');
    }

    private function order(): ?PurchaseOrder
    {
        return $this->orderId
            ? PurchaseOrder::query()->open()->with('lines.product.packs', 'lines.pack')->find($this->orderId)
            : null;
    }

    public function render()
    {
        return view('livewire.tracking.purchase-orders', [
            'order' => $this->order(),
            'orders' => $this->orderId ? collect() : PurchaseOrder::query()->open()->withCount('lines')
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                    ->where('reference', 'like', "%{$this->search}%")->orWhere('supplier_name', 'like', "%{$this->search}%")))
                ->orderByDesc('ordered_at')->limit(50)->get(),
            'recent' => GoodsReceipt::query()->with('order:id,reference,supplier_name', 'receiver:id,name')->withCount('lines')->latest('id')->limit(10)->get(),
            'created' => StockItem::query()->with('product:id,name')->whereIn('id', $this->createdIds)->orderBy('id')->get(),
            'isSuperAdmin' => Branches::isSuperAdmin(),
        ]);
    }
}
