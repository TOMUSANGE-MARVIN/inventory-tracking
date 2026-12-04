<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Models\MissingItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\ExistingSystem\Postings;
use App\Support\Branches;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Head Office decides what happened to each thing that did not arrive on a
 * transfer: written off (a loss: it leaves stock for good), or found at a
 * location (back into that location's stock). Either way the decision is
 * posted to the existing system.
 */
class MissingItems
{
    public function __construct(private readonly StockTrackingService $tracking) {}

    /** Only Head Office decides (their rule: Head Office approval, by an approval role). */
    public static function canDecide(): bool
    {
        return Branches::isSuperAdmin();
    }

    public function writeOff(MissingItem $case, string $reason): MissingItem
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why it is being written off.'));
        }

        return $this->decide($case, function (MissingItem $case) use ($reason): void {
            $where = $case->to_warehouse_id ?? $case->from_warehouse_id;

            if ($case->item) {
                $case->item->update(['status' => ItemStatus::WRITTEN_OFF]);
                $this->tracking->log($case->item, $where, ScanAction::WRITTEN_OFF, $case->transfer_id, $reason, base: (float) $case->quantity_base);
            } else {
                $this->tracking->logCounted($case->product_id, $where, ScanAction::WRITTEN_OFF, $case->packs, (float) $case->quantity_base, $case->transfer_id, $reason);
            }

            // It left the location it was sent from at dispatch; now it leaves the books too.
            // An empty container was not stock to begin with.
            if (! $case->empty_container) {
                Product::query()->whereKey($case->product_id)->decrement('quantity', $case->packs);
            }

            $case->fill(['status' => MissingItem::WRITTEN_OFF, 'reason' => $reason]);
        });
    }

    public function found(MissingItem $case, int $warehouseId, ?string $note = null): MissingItem
    {
        $warehouse = Warehouse::query()->find($warehouseId) ?? throw new RuntimeException(__('Pick the location where it was found.'));
        $note = trim((string) $note) ?: null;

        return $this->decide($case, function (MissingItem $case) use ($warehouse, $note): void {
            if ($case->item) {
                $case->item->update([
                    'status' => $case->empty_container ? ItemStatus::FINISHED_REFILL : ItemStatus::IN_STOCK,
                    'warehouse_id' => $warehouse->id,
                    'transfer_id' => null,
                ]);
                $this->tracking->log($case->item, $warehouse->id, ScanAction::FOUND, $case->transfer_id, $note, base: (float) $case->quantity_base);
            } else {
                $this->tracking->logCounted($case->product_id, $warehouse->id, ScanAction::FOUND, $case->packs, (float) $case->quantity_base, $case->transfer_id, $note);
            }

            if (! $case->empty_container) {
                $this->tracking->addStock($case->product_id, $warehouse->id, $case->packs, (float) $case->quantity_base);
            }

            $case->fill(['status' => MissingItem::RECOVERED, 'found_warehouse_id' => $warehouse->id, 'reason' => $note]);
        });
    }

    private function decide(MissingItem $case, callable $apply): MissingItem
    {
        if (! self::canDecide()) {
            throw new RuntimeException(__('Only Head Office (a super admin) can decide what happened to a missing item.'));
        }

        return DB::transaction(function () use ($case, $apply): MissingItem {
            $case = MissingItem::query()->lockForUpdate()->with('item')->findOrFail($case->id);

            if ($case->status !== MissingItem::OPEN) {
                throw new RuntimeException(__('This has already been decided.'));
            }
            if ($case->item && $case->item->status !== ItemStatus::MISSING) {
                throw new RuntimeException(__(':code is no longer missing.', ['code' => $case->item->code]));
            }

            $apply($case);
            $case->fill(['decided_by' => auth()->id(), 'decided_at' => now()])->save();

            app(Postings::class)->missingConfirmed($case);

            return $case;
        });
    }
}
