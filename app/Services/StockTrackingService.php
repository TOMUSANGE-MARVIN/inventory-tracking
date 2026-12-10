<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Enums\TransferStatus;
use App\Exceptions\LeftoverAboveTolerance;
use App\Models\ItemDisposal;
use App\Models\ItemRefill;
use App\Models\MissingItem;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\ProductWarehouse;
use App\Models\StockCorrection;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Models\Transfer;
use App\Models\TransferDetails;
use App\Models\TransferRequest;
use App\Models\Warehouse;
use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Item-level stock tracking. Every pack of an INDIVIDUAL-tracked product gets
 * its own label when it arrives; scanning that label moves it between
 * locations, so the system always knows where each one is. QUANTITY-tracked
 * products (single-use consumables) are counted in packs instead.
 *
 * Per-location stock in product_warehouse is kept in step in two measures:
 * qty (units/packs, which the rest of the app uses) and quantity_base (grams,
 * ml or pieces, which the existing system uses).
 */
class StockTrackingService
{
    /** Resolve a scanned product barcode/QR (the manufacturer or catalogue code). */
    public function findProduct(string $code): ?Product
    {
        $code = trim($code);

        // The product's own code, or a manufacturer barcode the existing system lists for it.
        return Product::query()->where('code', $code)->first()
            ?? Product::query()->whereHas('barcodes', fn ($q) => $q->where('barcode', $code))->first();
    }

    /** Resolve a scanned item label. */
    public function findItem(string $code): ?StockItem
    {
        return StockItem::query()->with('product', 'warehouse')->where('code', Str::upper(trim($code)))->first();
    }

    /**
     * New stock arriving at a location, in packs: one labelled item per pack,
     * or for a QUANTITY-tracked product just the count (no labels).
     *
     * @return Collection<int, StockItem> the labelled items (none for a counted product)
     */
    public function receiveArrival(Product $product, int $warehouseId, int $qty, ?string $batch = null, ?string $note = null, ?ProductPack $pack = null, ?int $receiptLineId = null): Collection
    {
        $max = $product->isCounted() ? 100000 : 500;
        if ($qty < 1 || $qty > $max) {
            throw new RuntimeException(__('Enter a quantity between 1 and :max.', ['max' => number_format($max)]));
        }

        if ($pack && $pack->product_id !== $product->id) {
            throw new RuntimeException(__('That pack size belongs to another product.'));
        }

        $pack ??= $product->defaultPack();
        $net = $product->netQuantity($pack);

        return DB::transaction(function () use ($product, $warehouseId, $qty, $batch, $note, $pack, $net, $receiptLineId): Collection {
            $items = collect();

            if ($product->isCounted()) {
                $this->logCounted($product->id, $warehouseId, ScanAction::RECEIVED_STOCK, $qty, $qty * $net, null, $note);
            } else {
                for ($i = 0; $i < $qty; $i++) {
                    $item = StockItem::query()->create([
                        'product_id' => $product->id,
                        'pack_id' => $pack?->id,
                        'goods_receipt_line_id' => $receiptLineId,
                        'initial_quantity' => $net,
                        'warehouse_id' => $warehouseId,
                        'status' => ItemStatus::IN_STOCK,
                        'batch' => $batch,
                    ]);
                    $item->update(['code' => 'SP-' . str_pad((string) $item->id, 6, '0', STR_PAD_LEFT)]);

                    $this->log($item, $warehouseId, ScanAction::RECEIVED_STOCK, null, $note);
                    $items->push($item);
                }
            }

            $this->addStock($product->id, $warehouseId, $qty, $qty * $net);
            Product::query()->whereKey($product->id)->increment('quantity', $qty);

            return $items;
        });
    }

    /** Packs of a counted product available at a location, and their base amount. */
    public function countedAvailable(Product $product, int $warehouseId): array
    {
        $row = $this->stockRow($product->id, $warehouseId)->first(['qty', 'quantity_base']);

        return ['packs' => (int) ($row->qty ?? 0), 'base' => (float) ($row->quantity_base ?? 0)];
    }

    /**
     * Check an item can be added to a dispatch from the given location.
     */
    public function assertDispatchable(StockItem $item, int $fromWarehouseId): void
    {
        if ($item->warehouse_id !== $fromWarehouseId || ! $item->status->canDispatch()) {
            throw new RuntimeException(__(':code is :status at :where, not available at this location.', [
                'code' => $item->code,
                'status' => Str::lower($item->status->label()),
                'where' => $item->whereabouts() ?: '—',
            ]));
        }
    }

    /**
     * @param array<int>         $itemIds           the labelled units scanned for dispatch
     * @param array<string, int> $counted           packs of QUANTITY-tracked products, per product id
     * @param int|null           $transferRequestId their requisition or transfer order this dispatch fulfils
     */
    public function dispatch(int $fromWarehouseId, int $toWarehouseId, array $itemIds, ?string $note = null, array $counted = [], ?int $transferRequestId = null): Transfer
    {
        if ($fromWarehouseId === $toWarehouseId) {
            throw new RuntimeException(__('Source and destination must be different.'));
        }

        $counted = array_filter($counted, fn ($packs) => (int) $packs > 0);

        if ($itemIds === [] && $counted === []) {
            throw new RuntimeException(__('Scan at least one item before dispatching.'));
        }

        return DB::transaction(function () use ($fromWarehouseId, $toWarehouseId, $itemIds, $note, $counted, $transferRequestId): Transfer {
            $request = null;
            if ($transferRequestId !== null) {
                $request = TransferRequest::query()->dispatchableFrom($fromWarehouseId)->lockForUpdate()->find($transferRequestId);
                if (! $request) {
                    throw new RuntimeException(__('That requisition or transfer order can no longer be dispatched. It may already be on another dispatch.'));
                }
                if ($request->to_warehouse_id !== null && $request->to_warehouse_id !== $toWarehouseId) {
                    throw new RuntimeException(__(':ref is for :name, not this destination.', ['ref' => $request->reference, 'name' => $request->toWarehouse?->name]));
                }
            }

            $items = StockItem::query()->with('product')->whereIn('id', array_unique($itemIds))->lockForUpdate()->get();
            $items->each(fn (StockItem $item) => $this->assertDispatchable($item, $fromWarehouseId));

            // Counted lines: whole packs of the default size, taken from what the location holds.
            $countedLines = collect($counted)->map(function ($packs, $productId) use ($fromWarehouseId) {
                $product = Product::query()->findOrFail($productId);
                if (! $product->isCounted()) {
                    throw new RuntimeException(__(':name has a barcode on every unit – scan each one.', ['name' => $product->name]));
                }
                $pack = $product->defaultPack();
                $base = (int) $packs * $product->netQuantity($pack);
                $row = $this->stockRow($product->id, $fromWarehouseId)->lockForUpdate()->first(['qty', 'quantity_base']);
                if ((int) $packs > (int) ($row->qty ?? 0) || $base > (float) ($row->quantity_base ?? 0) + 0.0005) {
                    throw new RuntimeException(__('Only :n of :name at this location.', ['n' => (int) ($row->qty ?? 0), 'name' => $product->name]));
                }

                return ['product' => $product, 'pack' => $pack, 'packs' => (int) $packs, 'base' => $base];
            });

            $transfer = Transfer::query()->create([
                'reference' => 'TRF-' . now()->format('ymd') . '-' . Str::upper(Str::random(4)),
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'item' => $items->pluck('product_id')->unique()->count() + $countedLines->count(),
                'total_qty' => $items->count() + $countedLines->sum('packs'),
                'total_tax' => 0,
                'total_cost' => $items->sum(fn ($i) => $i->product->cost) + $countedLines->sum(fn ($l) => $l['packs'] * $l['product']->cost),
                'total_amount' => $items->sum(fn ($i) => $i->product->price) + $countedLines->sum(fn ($l) => $l['packs'] * $l['product']->price),
                'status' => TransferStatus::IN_TRANSIT,
                'note' => $note,
                'dispatched_by' => auth()->id(),
                'dispatched_at' => now(),
                'transfer_request_id' => $request?->id,
            ]);

            foreach ($items->groupBy('product_id') as $productId => $group) {
                $fromStock = $group->where('status', ItemStatus::IN_STOCK);

                TransferDetails::query()->create([
                    'transfer_id' => $transfer->id,
                    'product_id' => $productId,
                    'warehouse_id' => $toWarehouseId,
                    'quantity' => $group->count(),
                    'quantity_base' => $fromStock->sum(fn (StockItem $i) => $i->remainingQuantity()),
                ]);

                if ($fromStock->isNotEmpty()) {
                    $this->removeStock($productId, $fromWarehouseId, $fromStock->count(), $fromStock->sum(fn (StockItem $i) => $i->remainingQuantity()));
                }
            }

            foreach ($countedLines as $line) {
                TransferDetails::query()->create([
                    'transfer_id' => $transfer->id,
                    'product_id' => $line['product']->id,
                    'warehouse_id' => $toWarehouseId,
                    'quantity' => $line['packs'],
                    'is_counted' => true,
                    'pack_id' => $line['pack']?->id,
                    'quantity_base' => $line['base'],
                ]);
                $this->removeStock($line['product']->id, $fromWarehouseId, $line['packs'], $line['base']);
                $this->logCounted($line['product']->id, $fromWarehouseId, ScanAction::DISPATCHED, $line['packs'], $line['base'], $transfer->id);
            }

            // Empty refillable containers travel too, but they are not stock.
            $emptyIds = $items->reject(fn (StockItem $i) => $i->status === ItemStatus::IN_STOCK)->pluck('id')->all();

            foreach ($items as $item) {
                $transfer->items()->attach($item->id, ['from_stock' => $item->status === ItemStatus::IN_STOCK]);
                $item->update(['status' => ItemStatus::IN_TRANSIT, 'warehouse_id' => null, 'transfer_id' => $transfer->id]);
                $this->log($item, $fromWarehouseId, ScanAction::DISPATCHED, $transfer->id);
            }

            $this->postings()->transferDispatched($transfer, $items, $emptyIds);

            return $transfer;
        });
    }

    /**
     * The destination scans items in. Scanned items are placed at the destination;
     * anything on the transfer that was not scanned is marked missing.
     *
     * Counted lines are received by count; packs not counted in are missing.
     *
     * @param array<int>      $scannedItemIds units scanned in
     * @param array<int, int> $countedPacks   packs counted in, per counted transfer line id (a line left out: none arrived)
     */
    public function receive(Transfer $transfer, array $scannedItemIds, ?string $note = null, array $countedPacks = []): Transfer
    {
        if ($transfer->status !== TransferStatus::IN_TRANSIT) {
            throw new RuntimeException(__('This transfer has already been received.'));
        }

        return DB::transaction(function () use ($transfer, $scannedItemIds, $note, $countedPacks): Transfer {
            $to = $transfer->to_warehouse_id;
            $items = $transfer->items()->lockForUpdate()->get();
            $received = $items->whereIn('id', $scannedItemIds);
            $missing = $items->whereNotIn('id', $scannedItemIds);

            // Empty refillable containers (sent e.g. to Head Office for refilling) arrive still empty.
            $empties = $transfer->items()->wherePivot('from_stock', false)->pluck('stock_items.id')->all();

            foreach ($received as $item) {
                $item->update([
                    'status' => in_array($item->id, $empties, true) ? ItemStatus::FINISHED_REFILL : ItemStatus::IN_STOCK,
                    'warehouse_id' => $to,
                    'transfer_id' => null,
                ]);
                $transfer->items()->updateExistingPivot($item->id, ['received_at' => now()]);
                $this->log($item, $to, ScanAction::RECEIVED_TRANSFER, $transfer->id);
            }

            foreach ($missing as $item) {
                $base = $item->remainingQuantity();
                $item->update(['status' => ItemStatus::MISSING, 'warehouse_id' => null, 'transfer_id' => null]);
                $this->log($item, $to, ScanAction::MARKED_MISSING, $transfer->id);
                $this->openMissingCase($transfer, $item->product_id, $item->pack_id, 1, $base, $item->id, in_array($item->id, $empties, true));
            }

            foreach ($received->whereNotIn('id', $empties)->groupBy('product_id') as $productId => $group) {
                $this->addStock($productId, $to, $group->count(), $group->sum(fn (StockItem $i) => $i->remainingQuantity()));
            }

            $countedShort = false;
            foreach ($transfer->transferDetails()->get() as $detail) {
                if (! $detail->is_counted) {
                    $detail->update(['received_quantity' => $received->where('product_id', $detail->product_id)->count()]);

                    continue;
                }

                $got = max(0, min((int) ($countedPacks[$detail->id] ?? 0), (int) $detail->quantity));
                $short = (int) $detail->quantity - $got;
                $detail->update(['received_quantity' => $got]);

                if ($got > 0) {
                    $this->addStock($detail->product_id, $to, $got, $got * $detail->netPerPack());
                    $this->logCounted($detail->product_id, $to, ScanAction::RECEIVED_TRANSFER, $got, $got * $detail->netPerPack(), $transfer->id);
                }
                if ($short > 0) {
                    $countedShort = true;
                    $this->logCounted($detail->product_id, $to, ScanAction::MARKED_MISSING, $short, $short * $detail->netPerPack(), $transfer->id);
                    $this->openMissingCase($transfer, $detail->product_id, $detail->pack_id, $short, $short * $detail->netPerPack());
                }
            }

            $transfer->update([
                'status' => $missing->isEmpty() && ! $countedShort ? TransferStatus::RECEIVED : TransferStatus::DISCREPANCY,
                'received_by' => auth()->id(),
                'received_at' => now(),
                'note' => trim(($transfer->note ?? '') . "\n" . ($note ?? '')) ?: null,
            ]);

            $this->postings()->transferReceived($transfer, $received, $missing, $empties);

            return $transfer;
        });
    }

    /** Record what happens to an item at the location it is at. */
    public function record(StockItem $item, ScanAction $action, ?string $note = null, ?string $reason = null): StockItem
    {
        [$from, $to] = match ($action) {
            ScanAction::IN_USE => [ItemStatus::IN_STOCK, ItemStatus::IN_USE],
            ScanAction::DISPOSED => [ItemStatus::IN_USE, ItemStatus::DISPOSED],
            ScanAction::RETURNED_FOR_REFILL => [ItemStatus::IN_USE, ItemStatus::FINISHED_REFILL],
            default => throw new RuntimeException(__('This action cannot be recorded here.')),
        };

        if ($action === ScanAction::RETURNED_FOR_REFILL && ! $item->product?->is_refillable) {
            throw new RuntimeException(__(':product is not refillable – mark it finished to dispose of it.', ['product' => $item->product?->name]));
        }

        if ($item->status !== $from || $item->warehouse_id === null) {
            throw new RuntimeException(__(':code is :status (:where) – it must be :required first.', [
                'code' => $item->code,
                'status' => Str::lower($item->status->label()),
                'where' => $item->whereabouts() ?: '—',
                'required' => Str::lower($from->label()),
            ]));
        }

        return DB::transaction(function () use ($item, $action, $to, $note, $reason): StockItem {
            // An opened item still counts as the branch's stock until it is used to completion.
            if ($action === ScanAction::IN_USE) {
                $item->update(['status' => $to]);
                $this->log($item, $item->warehouse_id, $action, null, $note);

                return $item;
            }

            // Finished: services and repacks have already deducted what they took; what is left is
            // written off. More used than the fill held (negative): the over-deduction is written back.
            $fill = $this->fillFigures($item);
            $leftover = $fill['residual'];
            $this->removeStock($item->product_id, $item->warehouse_id, 1, $leftover);
            Product::query()->whereKey($item->product_id)->decrement('quantity');

            $disposal = ItemDisposal::query()->create([
                'stock_item_id' => $item->id,
                'fill_no' => $item->fillNo(),
                'outcome' => $action === ScanAction::DISPOSED ? ItemDisposal::DISPOSED : ItemDisposal::NEEDS_REFILL,
                'warehouse_id' => $item->warehouse_id,
                'initial_quantity' => $item->initial_quantity,
                'service_deductions' => $fill['services'],
                'repacked_out' => $fill['repacked'],
                'residual' => $leftover,
                'above_tolerance' => $fill['percent'] !== null && abs($fill['percent']) > self::residualTolerance(),
                'reason' => $reason,
                'user_id' => auth()->id(),
            ]);

            $item->update(['status' => $to, 'used_quantity' => $item->initial_quantity]);
            $this->log($item, $item->warehouse_id, $action, null, trim(($note ?? '') . ' ' . ($reason ?? '')) ?: null, base: $leftover);
            $this->postings()->itemFinished($item, $action, $disposal);

            return $item;
        });
    }

    /**
     * A client was worked on with this item (one scan per client, or several
     * at once). A sealed item is opened (put into use) on its first client.
     */
    public function serveClient(StockItem $item, int $clients = 1, ?string $note = null): StockScan
    {
        if ($clients < 1 || $clients > 50) {
            throw new RuntimeException(__('Clients must be between 1 and 50.'));
        }

        if ($item->warehouse_id === null || ! in_array($item->status, [ItemStatus::IN_STOCK, ItemStatus::IN_USE], true)) {
            throw new RuntimeException(__(':code is :status (:where) – only items in stock or in use can be used on a client.', [
                'code' => $item->code,
                'status' => Str::lower($item->status->label()),
                'where' => $item->whereabouts() ?: '—',
            ]));
        }

        return DB::transaction(function () use ($item, $clients, $note): StockScan {
            if ($item->status === ItemStatus::IN_STOCK) {
                $this->record($item, ScanAction::IN_USE);
            }

            return $this->log($item, $item->warehouse_id, ScanAction::SERVED_CLIENT, null, $note, $clients);
        });
    }

    /**
     * An item in use is used up: refillable products wait for a refill (same
     * barcode), everything else is disposed of.
     */
    public function finish(StockItem $item, ?string $note = null, ?string $reason = null, bool $leftoverConfirmed = false): StockItem
    {
        // A lot left after services were recorded on it: probably the wrong item, or uses not scanned.
        // Their system holds such a disposal for review, so ask first and keep the reason.
        $fill = $this->fillFigures($item);
        if (! $leftoverConfirmed && $fill['services'] + $fill['repacked'] > 0 && $fill['percent'] > self::residualTolerance()) {
            throw new LeftoverAboveTolerance($fill['residual'], $fill['percent'], __(':code should still have :left (:pct%) in it by what was recorded. Finish it anyway?', [
                'code' => $item->code,
                'left' => \App\Support\Quantity::format($fill['residual'], $item->product?->baseUnit()),
                'pct' => round($fill['percent']),
            ]));
        }

        return $this->record($item, $item->product?->is_refillable ? ScanAction::RETURNED_FOR_REFILL : ScanAction::DISPOSED, $note, $reason);
    }

    /** Residual (as % of the fill) above which a finish is checked; keep in step with their tolerance. */
    public static function residualTolerance(): float
    {
        return (float) config('existing_system.residual_tolerance_percent', 15);
    }

    /**
     * The current fill of an item: what services and repacks took out of it,
     * and what is left (negative: more taken than it held).
     *
     * @return array{services: float, repacked: float, residual: float, percent: ?float}
     */
    public function fillFigures(StockItem $item): array
    {
        // Everything taken out of the item is in used_quantity; repacks are recorded apart, the rest is services.
        $repacked = (float) ItemRefill::query()->where('source_item_id', $item->id)->where('source_fill_no', $item->fillNo())->sum('quantity_base');
        $residual = round((float) $item->initial_quantity - (float) $item->used_quantity, 3);

        return [
            'services' => round((float) $item->used_quantity - $repacked, 3),
            'repacked' => round($repacked, 3),
            'residual' => $residual,
            'percent' => (float) $item->initial_quantity > 0 ? round($residual / (float) $item->initial_quantity * 100, 1) : null,
        ];
    }

    /**
     * An empty refillable item has been refilled where it is: back into stock
     * under the same barcode. Repacked from a bulk item at the same location
     * (which goes down by the amount), or a bought refill. A container may be
     * filled less than full.
     */
    public function refill(StockItem $item, ?string $note = null, string $type = ItemRefill::PURCHASED, ?float $quantity = null, ?StockItem $source = null): StockItem
    {
        if ($item->status !== ItemStatus::FINISHED_REFILL || $item->warehouse_id === null) {
            throw new RuntimeException(__(':code is :status (:where) – only items waiting for a refill can be refilled.', [
                'code' => $item->code,
                'status' => Str::lower($item->status->label()),
                'where' => $item->whereabouts() ?: '—',
            ]));
        }

        $capacity = $item->capacity();
        $quantity = round($quantity ?? $capacity, 3);
        $unit = $item->product?->baseUnit();

        if ($quantity <= 0) {
            throw new RuntimeException(__('Enter how much was filled.'));
        }
        if ($quantity > $capacity + 0.0005) {
            throw new RuntimeException(__(':code holds :max; it cannot take :n.', ['code' => $item->code, 'max' => \App\Support\Quantity::format($capacity, $unit), 'n' => \App\Support\Quantity::format($quantity, $unit)]));
        }
        if (! in_array($type, [ItemRefill::REPACK, ItemRefill::PURCHASED], true)) {
            throw new RuntimeException(__('Say how it was refilled: repacked from bulk, or a bought refill.'));
        }

        if ($type === ItemRefill::REPACK) {
            if (! $source) {
                throw new RuntimeException(__('Scan the bulk item it was refilled from.'));
            }
            if ($source->id === $item->id) {
                throw new RuntimeException(__('A container cannot be refilled from itself.'));
            }
            if ($source->warehouse_id !== $item->warehouse_id || ! in_array($source->status, [ItemStatus::IN_STOCK, ItemStatus::IN_USE], true)) {
                throw new RuntimeException(__(':code must be in stock or in use at :where to refill from it.', ['code' => $source->code, 'where' => $item->warehouse?->name]));
            }
            if ($source->product?->baseUnit() !== $unit) {
                throw new RuntimeException(__(':source is measured in :a, :product in :b.', ['source' => $source->product?->name, 'a' => $source->product?->baseUnit(), 'product' => $item->product?->name, 'b' => $unit]));
            }
            if ($source->remainingQuantity() + 0.0005 < $quantity) {
                throw new RuntimeException(__(':code has only :left left.', ['code' => $source->code, 'left' => \App\Support\Quantity::format($source->remainingQuantity(), $unit)]));
            }
        }

        return DB::transaction(function () use ($item, $note, $type, $quantity, $source): StockItem {
            if ($source) {
                // The bulk item is opened if sealed, and gives up what went into the container.
                if ($source->status === ItemStatus::IN_STOCK) {
                    $this->record($source, ScanAction::IN_USE);
                }
                $source->update(['used_quantity' => round((float) $source->used_quantity + $quantity, 3)]);
                $this->removeStock($source->product_id, $source->warehouse_id, 0, $quantity);
                $this->log($source, $source->warehouse_id, ScanAction::REPACKED, null, __('Into :code', ['code' => $item->code]), base: $quantity);
            }

            // A new fill, nothing used of it yet.
            $item->update(['status' => ItemStatus::IN_STOCK, 'refill_count' => $item->refill_count + 1, 'initial_quantity' => $quantity, 'used_quantity' => 0]);
            $this->addStock($item->product_id, $item->warehouse_id, 1, $quantity);
            Product::query()->whereKey($item->product_id)->increment('quantity');
            $this->log($item, $item->warehouse_id, ScanAction::REFILLED, null, $note, base: $quantity);

            $refill = ItemRefill::query()->create([
                'stock_item_id' => $item->id,
                'refill_no' => $item->refill_count,
                'type' => $type,
                'quantity_base' => $quantity,
                'source_item_id' => $source?->id,
                'source_product_id' => $source?->product_id,
                'source_fill_no' => $source?->fillNo(),
                'warehouse_id' => $item->warehouse_id,
                'user_id' => auth()->id(),
                'note' => $note,
            ]);
            $this->postings()->itemRefilled($item, $refill);

            return $item;
        });
    }

    /** Undo a client-served scan made by the same person in the last 15 minutes (a double scan). */
    public function undoServe(StockScan $scan): void
    {
        if ($scan->action !== ScanAction::SERVED_CLIENT || $scan->user_id !== auth()->id() || $scan->created_at->lt(now()->subMinutes(15))) {
            throw new RuntimeException(__('Only your own client scans from the last 15 minutes can be undone.'));
        }
        if (\App\Models\ServiceUsage::query()->where('stock_scan_id', $scan->id)->exists()) {
            throw new RuntimeException(__('This scan was for a booking and has been sent to the existing system. A branch admin can reverse it under Recent scans.'));
        }

        $scan->delete();
    }

    // ---------------------------------------------------------- Corrections

    /**
     * Why a delivery entry cannot be undone, or null if it can: every unit must
     * still be exactly as it was received (only the arrival scan, in stock, at the
     * same place).
     */
    public function undoBlocker(Collection $items): ?string
    {
        if ($items->isEmpty()) {
            return __('Nothing to undo.');
        }

        $scans = StockScan::query()->whereIn('stock_item_id', $items->pluck('id'))->get()->groupBy('stock_item_id');

        foreach ($items as $item) {
            $own = $scans->get($item->id, collect());
            $arrival = $own->firstWhere('action', ScanAction::RECEIVED_STOCK);

            if ($own->count() !== 1 || ! $arrival || $item->status !== ItemStatus::IN_STOCK
                || $item->warehouse_id !== $arrival->warehouse_id) {
                return __(':code has already been moved or opened, so this delivery can no longer be undone.', ['code' => $item->code]);
            }
        }

        return null;
    }

    /** Units of a delivery entry: the one unit, or the units given. */
    public function deliveryItems(StockItem|Collection $target): Collection
    {
        $ids = $target instanceof StockItem ? [$target->id] : $target->pluck('id')->all();

        return StockItem::query()->with('product:id,name')->whereIn('id', $ids)->get();
    }

    /**
     * Remove a delivery entered by mistake (wrong product or quantity). Allowed
     * only while its units are untouched. The removal is logged with the reason.
     */
    public function undoDelivery(StockItem|Collection $target, string $reason): StockCorrection
    {
        if (trim($reason) === '') {
            throw new RuntimeException(__('Say why this delivery is being undone.'));
        }

        return DB::transaction(function () use ($target, $reason): StockCorrection {
            $items = $this->deliveryItems($target);

            if ($items->pluck('warehouse_id')->unique()->count() > 1) {
                throw new RuntimeException(__('These units are at different locations.'));
            }

            if ($blocker = $this->undoBlocker($items)) {
                throw new RuntimeException($blocker);
            }

            $warehouseId = (int) $items->first()->warehouse_id;
            $byProduct = $items->groupBy('product_id');

            foreach ($byProduct as $productId => $group) {
                $this->removeStock($productId, $warehouseId, $group->count(), $group->sum(fn (StockItem $i) => (float) $i->initial_quantity));
                Product::query()->whereKey($productId)->decrement('quantity', $group->count());
            }

            $details = [
                'units' => $items->pluck('code')->all(),
                'products' => $byProduct->map(fn ($g) => ['name' => $g->first()->product?->name, 'qty' => $g->count()])->values()->all(),
            ];

            StockScan::query()->whereIn('stock_item_id', $items->pluck('id'))->delete();
            StockItem::query()->whereIn('id', $items->pluck('id'))->delete();

            return StockCorrection::query()->create([
                'type' => StockCorrection::UNDO_DELIVERY,
                'user_id' => auth()->id(),
                'warehouse_id' => $warehouseId,
                'reference' => $items->first()->code,
                'reason' => trim($reason),
                'details' => $details,
            ]);
        });
    }

    /**
     * Cancel a dispatch that has not been received (wrong branch, wrong items):
     * everything goes back to where it was sent from, as it was.
     */
    public function cancelTransfer(Transfer $transfer, string $reason): Transfer
    {
        if (trim($reason) === '') {
            throw new RuntimeException(__('Say why this dispatch is being cancelled.'));
        }

        return DB::transaction(function () use ($transfer, $reason): Transfer {
            $transfer = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($transfer->status !== TransferStatus::IN_TRANSIT) {
                throw new RuntimeException(__('Only a dispatch that is still on its way can be cancelled.'));
            }

            $from = (int) $transfer->from_warehouse_id;
            $items = $transfer->items()->get();

            foreach ($items as $item) {
                $fromStock = (bool) $item->pivot->from_stock;
                $item->update([
                    'status' => $fromStock ? ItemStatus::IN_STOCK : ItemStatus::FINISHED_REFILL,
                    'warehouse_id' => $from,
                    'transfer_id' => null,
                ]);
                $this->log($item, $from, ScanAction::DISPATCH_CANCELLED, $transfer->id, trim($reason));
            }

            foreach ($items->filter(fn ($i) => (bool) $i->pivot->from_stock)->groupBy('product_id') as $productId => $group) {
                $this->addStock($productId, $from, $group->count(), $group->sum(fn (StockItem $i) => $i->remainingQuantity()));
            }

            foreach ($transfer->transferDetails()->where('is_counted', true)->get() as $detail) {
                $this->addStock($detail->product_id, $from, (int) $detail->quantity, (float) $detail->quantity_base);
                $this->logCounted($detail->product_id, $from, ScanAction::DISPATCH_CANCELLED, (int) $detail->quantity, (float) $detail->quantity_base, $transfer->id, trim($reason));
            }

            $transfer->update([
                'status' => TransferStatus::CANCELLED,
                'note' => trim(($transfer->note ?? '') . "\n" . __('Cancelled: :reason', ['reason' => trim($reason)])),
            ]);

            StockCorrection::query()->create([
                'type' => StockCorrection::CANCEL_TRANSFER,
                'user_id' => auth()->id(),
                'warehouse_id' => $from,
                'reference' => $transfer->reference,
                'reason' => trim($reason),
                'details' => ['to' => $transfer->toWarehouse?->name, 'units' => $items->pluck('code')->all()],
            ]);

            $this->postings()->transferCancelled($transfer, trim($reason));

            return $transfer;
        });
    }

    /** A case for Head Office to decide: written off, or found at a location (see MissingItems). */
    private function openMissingCase(Transfer $transfer, string $productId, ?int $packId, int $packs, float $base, ?int $itemId = null, bool $empty = false): void
    {
        MissingItem::query()->create([
            'transfer_id' => $transfer->id,
            'product_id' => $productId,
            'stock_item_id' => $itemId,
            'pack_id' => $packId,
            'packs' => $packs,
            'quantity_base' => $base,
            'empty_container' => $empty,
            'from_warehouse_id' => $transfer->from_warehouse_id,
            'to_warehouse_id' => $transfer->to_warehouse_id,
            'status' => MissingItem::OPEN,
        ]);
    }

    /** Postings to the existing system (see App\Services\ExistingSystem\Postings). */
    private function postings(): Postings
    {
        return app(Postings::class);
    }

    public function headOffice(): ?Warehouse
    {
        // The location the existing system marks as Head Office; before it is synced, the first location.
        return Warehouse::query()->orderByDesc('is_head_office')->orderBy('id')->first();
    }

    private function stockRow(string $productId, int $warehouseId): Builder
    {
        return ProductWarehouse::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId);
    }

    /** @internal also used by MissingItems */
    public function addStock(string $productId, int $warehouseId, int $qty, float $base): void
    {
        // ProductWarehouse is a Pivot (no usable key on new instances), so update by query.
        $updated = $this->stockRow($productId, $warehouseId)->incrementEach(['qty' => $qty, 'quantity_base' => $base]);

        if ($updated === 0) {
            $product = Product::query()->find($productId, ['price', 'cost']);

            ProductWarehouse::query()->create([
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'qty' => $qty,
                'quantity_base' => $base,
                'price' => $product->price ?? 0,
                'cost' => $product->cost ?? 0,
            ]);
        }

        StockAlerts::touch($productId, $warehouseId);
    }

    /** @internal also used by ServiceUsages */
    public function removeStock(string $productId, int $warehouseId, int $qty, float $base): void
    {
        $this->stockRow($productId, $warehouseId)->decrementEach(['qty' => $qty, 'quantity_base' => $base]);
        StockAlerts::touch($productId, $warehouseId);
    }

    /** A movement of a counted (QUANTITY-tracked) product: no item, just how many packs and how much. */
    public function logCounted(string $productId, int $warehouseId, ScanAction $action, int $packs, float $base, ?string $transferId = null, ?string $note = null): StockScan
    {
        return StockScan::query()->create([
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'transfer_id' => $transferId,
            'action' => $action,
            'quantity' => $packs,
            'quantity_base' => $base,
            'user_id' => auth()->id(),
            'station' => auth()->user()?->station,
            'note' => $note,
        ]);
    }

    public function log(StockItem $item, int $warehouseId, ScanAction $action, ?string $transferId = null, ?string $note = null, int $quantity = 1, ?float $base = null): StockScan
    {
        return StockScan::query()->create([
            'product_id' => $item->product_id,
            'stock_item_id' => $item->id,
            'warehouse_id' => $warehouseId,
            'transfer_id' => $transferId,
            'action' => $action,
            'quantity' => $quantity,
            // Client scans move nothing; every other record moves the item with what is in it.
            'quantity_base' => $base ?? ($action === ScanAction::SERVED_CLIENT ? null : $item->remainingQuantity()),
            'code' => $item->code,
            'user_id' => auth()->id(),
            'station' => auth()->user()?->station,
            'note' => $note,
        ]);
    }
}
