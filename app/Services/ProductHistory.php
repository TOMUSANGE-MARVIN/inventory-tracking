<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScanAction;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Support\Branches;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything that happened to one product's units in a period: which units
 * had records, and each unit's records (arrived, dispatched, received, used…).
 * Branch admins only see records made at their branches.
 */
class ProductHistory
{
    public function __construct(
        private string $productId,
        private Carbon $from,
        private Carbon $to,
    ) {
        $this->from = $from->copy()->startOfDay();
        $this->to = $to->copy()->endOfDay();
    }

    /** Scans of this product in the period, at the user's locations. */
    private function productScans(): Builder
    {
        return Branches::scope(StockScan::query())
            ->where('product_id', $this->productId)
            ->whereBetween('created_at', [$this->from, $this->to]);
    }

    /** Units with any record in the period, newest activity first. */
    public function units(int $perPage = 15): LengthAwarePaginator
    {
        $lastActivity = $this->productScans()
            ->selectRaw('stock_item_id, MAX(created_at) as last_at')
            ->groupBy('stock_item_id');

        return StockItem::query()
            ->joinSub($lastActivity, 'activity', 'activity.stock_item_id', '=', 'stock_items.id')
            ->select('stock_items.*', 'activity.last_at')
            ->with('warehouse:id,name', 'transfer:id,reference,to_warehouse_id', 'transfer.toWarehouse:id,name')
            ->orderByDesc('activity.last_at')
            ->orderByDesc('stock_items.id')
            ->paginate($perPage, pageName: 'units');
    }

    /**
     * Records for each unit on the page: what happened to it in the period
     * (customer scans grouped per day) and its customers over its life.
     *
     * @param iterable<StockItem> $items
     *
     * @return Collection<int, array>
     */
    public function details(iterable $items): Collection
    {
        $items = collect($items);
        $scans = StockScan::query()
            ->with('product:id,name', 'warehouse:id,name', 'user:id,name', 'transfer:id,reference,from_warehouse_id,to_warehouse_id', 'transfer.toWarehouse:id,name', 'transfer.fromWarehouse:id,name')
            ->whereIn('stock_item_id', $items->pluck('id'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('stock_item_id');

        return $items->mapWithKeys(function (StockItem $item) use ($scans) {
            $all = $scans->get($item->id, collect());
            $inPeriod = $all->filter(fn (StockScan $s) => $s->created_at->between($this->from, $this->to));
            $served = $all->where('action', ScanAction::SERVED_CLIENT);

            return [$item->id => [
                'clients_all' => (int) $served->sum('quantity'),
                'clients' => (int) $inPeriod->where('action', ScanAction::SERVED_CLIENT)->sum('quantity'),
                'arrived_at' => $all->firstWhere('action', ScanAction::RECEIVED_STOCK)?->created_at,
                'events' => $this->events($inPeriod->where('action', '!=', ScanAction::SERVED_CLIENT))
                    ->merge($this->usageEvents($inPeriod->where('action', ScanAction::SERVED_CLIENT)))
                    ->sortByDesc('when')->values(),
                'hidden_events' => $all->count() - $inPeriod->count(),
            ]];
        });
    }

    /** One row per thing that happened (scans at the same minute, place and person merged). */
    private function events(Collection $scans): Collection
    {
        return $scans
            ->groupBy(fn (StockScan $s) => implode('|', [
                $s->action->value, $s->warehouse_id, $s->transfer_id, $s->user_id, $s->created_at->format('Y-m-d H:i'),
            ]))
            ->map(function (Collection $group) {
                /** @var StockScan $first */
                $first = $group->first();
                $mine = $group->where('product_id', $this->productId);

                return [
                    'when' => $first->created_at,
                    'action' => $first->action,
                    'location' => $first->warehouse?->name,
                    'route' => match ($first->action) {
                        ScanAction::DISPATCHED => $first->transfer?->toWarehouse?->name,
                        ScanAction::RECEIVED_TRANSFER, ScanAction::MARKED_MISSING => $first->transfer?->fromWarehouse?->name,
                        default => null,
                    },
                    'transfer' => $first->transfer?->reference,
                    'by' => $first->user?->name,
                    'units' => $group->count(),
                    'mine' => $mine->count(),
                    'codes' => $mine->pluck('code')->all(),
                    'note' => $group->pluck('note')->filter()->unique()->join('; '),
                ];
            })
            ->sortByDesc('when')
            ->values();
    }

    /** Client scans, one row per branch per day. */
    private function usageEvents(Collection $served): Collection
    {
        return $served
            ->groupBy(fn (StockScan $s) => $s->created_at->toDateString() . '|' . $s->warehouse_id)
            ->map(function (Collection $group) {
                $mine = $group->where('product_id', $this->productId);

                return [
                    'when' => $group->max('created_at'),
                    'action' => ScanAction::SERVED_CLIENT,
                    'location' => $group->first()->warehouse?->name,
                    'route' => null,
                    'transfer' => null,
                    'by' => $group->map(fn ($s) => $s->user?->name . ($s->station ? " ({$s->station})" : ''))->filter()->unique()->join(', '),
                    'units' => $group->pluck('stock_item_id')->unique()->count(),
                    'clients' => (int) $group->sum('quantity'),
                    'mine' => (int) $mine->sum('quantity'),
                    'codes' => $mine->pluck('code')->unique()->values()->all(),
                    'note' => '',
                ];
            })
            ->values();
    }

    /** Headline counts of this product's units in the period. */
    public function summary(): array
    {
        $counts = $this->productScans()
            ->selectRaw('action, COUNT(*) as n')
            ->groupBy('action')
            ->pluck('n', 'action');

        $count = fn (ScanAction ...$actions) => (int) collect($actions)->sum(fn ($a) => $counts[$a->value] ?? 0);

        return [
            'arrived' => $count(ScanAction::RECEIVED_STOCK),
            'dispatched' => $count(ScanAction::DISPATCHED),
            'delivered' => $count(ScanAction::RECEIVED_TRANSFER),
            'missing' => $count(ScanAction::MARKED_MISSING),
            'opened' => $count(ScanAction::IN_USE),
            'finished' => $count(ScanAction::DISPOSED, ScanAction::RETURNED_FOR_REFILL),
            'clients' => (int) $this->productScans()->where('action', ScanAction::SERVED_CLIENT)->sum('quantity'),
        ];
    }
}
