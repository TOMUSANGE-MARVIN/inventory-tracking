<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Services\ExistingSystem\Postings;
use App\Support\Branches;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Head Office receives a delivery against a purchase order from the existing
 * system: per order line, how many packs came, how many were rejected and why.
 * Accepted packs enter Head Office stock (labelled one by one, or counted for
 * single-use products) and the receipt is posted to the existing system.
 */
class GoodsReceiving
{
    public function __construct(private readonly StockTrackingService $tracking) {}

    /**
     * @param array<int, array{delivered?: int|float|string, rejected?: int|float|string, reason?: ?string, over_delivery_approved?: bool}> $lines per purchase order line id
     */
    public function receive(PurchaseOrder $order, array $lines, ?string $deliveryNote = null, ?string $note = null): GoodsReceipt
    {
        $headOffice = $this->tracking->headOffice();
        if (! $headOffice || ($order->warehouse_id !== null && $order->warehouse_id !== $headOffice->id)) {
            throw new RuntimeException(__('Purchase orders are received at Head Office.'));
        }
        Branches::authorize($headOffice->id);

        if (! in_array($order->status, [null, PurchaseOrder::ORDERED, PurchaseOrder::PARTIALLY_RECEIVED], true)) {
            throw new RuntimeException(__(':ref is :status and cannot be received against.', ['ref' => $order->reference, 'status' => Str::lower((string) $order->status)]));
        }

        $orderLines = $order->lines()->with('product.packs', 'pack')->get()->keyBy('id');
        $entered = collect($lines)
            ->map(fn ($l) => [
                'delivered' => $this->whole($l['delivered'] ?? 0),
                'rejected' => $this->whole($l['rejected'] ?? 0),
                'reason' => trim((string) ($l['reason'] ?? '')) ?: null,
                'over' => (bool) ($l['over_delivery_approved'] ?? false),
            ])
            ->filter(fn ($l) => $l['delivered'] > 0);

        if ($entered->isEmpty()) {
            throw new RuntimeException(__('Enter how many packs were delivered on at least one line.'));
        }

        foreach ($entered as $lineId => $l) {
            $line = $orderLines->get($lineId) ?? throw new RuntimeException(__('That line is not on :ref.', ['ref' => $order->reference]));
            $name = $line->product?->name;

            if ($l['rejected'] > $l['delivered']) {
                throw new RuntimeException(__(':name: more packs rejected than delivered.', ['name' => $name]));
            }
            if ($l['rejected'] > 0 && $l['reason'] === null) {
                throw new RuntimeException(__(':name: say why packs were rejected.', ['name' => $name]));
            }

            $accepted = $l['delivered'] - $l['rejected'];
            if ($accepted > $line->outstandingPacks() + 0.0005) {
                if (! $l['over']) {
                    throw new RuntimeException(__(':name: :n packs accepted but only :left still on order. An over-delivery needs approval.', ['name' => $name, 'n' => $accepted, 'left' => $this->trim($line->outstandingPacks())]));
                }
                if (! Branches::isSuperAdmin()) {
                    throw new RuntimeException(__('Only a super admin can approve an over-delivery.'));
                }
            }
        }

        return DB::transaction(function () use ($order, $orderLines, $entered, $headOffice, $deliveryNote, $note): GoodsReceipt {
            $receipt = GoodsReceipt::query()->create([
                'reference' => 'GRN-' . now()->format('ymd') . '-' . Str::upper(Str::random(4)),
                'purchase_order_id' => $order->id,
                'warehouse_id' => $headOffice->id,
                'received_by' => auth()->id(),
                'received_at' => now(),
                'delivery_note' => trim((string) $deliveryNote) ?: null,
                'note' => trim((string) $note) ?: null,
            ]);

            foreach ($entered as $lineId => $l) {
                /** @var PurchaseOrderLine $orderLine */
                $orderLine = $orderLines->get($lineId);
                /** @var Product $product */
                $product = $orderLine->product;
                $pack = $orderLine->pack ?? $product->defaultPack();
                $accepted = $l['delivered'] - $l['rejected'];
                $over = $accepted > $orderLine->outstandingPacks() + 0.0005;

                $line = GoodsReceiptLine::query()->create([
                    'goods_receipt_id' => $receipt->id,
                    'purchase_order_line_id' => $orderLine->id,
                    'po_line_external_id' => $orderLine->external_id,
                    'product_id' => $product->id,
                    'pack_id' => $pack?->id,
                    'delivered_packs' => $l['delivered'],
                    'rejected_packs' => $l['rejected'],
                    'rejection_reason' => $l['rejected'] > 0 ? $l['reason'] : null,
                    'accepted_packs' => $accepted,
                    'accepted_base_quantity' => $accepted * $product->netQuantity($pack),
                    'unit_cost_per_pack' => $orderLine->unit_cost_per_pack,
                    'over_delivery_approved' => $over,
                    'over_delivery_approved_by' => $over ? auth()->id() : null,
                ]);

                if ($accepted > 0) {
                    $items = $this->tracking->receiveArrival($product, $headOffice->id, $accepted, $receipt->reference, __('Received on :ref', ['ref' => $order->reference]), $pack, $line->id);
                    $line->update([
                        'barcodes_generated' => $items->count(),
                        'single_use_quantity' => $product->isCounted() ? $accepted : 0,
                    ]);
                }
            }

            app(Postings::class)->goodsReceived($receipt);

            $this->updateOrderStatus($order);

            return $receipt;
        });
    }

    /** Fully received once every line has nothing outstanding; their next sync gives the official status. */
    private function updateOrderStatus(PurchaseOrder $order): void
    {
        $outstanding = $order->lines()->get()->sum(fn (PurchaseOrderLine $l) => $l->outstandingPacks());

        $order->update(['status' => $outstanding > 0.0005 ? PurchaseOrder::PARTIALLY_RECEIVED : PurchaseOrder::RECEIVED]);
    }

    /** Packs are whole: a pack is either delivered or not. */
    private function whole(int|float|string|null $value): int
    {
        $number = (float) $value;
        if ($number < 0 || floor($number) !== $number) {
            throw new RuntimeException(__('Enter whole packs (0 or more).'));
        }

        return (int) $number;
    }

    private function trim(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
