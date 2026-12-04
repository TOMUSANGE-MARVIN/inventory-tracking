<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Models\ExternalStockLevel;
use App\Models\MissingItem;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockItem;
use App\Models\StockTake;
use App\Models\StockTakeItem;
use App\Models\StockTakeLine;
use App\Services\ExistingSystem\Postings;
use App\Services\ExistingSystem\ReferenceSync;
use App\Support\Branches;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stock takes: count a location, set the count against the existing system's
 * official levels, and – approved by Head Office, not by the counter – make
 * the module match what was counted and post the differences. Never silent:
 * every difference carries a reason.
 */
class StockTakes
{
    public function __construct(
        private readonly StockTrackingService $tracking,
        private readonly MissingItems $missing,
    ) {}

    /** Head Office approves (their rule), and never their own count. */
    public static function canApprove(StockTake $take): bool
    {
        return Branches::isSuperAdmin() && auth()->id() !== $take->counted_by;
    }

    public function start(int $warehouseId): StockTake
    {
        Branches::authorize($warehouseId);

        if (StockTake::query()->where('warehouse_id', $warehouseId)->whereIn('status', [StockTake::COUNTING, StockTake::SUBMITTED])->exists()) {
            throw new RuntimeException(__('A stock take is already open here. Finish or cancel it first.'));
        }

        // The official levels to count against, as fresh as can be (the last copy if their system is out of reach).
        app(ReferenceSync::class)->sync('stock-levels');

        return StockTake::query()->create([
            'reference' => 'ST-' . now()->format('ymd') . '-' . Str::upper(Str::random(4)),
            'warehouse_id' => $warehouseId,
            'status' => StockTake::COUNTING,
            'counted_by' => auth()->id(),
            'started_at' => now(),
        ]);
    }

    /** A labelled unit found at the location. One from elsewhere (or missing) moves here on approval. */
    public function scan(StockTake $take, StockItem $item): StockTakeItem
    {
        $this->expectCounting($take);

        if ($item->status === ItemStatus::IN_TRANSIT) {
            throw new RuntimeException(__(':code is on a transfer – receive it first.', ['code' => $item->code]));
        }
        if (! in_array($item->status, [ItemStatus::IN_STOCK, ItemStatus::IN_USE, ItemStatus::MISSING], true)) {
            throw new RuntimeException(__(':code is :status – not stock, so it is not counted.', ['code' => $item->code, 'status' => Str::lower($item->status->label())]));
        }
        if ($take->scanned()->where('stock_item_id', $item->id)->exists()) {
            throw new RuntimeException(__(':code is already counted.', ['code' => $item->code]));
        }

        return $take->scanned()->create(['stock_item_id' => $item->id, 'remaining_base' => $item->remainingQuantity()]);
    }

    public function unscan(StockTake $take, int $itemId): void
    {
        $this->expectCounting($take);
        $take->scanned()->where('stock_item_id', $itemId)->delete();
    }

    /** Packs of a counted (QUANTITY-tracked) product found at the location. */
    public function count(StockTake $take, Product $product, int $packs): void
    {
        $this->expectCounting($take);

        if (! $product->isCounted()) {
            throw new RuntimeException(__(':name is labelled: scan each unit instead.', ['name' => $product->name]));
        }
        if ($packs < 0) {
            throw new RuntimeException(__('Packs cannot be negative.'));
        }

        StockTakeLine::query()->updateOrCreate(['stock_take_id' => $take->id, 'product_id' => $product->id], ['counted_packs' => $packs]);
    }

    /**
     * Every product at the location: official level, what the module has,
     * what was counted, and the difference. Labelled units expected here but
     * not scanned are listed too.
     *
     * @return array{lines: Collection, unscanned: Collection}
     */
    public function summary(StockTake $take): array
    {
        $wh = $take->warehouse_id;
        $official = ExternalStockLevel::query()->where('warehouse_id', $wh)->get()->keyBy('product_id');
        $module = ProductWarehouse::query()->where('warehouse_id', $wh)->get(['product_id', 'qty', 'quantity_base'])->keyBy('product_id');
        $scanned = $take->scanned()->with('item:id,product_id,code,warehouse_id,status')->get();
        $entered = $take->lines()->get()->keyBy('product_id');

        $productIds = $official->keys()
            ->merge($module->filter(fn ($r) => (int) $r->qty !== 0 || (float) $r->quantity_base != 0)->keys())
            ->merge($scanned->pluck('item.product_id'))
            ->merge($entered->keys())
            ->unique()->values();
        $products = Product::withTrashed()->with('packs')->whereIn('id', $productIds)->get()->keyBy('id');

        $lines = $productIds->map(function (string $pid) use ($products, $official, $module, $scanned, $entered) {
            $product = $products->get($pid);
            $counted = $product?->isCounted()
                ? ($entered->get($pid)?->counted_packs ?? 0) * $product->netQuantity()
                : (float) $scanned->where('item.product_id', $pid)->sum('remaining_base');
            $expected = $official->get($pid)?->quantity;

            return [
                'product' => $product,
                'product_id' => $pid,
                'counted_item' => $product?->isCounted() ?? false,
                'units' => $product?->isCounted() ? ($entered->get($pid)?->counted_packs ?? 0) : $scanned->where('item.product_id', $pid)->count(),
                'expected_base' => $expected === null ? null : (float) $expected,
                'expected_version' => $official->get($pid)?->version,
                'module_base' => (float) ($module->get($pid)?->quantity_base ?? 0),
                'counted_base' => round($counted, 3),
                'delta_base' => round($counted - (float) ($expected ?? $module->get($pid)?->quantity_base ?? 0), 3),
                'reason' => $entered->get($pid)?->reason,
            ];
        })->sortBy(fn ($l) => $l['product']?->name)->values();

        $unscanned = StockItem::query()->with('product:id,name')
            ->where('warehouse_id', $wh)->whereIn('status', ItemStatus::countsAsStock())
            ->whereNotIn('id', $scanned->pluck('stock_item_id'))
            ->orderBy('code')->get();

        return ['lines' => $lines, 'unscanned' => $unscanned];
    }

    /** @param array<string, string> $reasons per product id, for every line with a difference */
    public function submit(StockTake $take, array $reasons): StockTake
    {
        $this->expectCounting($take);
        Branches::authorize($take->warehouse_id);

        $lines = $this->summary($take)['lines'];
        $missingReason = $lines->first(fn ($l) => abs($l['delta_base']) >= 0.0005 && trim((string) ($reasons[$l['product_id']] ?? '')) === '');
        if ($missingReason) {
            throw new RuntimeException(__('Give a reason for the difference on :name.', ['name' => $missingReason['product']?->name]));
        }

        return DB::transaction(function () use ($take, $lines, $reasons): StockTake {
            foreach ($lines as $l) {
                StockTakeLine::query()->updateOrCreate(['stock_take_id' => $take->id, 'product_id' => $l['product_id']], [
                    'expected_base' => $l['expected_base'],
                    'expected_version' => $l['expected_version'] === null ? null : (string) $l['expected_version'],
                    'module_base' => $l['module_base'],
                    'counted_packs' => $l['counted_item'] ? $l['units'] : null,
                    'counted_base' => $l['counted_base'],
                    'delta_base' => $l['delta_base'],
                    'reason' => abs($l['delta_base']) >= 0.0005 ? trim((string) $reasons[$l['product_id']]) : null,
                ]);
            }
            $take->update(['status' => StockTake::SUBMITTED, 'submitted_at' => now()]);

            return $take;
        });
    }

    /**
     * Head Office approves: the module is made to match the count, and the
     * differences against the official levels are posted.
     */
    public function approve(StockTake $take): StockTake
    {
        $this->expectApprover($take, StockTake::SUBMITTED);

        return DB::transaction(function () use ($take): StockTake {
            $wh = $take->warehouse_id;
            $note = __('Stock take :ref', ['ref' => $take->reference]);
            $scanned = $take->scanned()->with('item.product')->get();

            // Expected here, not found: written off.
            $notFound = StockItem::query()->where('warehouse_id', $wh)->whereIn('status', ItemStatus::countsAsStock())
                ->whereNotIn('id', $scanned->pluck('stock_item_id'))->get();
            foreach ($notFound as $item) {
                $left = $item->remainingQuantity();
                $item->update(['status' => ItemStatus::WRITTEN_OFF]);
                $this->tracking->removeStock($item->product_id, $wh, 1, $left);
                Product::query()->whereKey($item->product_id)->decrement('quantity');
                $this->tracking->log($item, $wh, ScanAction::WRITTEN_OFF, null, __(':note: not found', ['note' => $note]), base: $left);
            }

            // Found here, recorded elsewhere or missing: moved here.
            foreach ($scanned as $found) {
                $item = $found->item;
                if ($item->status === ItemStatus::MISSING) {
                    $case = MissingItem::query()->open()->where('stock_item_id', $item->id)->first();
                    if ($case) {
                        $this->missing->found($case, $wh, __(':note: found here', ['note' => $note]));

                        continue;
                    }
                    $item->update(['status' => (float) $item->used_quantity > 0 ? ItemStatus::IN_USE : ItemStatus::IN_STOCK, 'warehouse_id' => $wh, 'transfer_id' => null]);
                    $this->tracking->addStock($item->product_id, $wh, 1, $item->remainingQuantity());
                    $this->tracking->log($item, $wh, ScanAction::FOUND, null, __(':note: found here', ['note' => $note]));
                } elseif ($item->warehouse_id !== $wh) {
                    $from = $item->warehouse_id;
                    $this->tracking->removeStock($item->product_id, $from, 1, $item->remainingQuantity());
                    $this->tracking->addStock($item->product_id, $wh, 1, $item->remainingQuantity());
                    $item->update(['warehouse_id' => $wh]);
                    $this->tracking->log($item, $wh, ScanAction::FOUND, null, __(':note: found here, was recorded at another location', ['note' => $note]));
                }
            }

            // Each product's stock here is now set to what was counted.
            foreach ($take->lines()->with('product.packs')->get() as $line) {
                $row = ProductWarehouse::query()->where('product_id', $line->product_id)->where('warehouse_id', $wh)->first(['qty', 'quantity_base']);
                $packs = $line->product->isCounted()
                    ? (int) $line->counted_packs
                    : StockItem::query()->where('product_id', $line->product_id)->where('warehouse_id', $wh)->whereIn('status', ItemStatus::countsAsStock())->count();
                $dPacks = $packs - (int) ($row->qty ?? 0);
                $dBase = round((float) $line->counted_base - (float) ($row->quantity_base ?? 0), 3);

                if ($dPacks === 0 && abs($dBase) < 0.0005) {
                    continue;
                }

                $this->tracking->addStock($line->product_id, $wh, $dPacks, $dBase);
                if ($line->product->isCounted()) {
                    Product::query()->whereKey($line->product_id)->increment('quantity', $dPacks);
                }
                $this->tracking->logCounted($line->product_id, $wh, ScanAction::STOCK_TAKE, $dPacks, $dBase, null, trim($note . ': ' . ($line->reason ?? '')));
            }

            $take->update(['status' => StockTake::APPROVED, 'approved_by' => auth()->id(), 'approved_at' => now()]);
            app(Postings::class)->stockAdjusted($take);

            return $take;
        });
    }

    public function reject(StockTake $take, string $note): StockTake
    {
        $this->expectApprover($take, StockTake::SUBMITTED);
        if (trim($note) === '') {
            throw new RuntimeException(__('Say why, so the count can be done again properly.'));
        }

        $take->update(['status' => StockTake::REJECTED, 'approved_by' => auth()->id(), 'approved_at' => now(), 'decision_note' => trim($note)]);

        return $take;
    }

    public function cancel(StockTake $take): StockTake
    {
        $this->expectCounting($take);
        $take->update(['status' => StockTake::CANCELLED]);

        return $take;
    }

    private function expectCounting(StockTake $take): void
    {
        Branches::authorize($take->warehouse_id);
        if ($take->status !== StockTake::COUNTING) {
            throw new RuntimeException(__(':ref is :status.', ['ref' => $take->reference, 'status' => Str::lower($take->statusLabel())]));
        }
    }

    private function expectApprover(StockTake $take, string $status): void
    {
        if ($take->status !== $status) {
            throw new RuntimeException(__(':ref is :status.', ['ref' => $take->reference, 'status' => Str::lower($take->statusLabel())]));
        }
        if (! self::canApprove($take)) {
            throw new RuntimeException(Branches::isSuperAdmin()
                ? __('Someone else at Head Office must approve your own count.')
                : __('Only Head Office (a super admin) approves stock takes.'));
        }
    }
}
