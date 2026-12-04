<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ItemStatus;
use App\Models\ServiceLine;
use App\Models\ServiceUsage;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Services\ExistingSystem\Postings;
use App\Support\AccessRoles;
use App\Support\Branches;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * An item used on a client's booked service. Their rules: one event per
 * (service line, item); the product must be configured for the service; the
 * item must be at the service line's branch. The service's configured amount
 * comes off the item and the branch's stock; when several items of the same
 * product are used on one line, the amount is split between them (GAP-25,
 * recommended and pending their confirmation).
 */
class ServiceUsages
{
    public function __construct(private readonly StockTrackingService $tracking) {}

    public function record(ServiceLine $line, StockItem $item): ServiceUsage
    {
        Branches::authorize($item->warehouse_id);

        if (! $line->is_open) {
            throw new RuntimeException(__('Booking :ref is no longer open in the existing system.', ['ref' => $line->booking_number ?? $line->external_id]));
        }
        if ($item->warehouse_id !== $line->warehouse_id) {
            throw new RuntimeException(__(':code is at :where, not at the branch of this booking.', ['code' => $item->code, 'where' => $item->whereabouts() ?: '—']));
        }

        $configured = $line->service?->products()->whereKey($item->product_id)->first();
        if (! $configured || $configured->pivot->invalid_config || (float) $configured->pivot->grams <= 0) {
            throw new RuntimeException(__(':product is not set up for :service. Scan the right product, or ask Head Office to add it to the service.', [
                'product' => $item->product?->name,
                'service' => $line->service?->name ?? __('this service'),
            ]));
        }
        $grams = (float) $configured->pivot->grams;

        if (ServiceUsage::query()->where('service_line_id', $line->id)->where('stock_item_id', $item->id)->exists()) {
            throw new RuntimeException(__('This item has already been scanned for this service.'));
        }

        return DB::transaction(function () use ($line, $item, $grams): ServiceUsage {
            // Counts the client on the item, and opens a sealed item on its first client.
            $scan = $this->tracking->serveClient($item, 1, __('Booking :ref', ['ref' => $line->booking_number ?? $line->external_id]));
            $item->refresh();

            // Items of this product already used on the line share the amount with this one.
            $group = ServiceUsage::query()->posted()->where('service_line_id', $line->id)->where('product_id', $item->product_id)
                ->with('item')->lockForUpdate()->get();
            $size = $group->count() + 1;
            $share = round($grams / $size, 3);

            $given = 0.0;
            foreach ($group as $other) {
                // Only items still in use give some back; a finished item's figures are settled.
                if ($other->item && $other->item->status === ItemStatus::IN_USE) {
                    $this->deduct($other->item, $share - (float) $other->quantity_base);
                    $other->update(['quantity_base' => $share, 'allocation_group_size' => $size]);
                }
                $given += (float) $other->quantity_base;
            }
            $mine = max(0.0, round($grams - $given, 3));

            $this->deduct($item, $mine);

            $usage = ServiceUsage::query()->create([
                'service_line_id' => $line->id,
                'stock_item_id' => $item->id,
                'fill_no' => $item->fillNo(),
                'product_id' => $item->product_id,
                'warehouse_id' => $item->warehouse_id,
                'stock_scan_id' => $scan->id,
                'user_id' => auth()->id(),
                'service_quantity_base' => $grams,
                'quantity_base' => $mine,
                'allocation_group_size' => $size,
                'status' => ServiceUsage::POSTED,
            ]);

            app(Postings::class)->serviceUsed($usage);

            return $usage;
        });
    }

    /**
     * Undo a usage, e.g. the service was cancelled after the items were
     * scanned. Their rules: a reason, branch admin approval, once per event.
     */
    public function reverse(ServiceUsage $usage, string $reason): ServiceUsage
    {
        Branches::authorize($usage->warehouse_id);

        if (AccessRoles::isWorkerOnly(auth()->user())) {
            throw new RuntimeException(__('A branch admin must reverse this – the existing system already has it.'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why the usage is being reversed.'));
        }

        return DB::transaction(function () use ($usage, $reason): ServiceUsage {
            $usage = ServiceUsage::query()->lockForUpdate()->with('item')->findOrFail($usage->id);

            if ($usage->status !== ServiceUsage::POSTED) {
                throw new RuntimeException(__('This usage has already been reversed.'));
            }
            if (! $usage->item || ! in_array($usage->item->status, [ItemStatus::IN_STOCK, ItemStatus::IN_USE], true)) {
                throw new RuntimeException(__(':code is already finished; correct the amount with a stock take instead.', ['code' => $usage->item?->code]));
            }

            // The amount goes back to the item and the branch; the client no longer counts on it.
            $this->deduct($usage->item, -(float) $usage->quantity_base);
            if ($usage->stock_scan_id) {
                StockScan::query()->whereKey($usage->stock_scan_id)->delete();
            }

            $usage->update([
                'status' => ServiceUsage::REVERSED,
                'reversed_by' => auth()->id(),
                'reversed_at' => now(),
                'reversal_reason' => $reason,
                'stock_scan_id' => null,
            ]);

            app(Postings::class)->serviceUsageReversed($usage);

            return $usage;
        });
    }

    /** Take an amount out of an item and its branch's stock (negative: put it back). */
    private function deduct(StockItem $item, float $amount): void
    {
        if (abs($amount) < 0.0005) {
            return;
        }

        $item->update(['used_quantity' => round((float) $item->used_quantity + $amount, 3)]);
        $this->tracking->removeStock($item->product_id, $item->warehouse_id, 0, $amount);
    }
}
