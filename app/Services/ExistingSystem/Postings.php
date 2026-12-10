<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use App\Enums\ScanAction;
use App\Models\EmergencyPurchase;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\ItemDisposal;
use App\Models\ItemRefill;
use App\Models\MissingItem;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\ServiceUsage;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Models\StockTake;
use App\Models\StockTakeLine;
use App\Models\SupplierSubmission;
use App\Models\Transfer;
use App\Models\TransferDetails;
use App\Models\TransferRequest;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Queues what happened in the module as postings to the existing system's
 * API (sent by OutboundSender). Called inside the same database transaction
 * as the change, so a posting is queued if and only if the change was saved.
 *
 * PROVISIONAL payloads: their workbook names the endpoints, natural keys and
 * rules, but not every request field. Field names here follow their Field
 * Mapping sheet and are to be checked against their final specification.
 */
class Postings
{
    public const TRANSFER_DISPATCH = 'transfer_dispatch';

    public const TRANSFER_RECEIPT = 'transfer_receipt';

    public const DISPATCH_CANCELLATION = 'dispatch_cancellation';

    public const ITEM_DISPOSAL = 'item_disposal';

    public const REFILL = 'refill';

    public const GOODS_RECEIPT = 'goods_receipt';

    public const MISSING_CONFIRMATION = 'missing_confirmation';

    public const SERVICE_USAGE = 'service_usage';

    public const SERVICE_USAGE_REVERSAL = 'service_usage_reversal';

    public const SUPPLIER_SUBMISSION = 'supplier_submission';

    public const EMERGENCY_PURCHASE = 'emergency_purchase';

    public const STOCK_ADJUSTMENT = 'stock_adjustment';

    /**
     * Goods received at Head Office against a purchase order. Their rules:
     * delivered ≤ ordered unless over_delivery_approved; rejected packs are
     * not posted as stock; barcodes_generated + single_use_quantity = accepted
     * base units ÷ net; one receipt per module_receipt_id.
     */
    public function goodsReceived(GoodsReceipt $receipt): void
    {
        $receipt->loadMissing('order', 'lines.pack', 'lines.items');

        $this->queue(self::GOODS_RECEIPT, (string) $receipt->id, '/v1/goods-receipts', [
            'module_receipt_id' => $receipt->id,
            'module_reference' => $receipt->reference,
            'order_number' => $receipt->order?->external_id,
            'supplier_id' => $this->numeric($receipt->order?->supplier_external_id),
            'location' => Locations::forPosting($receipt->warehouse),
            'received_at' => $receipt->received_at->toIso8601String(),
            'delivery_note' => $receipt->delivery_note,
            'actor_user_id' => $this->actor(),
            'lines' => $receipt->lines->map(fn (GoodsReceiptLine $l) => [
                'line_id' => $this->numeric($l->po_line_external_id),
                'product_id' => $this->productExternalId($l->product_id),
                'pack_id' => $this->numeric($l->pack?->external_id),
                'delivered_packs' => $this->decimal($l->delivered_packs),
                'accepted_packs' => $this->decimal($l->accepted_packs),
                'rejected_packs' => $this->decimal($l->rejected_packs),
                'rejection_reason' => $l->rejection_reason,
                'accepted_base_quantity' => $this->decimal($l->accepted_base_quantity),
                'unit_cost_per_pack' => $l->unit_cost_per_pack === null ? null : number_format((float) $l->unit_cost_per_pack, 2, '.', ''),
                'over_delivery_approved' => $l->over_delivery_approved,
                'over_delivery_approved_by' => $l->over_delivery_approved ? $this->numeric(User::query()->whereKey($l->over_delivery_approved_by)->value('external_id')) : null,
                'barcodes_generated' => $l->barcodes_generated,
                'single_use_quantity' => $this->decimal($l->single_use_quantity),
                'item_barcodes' => $l->items->pluck('code')->sort()->values()->all(),
            ])->all(),
        ]);
    }

    /**
     * @param Collection<int, StockItem> $items
     * @param array<int>                 $emptyIds items travelling as empty containers (for refill), not stock
     */
    public function transferDispatched(Transfer $transfer, Collection $items, array $emptyIds): void
    {
        $isEmpty = fn (StockItem $i) => in_array($i->id, $emptyIds, true);
        $request = $transfer->transferRequest;
        $requestLines = $request?->lines()->get()->keyBy('product_id');

        $this->queue(self::TRANSFER_DISPATCH, $transfer->id, '/v1/transfer-dispatches', [
            'module_dispatch_id' => $transfer->id,
            'module_reference' => $transfer->reference,
            'transfer_number' => $request?->kind === TransferRequest::TRANSFER ? $request->external_id : null,
            'requisition_number' => $request?->kind === TransferRequest::REQUISITION ? $request->external_id : null,
            'from_location' => Locations::forPosting($transfer->fromWarehouse),
            'to_branch_id' => Locations::forPosting($transfer->toWarehouse),
            'dispatched_at' => $transfer->dispatched_at?->toIso8601String(),
            'actor_user_id' => $this->actor(),
            'lines' => [
                ...$this->lines($items->reject($isEmpty), fn ($productId) => ['line_id' => $requestLines?->get($productId)?->external_id]),
                ...$this->countedLines($transfer, 'quantity', fn ($productId) => ['line_id' => $requestLines?->get($productId)?->external_id]),
            ],
            // Empty refillable containers travelling for refill: not stock, listed for traceability.
            'empty_containers' => $this->lines($items->filter($isEmpty)),
        ], holdUnless: $transfer->fromWarehouse?->is_head_office ? 'head_office_dispatches' : null);
    }

    /**
     * @param Collection<int, StockItem> $received
     * @param Collection<int, StockItem> $missing
     * @param array<int>                 $emptyIds
     */
    public function transferReceived(Transfer $transfer, Collection $received, Collection $missing, array $emptyIds): void
    {
        $isEmpty = fn (StockItem $i) => in_array($i->id, $emptyIds, true);

        $this->queue(self::TRANSFER_RECEIPT, $transfer->id, '/v1/transfer-receipts', [
            'module_receipt_id' => $transfer->id,
            'module_dispatch_id' => $transfer->id,
            'to_branch_id' => Locations::forPosting($transfer->toWarehouse),
            'received_at' => $transfer->received_at?->toIso8601String(),
            'actor_user_id' => $this->actor(),
            'lines' => [...$this->lines($received->reject($isEmpty)), ...$this->countedLines($transfer, 'received')],
            'missing' => [...$this->lines($missing->reject($isEmpty)), ...$this->countedLines($transfer, 'missing')],
            'empty_containers' => $this->lines($received->filter($isEmpty)),
            'missing_empty_containers' => $this->lines($missing->filter($isEmpty)),
        ], dependsOn: $this->dispatchOf($transfer));
    }

    public function transferCancelled(Transfer $transfer, string $reason): void
    {
        $this->queue(self::DISPATCH_CANCELLATION, $transfer->id, '/v1/transfer-dispatches/{dispatch_reference}/cancellation', [
            'module_dispatch_id' => $transfer->id,
            'reason' => $reason,
            'cancelled_at' => now()->toIso8601String(),
            'actor_user_id' => $this->actor(),
        ], dependsOn: $this->dispatchOf($transfer));
    }

    /**
     * An item in use was used to completion: thrown away, or emptied to wait
     * for a refill. Their rule: residual = initial − configured deductions;
     * the residual is written off (or back) on their side.
     */
    /**
     * One fill of an item reconciled. Their rule: residual = initial − configured
     * deductions; above their tolerance it is held for review (branch admin +
     * Head Office). What was repacked out of a bulk item is reported apart, as
     * their refill posting already moved it.
     */
    public function itemFinished(StockItem $item, ScanAction $action, ItemDisposal $disposal): void
    {
        $this->queue(self::ITEM_DISPOSAL, "{$item->code}:{$disposal->fill_no}", '/v1/item-disposals', [
            'item_barcode' => $item->code,
            'lifecycle_cycle_no' => $disposal->fill_no,
            'product_id' => $this->productExternalId($item->product_id),
            'pack_id' => $this->packExternalId($item->pack_id),
            'location' => Locations::forPosting(Warehouse::query()->find($disposal->warehouse_id)),
            'outcome' => $action === ScanAction::DISPOSED ? 'FINISHED_DISPOSED' : 'FINISHED_NEEDS_REFILL',
            'initial_quantity_base' => $this->decimal($disposal->initial_quantity),
            'configured_deductions_base' => $this->decimal($disposal->service_deductions),
            'repacked_out_base' => $this->decimal($disposal->repacked_out),
            'residual_quantity_base' => $this->decimal($disposal->residual),
            'reason' => $disposal->reason,
            'customers_served' => $this->customersSinceLastFill($item),
            'finished_at' => $disposal->created_at->toIso8601String(),
            'actor_user_id' => $this->actor(),
        ]);
    }

    /** A container filled again. Their rule: same barcode, refill_count + 1, source product given for a repack. */
    public function itemRefilled(StockItem $item, ItemRefill $refill): void
    {
        $source = $refill->source;

        $this->queue(self::REFILL, "{$item->code}:{$refill->refill_no}", '/v1/refills', [
            'item_barcode' => $item->code,
            'refill_no' => $refill->refill_no,
            'refill_type' => $refill->type === ItemRefill::REPACK ? 'REPACK' : 'PURCHASED',
            'product_id' => $this->productExternalId($item->product_id),
            'pack_id' => $this->packExternalId($item->pack_id),
            'location' => Locations::forPosting(Warehouse::query()->find($refill->warehouse_id)),
            'quantity_base' => $this->decimal($refill->quantity_base),
            'source_product_id' => $source ? $this->productExternalId($source->product_id) : null,
            'source_pack_id' => $source ? $this->packExternalId($source->pack_id) : null,
            'source_item_barcode' => $source?->code,
            'note' => $refill->note,
            'refilled_at' => $refill->created_at->toIso8601String(),
            'actor_user_id' => $this->actor(),
        ]);
    }

    /**
     * Head Office's decision on something that did not arrive on a transfer.
     * Their rules: Head Office approval; outcome WRITE_OFF or FOUND_AT_LOCATION;
     * the approver holds an approval role; MISSING → WRITTEN_OFF or RECOVERED.
     * Waits for the transfer's receipt, which reported it missing.
     */
    public function missingConfirmed(MissingItem $case): void
    {
        $case->loadMissing('transfer', 'item', 'foundWarehouse');

        $this->queue(self::MISSING_CONFIRMATION, (string) $case->id, '/v1/missing-item-confirmations', [
            'module_missing_id' => $case->id,
            'module_dispatch_id' => $case->transfer_id,
            'module_reference' => $case->transfer?->reference,
            'product_id' => $this->productExternalId($case->product_id),
            'pack_id' => $this->packExternalId($case->pack_id),
            'item_barcode' => $case->item?->code,
            'empty_container' => $case->empty_container,
            'quantity_packs' => $case->packs,
            'quantity_base' => $this->decimal($case->quantity_base),
            'outcome' => $case->status === MissingItem::WRITTEN_OFF ? 'WRITE_OFF' : 'FOUND_AT_LOCATION',
            'found_location' => $case->foundWarehouse ? Locations::forPosting($case->foundWarehouse) : null,
            'reason' => $case->reason,
            'approver_user_id' => $this->actor(),
            'decided_at' => $case->decided_at?->toIso8601String(),
        ], dependsOn: OutboundTransaction::query()->where('type', self::TRANSFER_RECEIPT)->where('natural_key', $case->transfer_id)->first());
    }

    /**
     * An item used on a booked service line. Their system deducts the
     * service's configured grams from branch stock, once per line (GAP-25),
     * and refuses a second event for the same (line, item) with DUPLICATE_ITEM.
     */
    public function serviceUsed(ServiceUsage $usage): void
    {
        $usage->loadMissing('line', 'item', 'warehouse');

        $this->queue(self::SERVICE_USAGE, (string) $usage->id, '/v1/service-usage-events', [
            'module_usage_id' => $usage->id,
            'service_line_id' => $this->numeric($usage->line->external_id),
            'booking_number' => $usage->line->booking_number,
            'branch_id' => Locations::forPosting($usage->warehouse),
            'item_barcode' => $usage->item->code,
            'product_id' => $this->productExternalId($usage->product_id),
            'pack_id' => $this->packExternalId($usage->item->pack_id),
            'service_quantity_base' => $this->decimal($usage->service_quantity_base),
            'quantity_base' => $this->decimal($usage->quantity_base),
            'allocation_group_size' => $usage->allocation_group_size,
            'staff_employee_id' => $this->numeric($usage->line->staff_employee_id),
            'actor_user_id' => $this->actor(),
            'used_at' => $usage->created_at->toIso8601String(),
        ], holdUnless: 'service_usage');
    }

    /** A usage undone (e.g. the service was cancelled): their system credits the grams back. */
    public function serviceUsageReversed(ServiceUsage $usage): void
    {
        $event = OutboundTransaction::query()->where('type', self::SERVICE_USAGE)->where('natural_key', (string) $usage->id)->first();

        $this->queue(self::SERVICE_USAGE_REVERSAL, (string) $usage->id, '/v1/service-usage-events/{event_reference}/reversal', [
            'module_usage_id' => $usage->id,
            'reason' => $usage->reversal_reason,
            'approver_user_id' => $this->actor(),
            'reversed_at' => $usage->reversed_at?->toIso8601String(),
        ], dependsOn: $event);
    }

    /** A supplier their system does not know yet: it matches or creates one (or holds it for Finance). */
    public function supplierSubmitted(SupplierSubmission $submission): OutboundTransaction
    {
        $submission->loadMissing('warehouse');

        return $this->queue(self::SUPPLIER_SUBMISSION, $submission->reference, '/v1/supplier-submissions', [
            'module_supplier_ref' => $submission->reference,
            'name' => $submission->name,
            'phone' => $submission->phone,
            'tin' => $submission->tin,
            'branch_id' => Locations::forPosting($submission->warehouse),
            'is_emergency_supplier' => true,
            'actor_user_id' => $this->actor(),
        ]);
    }

    /**
     * An approved emergency purchase, bought and in the branch's stock. Their
     * system posts it at the actual amount paid (Dr branch inventory / Cr
     * branch petty cash); the variance against the reference price is only
     * reported. A new supplier is referred to by its submission, which must
     * reach them first.
     *
     * @param Collection<int, StockItem> $items labelled units (none for a counted product)
     */
    public function emergencyPurchased(EmergencyPurchase $purchase, Collection $items): void
    {
        $purchase->loadMissing('warehouse', 'supplier', 'submission', 'product');
        $user = fn (?string $id) => $id ? $this->numeric(User::query()->whereKey($id)->value('external_id')) : null;
        $net = $purchase->product->netQuantity($purchase->pack);

        $this->queue(self::EMERGENCY_PURCHASE, (string) $purchase->id, '/v1/emergency-purchases', [
            'module_purchase_id' => $purchase->id,
            'module_reference' => $purchase->reference,
            'branch_id' => Locations::forPosting($purchase->warehouse),
            'product_id' => $this->productExternalId($purchase->product_id),
            'pack_id' => $this->packExternalId($purchase->pack_id),
            'quantity_packs' => $purchase->quantity_packs,
            'quantity_base' => $this->decimal($purchase->quantity_packs * $net),
            'actual_amount' => number_format((float) $purchase->actual_amount, 2, '.', ''),
            'approved_maximum' => number_format((float) $purchase->approved_maximum, 2, '.', ''),
            'over_limit_approved_by' => $user($purchase->over_limit_approved_by),
            'supplier_id' => $this->numeric($purchase->supplier?->external_id),
            'supplier_submission_ref' => $purchase->supplier?->external_id ? null : $purchase->submission?->reference,
            'receipt_image_url' => $purchase->receipt_path ? \Illuminate\Support\Facades\URL::signedRoute('emergency-purchases.receipt', $purchase) : null,
            'missing_receipt' => $purchase->missing_receipt,
            'missing_receipt_reason' => $purchase->missing_receipt_reason,
            'reason' => $purchase->reason,
            'requested_by' => $user($purchase->requested_by),
            'approver_user_id' => $user($purchase->approved_by),
            'purchaser_user_id' => $user($purchase->purchased_by),
            'approved_at' => $purchase->approved_at?->toIso8601String(),
            'purchased_at' => $purchase->purchased_at?->toIso8601String(),
            'item_barcodes' => $items->pluck('code')->sort()->values()->all(),
        ], dependsOn: $purchase->supplier?->external_id ? null : $purchase->submission?->posting(), holdUnless: 'emergency_purchases');
    }

    /**
     * An approved stock take. Their rules: each line carries the official
     * level counted against (with its version), the count and the difference,
     * and a reason; approver ≠ counter; a version that changed since the
     * count is refused (409 CONFLICT_VERSION) and the location is counted again.
     */
    public function stockAdjusted(StockTake $take): void
    {
        $take->loadMissing('warehouse', 'lines');
        $user = fn (?string $id) => $id ? $this->numeric(User::query()->whereKey($id)->value('external_id')) : null;

        $this->queue(self::STOCK_ADJUSTMENT, $take->reference, '/v1/stock-adjustments', [
            'module_stocktake_id' => $take->reference,
            'location' => Locations::forPosting($take->warehouse),
            'counted_by' => $user($take->counted_by),
            'approver_user_id' => $user($take->approved_by),
            'counted_at' => $take->submitted_at?->toIso8601String(),
            'approved_at' => $take->approved_at?->toIso8601String(),
            'lines' => $take->lines
                // Only products their system knows; one it has no level for is counted against zero.
                ->filter(fn (StockTakeLine $l) => $this->productExternalId($l->product_id) !== null)
                ->map(fn (StockTakeLine $l) => [
                    'product_id' => $this->productExternalId($l->product_id),
                    'expected_base' => $this->decimal($l->expected_base ?? 0),
                    'expected_version' => $l->expected_version === null ? null : $this->numeric($l->expected_version),
                    'counted_base' => $this->decimal($l->counted_base),
                    'delta_base' => $this->decimal((float) $l->counted_base - (float) ($l->expected_base ?? 0)),
                    'reason' => $l->reason,
                ])->values()->all(),
        ]);
    }

    // ---------------------------------------------------------------- Helpers

    /**
     * Queue a posting once: the same (type, natural key) is never queued twice.
     *
     * Kept but not sent while config existing_system.post.{$holdUnless} is off
     * (their system still moves that stock itself), and so is anything that
     * follows a posting that was not sent: a receipt after its dispatch, a
     * reversal after its usage event.
     */
    private function queue(string $type, string $naturalKey, string $path, array $payload, ?OutboundTransaction $dependsOn = null, ?string $holdUnless = null): OutboundTransaction
    {
        $held = match (true) {
            $holdUnless !== null && ! config("existing_system.post.{$holdUnless}", true) => __('Not sent: their system still moves this stock itself (setting :key is off).', ['key' => $holdUnless]),
            $dependsOn?->status === OutboundTransaction::NOT_SENT => __('Not sent, like #:id it follows.', ['id' => $dependsOn->id]),
            default => null,
        };

        return OutboundTransaction::query()->firstOrCreate(
            ['type' => $type, 'natural_key' => $naturalKey],
            [
                'idempotency_key' => (string) Str::uuid(),
                'path' => $path,
                'payload' => $payload,
                'depends_on_id' => $dependsOn?->id,
                'next_attempt_at' => $held === null ? now() : null,
            ] + ($held === null ? [] : ['status' => OutboundTransaction::NOT_SENT, 'last_error' => $held]),
        );
    }

    private function dispatchOf(Transfer $transfer): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', self::TRANSFER_DISPATCH)->where('natural_key', $transfer->id)->first();
    }

    /**
     * One line per product and pack size: packs, what is in them in base units,
     * and which barcodes.
     *
     * @param (callable(string): array)|null $extra more fields per product line
     */
    private function lines(Collection $items, ?callable $extra = null): array
    {
        return $items->groupBy(fn (StockItem $i) => $i->product_id . '|' . $i->pack_id)->map(function (Collection $group) use ($extra) {
            $first = $group->first();

            return [
                'product_id' => $this->productExternalId($first->product_id),
                'pack_id' => $this->packExternalId($first->pack_id),
                'quantity_packs' => $group->count(),
                'quantity_base' => $this->decimal($group->sum(fn (StockItem $i) => $i->remainingQuantity())),
                'item_barcodes' => $group->pluck('code')->sort()->values()->all(),
            ] + ($extra ? $extra($first->product_id) : []);
        })->values()->all();
    }

    /**
     * Lines of QUANTITY-tracked products (no barcodes) on a transfer.
     *
     * @param 'quantity'|'received'|'missing' $which packs sent, counted in, or short
     * @param (callable(string): array)|null  $extra
     */
    private function countedLines(Transfer $transfer, string $which, ?callable $extra = null): array
    {
        return $transfer->transferDetails()->where('is_counted', true)->get()
            ->map(function (TransferDetails $d) use ($which, $extra) {
                $packs = match ($which) {
                    'received' => (int) $d->received_quantity,
                    'missing' => (int) $d->quantity - (int) $d->received_quantity,
                    default => (int) $d->quantity,
                };

                return [
                    'product_id' => $this->productExternalId($d->product_id),
                    'pack_id' => $this->packExternalId($d->pack_id),
                    'quantity_packs' => $packs,
                    'quantity_base' => $this->decimal($packs * $d->netPerPack()),
                    'item_barcodes' => [],
                ] + ($extra ? $extra($d->product_id) : []);
            })
            ->filter(fn (array $line) => $line['quantity_packs'] > 0)
            ->values()->all();
    }

    private function packExternalId(?int $packId): int|string|null
    {
        $id = $packId ? ProductPack::query()->whereKey($packId)->value('external_id') : null;

        return $id !== null && ctype_digit((string) $id) ? (int) $id : $id;
    }

    private function productExternalId(string $productId): int|string|null
    {
        $id = Product::withTrashed()->whereKey($productId)->value('external_id');

        return $id !== null && ctype_digit((string) $id) ? (int) $id : $id;
    }

    /** Customers served since the item was last filled (on arrival, or at its latest refill). */
    private function customersSinceLastFill(StockItem $item): int
    {
        $lastRefill = StockScan::query()->where('stock_item_id', $item->id)->where('action', ScanAction::REFILLED)->max('id');

        return (int) StockScan::query()
            ->where('stock_item_id', $item->id)
            ->where('action', ScanAction::SERVED_CLIENT)
            ->when($lastRefill, fn ($q) => $q->where('id', '>', $lastRefill))
            ->sum('quantity');
    }

    private function numeric(int|string|null $id): int|string|null
    {
        return $id !== null && ctype_digit((string) $id) ? (int) $id : $id;
    }

    private function actor(): int|string|null
    {
        $id = auth()->user()?->external_id;

        return $id !== null && ctype_digit((string) $id) ? (int) $id : $id;
    }

    /** Their API carries quantities as decimal strings (3 dp). */
    private function decimal(float|int|string|null $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 3, '.', '');
    }
}
