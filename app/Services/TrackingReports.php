<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Enums\TransferStatus;
use App\Models\MissingItem;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Models\Transfer;
use App\Models\Warehouse;
use App\Support\Branches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Figures for the stock-tracking reports. The screen and the Excel/PDF
 * downloads both read from here, and everything is limited to the signed-in
 * user's branches (see Branches).
 */
class TrackingReports
{
    /** Every report, by its tab; the order is the order of the tabs. */
    public const TITLES = [
        'losses' => 'Losses',
        'transfers' => 'Transfers',
        'usage' => 'Usage',
        'compare' => 'Branch comparison',
        'value' => 'Stock value',
        'movements' => 'Movements',
        'corrections' => 'Corrections',
        'emergency' => 'Emergency purchases',
        'requests' => 'Client requests',
        'alerts' => 'Low stock',
        'stocktakes' => 'Stock takes',
        'refills' => 'Refills',
        'activity' => 'Activity log',
    ];

    public function __construct(
        private Carbon $from,
        private Carbon $to,
        private ?int $warehouseId = null,
    ) {
        $this->from = $from->copy()->startOfDay();
        $this->to = $to->copy()->endOfDay();
    }

    /** Locations included: the user's branches, optionally narrowed to one. */
    public function locations(): Collection
    {
        return Branches::warehouses()->when($this->warehouseId, fn ($w) => $w->where('id', $this->warehouseId))->values();
    }

    private function locationIds(): array
    {
        return $this->locations()->pluck('id')->all();
    }

    // ---------------------------------------------------------------- Losses

    /**
     * What went missing on arrival in the period, at the receiving location.
     * Found and returned to stock is not a loss; written off and still
     * awaiting a decision are.
     */
    public function lossRows(): Collection
    {
        return MissingItem::query()
            ->with('product:id,name,code,cost,price', 'item:id,code', 'toWarehouse:id,name', 'transfer:id,reference,dispatched_by,received_by', 'transfer.dispatcher:id,name', 'transfer.receiver:id,name')
            ->where('status', '!=', MissingItem::RECOVERED)
            ->whereIn('to_warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest('created_at')->latest('id')
            ->get()
            ->map(function (MissingItem $m) {
                // A labelled unit is one row; a counted line short on arrival is one row of N packs.
                // An empty container sent for refill was not stock: listed, but no value.
                $value = $m->empty_container ? 0 : $m->packs;

                return [
                    'date' => $m->created_at,
                    'code' => $m->item?->code ?? __(':n packs (counted)', ['n' => $m->packs]),
                    'status' => $m->statusLabel(),
                    'product' => $m->product?->name,
                    'location' => $m->toWarehouse?->name,
                    'transfer' => $m->transfer?->reference,
                    'transfer_id' => $m->transfer_id,
                    'dispatched_by' => $m->transfer?->dispatcher?->name,
                    'received_by' => $m->transfer?->receiver?->name,
                    'units' => $m->packs,
                    'cost' => $value * (float) ($m->product?->cost ?? 0),
                    'price' => $value * (float) ($m->product?->price ?? 0),
                ];
            });
    }

    public function losses(): array
    {
        $rows = $this->lossRows();

        // Units sent to each location in the period, for a loss rate.
        $sent = StockScan::query()
            ->join('transfers', 'transfers.id', '=', 'stock_scans.transfer_id')
            ->where('stock_scans.action', ScanAction::DISPATCHED)
            ->where('transfers.status', '!=', TransferStatus::CANCELLED->value)
            ->whereIn('transfers.to_warehouse_id', $this->locationIds())
            ->whereBetween('stock_scans.created_at', [$this->from, $this->to])
            ->selectRaw('transfers.to_warehouse_id as wid, SUM(CASE WHEN stock_scans.stock_item_id IS NULL THEN stock_scans.quantity ELSE 1 END) as n')
            ->groupBy('wid')
            ->pluck('n', 'wid');

        $byLocation = $this->locations()->map(function (Warehouse $w) use ($rows, $sent) {
            $lost = $rows->where('location', $w->name);

            return [
                'location' => $w->name,
                'sent' => (int) ($sent[$w->id] ?? 0),
                'units' => $lost->sum('units'),
                'cost' => $lost->sum('cost'),
                'price' => $lost->sum('price'),
                'rate' => ($sent[$w->id] ?? 0) > 0 ? round($lost->sum('units') / $sent[$w->id] * 100, 1) : null,
            ];
        })->filter(fn ($r) => $r['sent'] > 0 || $r['units'] > 0)->sortByDesc('units')->values();

        $byProduct = $rows->groupBy('product')->map(fn ($g, $name) => [
            'product' => $name,
            'units' => $g->sum('units'),
            'cost' => $g->sum('cost'),
            'price' => $g->sum('price'),
        ])->sortByDesc('cost')->values();

        return [
            'rows' => $rows,
            'byLocation' => $byLocation,
            'byProduct' => $byProduct,
            'totals' => [
                'units' => $rows->sum('units'),
                'cost' => $rows->sum('cost'),
                'price' => $rows->sum('price'),
                'sent' => (int) $sent->sum(),
                'rate' => $sent->sum() > 0 ? round($rows->sum('units') / $sent->sum() * 100, 1) : null,
                'transfers' => $rows->pluck('transfer_id')->filter()->unique()->count(),
            ],
        ];
    }

    // ------------------------------------------------------------- Transfers

    public function transferRows(): Collection
    {
        $ids = $this->locationIds();

        return Transfer::query()
            ->with('fromWarehouse:id,name', 'toWarehouse:id,name', 'dispatcher:id,name', 'receiver:id,name', 'transferDetails:id,transfer_id,quantity,received_quantity')
            ->whereNotNull('dispatched_at')
            ->where('status', '!=', TransferStatus::CANCELLED)
            ->whereBetween('dispatched_at', [$this->from, $this->to])
            ->where(fn ($q) => $q->whereIn('from_warehouse_id', $ids)->orWhereIn('to_warehouse_id', $ids))
            ->latest('dispatched_at')
            ->get()
            ->map(function (Transfer $t) {
                $received = $t->status === TransferStatus::IN_TRANSIT ? null : (int) $t->transferDetails->sum('received_quantity');

                return [
                    'id' => $t->id,
                    'reference' => $t->reference,
                    'from' => $t->fromWarehouse?->name,
                    'to' => $t->toWarehouse?->name,
                    'dispatched_at' => $t->dispatched_at,
                    'dispatched_by' => $t->dispatcher?->name,
                    'received_at' => $t->received_at,
                    'received_by' => $t->receiver?->name,
                    // Hours on the road; still counting for transfers not yet received.
                    'hours' => round(($t->received_at ?? now())->diffInMinutes($t->dispatched_at, true) / 60, 1),
                    'sent' => (int) $t->total_qty,
                    'received' => $received,
                    'missing' => $received === null ? null : (int) $t->total_qty - $received,
                    'status' => $t->status,
                ];
            });
    }

    public function transfers(): array
    {
        $rows = $this->transferRows();
        $done = $rows->whereNotNull('received_at');

        // Who dispatched and who received, and how many of their receipts came up short.
        $people = $rows->pluck('dispatched_by')->merge($done->pluck('received_by'))->filter()->unique()->values()
            ->map(fn ($name) => [
                'name' => $name,
                'dispatched' => $rows->where('dispatched_by', $name)->count(),
                'units_sent' => $rows->where('dispatched_by', $name)->sum('sent'),
                'received' => $done->where('received_by', $name)->count(),
                'short' => $done->where('received_by', $name)->where('missing', '>', 0)->count(),
            ])->sortByDesc(fn ($p) => $p['dispatched'] + $p['received'])->values();

        return [
            'rows' => $rows,
            'staff' => $people,
            'totals' => [
                'count' => $rows->count(),
                'units' => $rows->sum('sent'),
                'in_transit' => $rows->whereNull('received_at')->count(),
                'full' => $done->where('missing', 0)->count(),
                'short' => $done->where('missing', '>', 0)->count(),
                'full_rate' => $done->count() ? round($done->where('missing', 0)->count() / $done->count() * 100) : null,
                'avg_hours' => $done->count() ? round($done->avg('hours'), 1) : null,
                'slowest' => $done->sortByDesc('hours')->first(),
                'overdue' => $rows->whereNull('received_at')->where('hours', '>', 24)->count(),
            ],
        ];
    }

    // ----------------------------------------------------------- Stock value

    /** Value of the stock held right now – sealed and in-use items (independent of the date range). */
    public function stockValue(): array
    {
        $ids = $this->locationIds();

        $items = StockItem::query()
            ->join('products', 'products.id', '=', 'stock_items.product_id')
            ->whereIn('stock_items.status', ItemStatus::countsAsStock())
            ->whereIn('stock_items.warehouse_id', $ids)
            ->selectRaw("stock_items.warehouse_id as wid, products.id as pid, products.name, COUNT(*) as units, SUM(stock_items.status = 'in_use') as in_use, SUM(products.cost) as cost, SUM(products.price) as price")
            ->groupBy('wid', 'pid', 'products.name')
            ->get();

        $inTransit = StockItem::query()
            ->join('products', 'products.id', '=', 'stock_items.product_id')
            ->join('transfers', 'transfers.id', '=', 'stock_items.transfer_id')
            ->where('stock_items.status', ItemStatus::IN_TRANSIT)
            ->where(fn ($q) => $q->whereIn('transfers.to_warehouse_id', $ids)->orWhereIn('transfers.from_warehouse_id', $ids))
            ->selectRaw('COUNT(*) as units, COALESCE(SUM(products.cost), 0) as cost, COALESCE(SUM(products.price), 0) as price')
            ->first();

        $byLocation = $this->locations()->map(fn (Warehouse $w) => [
            'location' => $w->name,
            'units' => (int) $items->where('wid', $w->id)->sum('units'),
            'in_use' => (int) $items->where('wid', $w->id)->sum('in_use'),
            'cost' => (float) $items->where('wid', $w->id)->sum('cost'),
            'price' => (float) $items->where('wid', $w->id)->sum('price'),
        ])->values();

        $byProduct = $items->groupBy('pid')->map(fn ($g) => [
            'product' => $g->first()->name,
            'units' => (int) $g->sum('units'),
            'in_use' => (int) $g->sum('in_use'),
            'cost' => (float) $g->sum('cost'),
            'price' => (float) $g->sum('price'),
        ])->sortByDesc('cost')->values();

        return [
            'byLocation' => $byLocation,
            'byProduct' => $byProduct,
            'inTransit' => ['units' => (int) $inTransit->units, 'cost' => (float) $inTransit->cost, 'price' => (float) $inTransit->price],
            'totals' => [
                'units' => $byLocation->sum('units'),
                'in_use' => $byLocation->sum('in_use'),
                'cost' => $byLocation->sum('cost'),
                'price' => $byLocation->sum('price'),
            ],
        ];
    }

    // ----------------------------------------------------------------- Usage

    /**
     * Clients worked on with each item, from the scan station. "Clients per
     * unit" uses units finished in the period and the clients of that fill,
     * so a bottle opened last month and finished this month counts in full.
     */
    public function usage(): array
    {
        $ids = $this->locationIds();
        $served = fn () => StockScan::query()
            ->where('action', ScanAction::SERVED_CLIENT)
            ->whereIn('warehouse_id', $ids)
            ->whereBetween('created_at', [$this->from, $this->to]);

        // Per unit served in the period.
        $units = $served()
            ->selectRaw('stock_item_id, product_id, warehouse_id, SUM(quantity) as clients, MIN(created_at) as first_at, MAX(created_at) as last_at')
            ->groupBy('stock_item_id', 'product_id', 'warehouse_id')
            ->get();

        $lifetime = StockScan::query()->where('action', ScanAction::SERVED_CLIENT)
            ->whereIn('stock_item_id', $units->pluck('stock_item_id'))
            ->selectRaw('stock_item_id, SUM(quantity) as clients')->groupBy('stock_item_id')
            ->pluck('clients', 'stock_item_id');

        [$finished, $finishedClients] = $this->finishedFills($ids);

        $opened = StockScan::query()->where('action', ScanAction::IN_USE)
            ->whereIn('warehouse_id', $ids)->whereBetween('created_at', [$this->from, $this->to])
            ->selectRaw('warehouse_id, product_id, COUNT(*) as n')->groupBy('warehouse_id', 'product_id')->get();

        $products = \App\Models\Product::withTrashed()
            ->whereIn('id', $units->pluck('product_id')->merge($finished->pluck('product_id'))->unique())
            ->get(['id', 'name', 'code', 'cost', 'unit'])->keyBy('id');
        $items = StockItem::query()->with('warehouse:id,name')->whereIn('id', $units->pluck('stock_item_id'))->get()->keyBy('id');
        $names = $this->locations()->pluck('name', 'id');

        $perUnit = function (Collection $finishedRows) use ($finishedClients): ?float {
            return $finishedRows->isEmpty() ? null
                : round($finishedRows->sum(fn ($f) => (int) ($finishedClients[$f->id] ?? 0)) / $finishedRows->count(), 1);
        };

        $byLocation = $this->locations()->map(fn (Warehouse $w) => [
            'location' => $w->name,
            'clients' => (int) $units->where('warehouse_id', $w->id)->sum('clients'),
            'units' => $units->where('warehouse_id', $w->id)->count(),
            'opened' => (int) $opened->where('warehouse_id', $w->id)->sum('n'),
            'finished' => $finished->where('warehouse_id', $w->id)->count(),
            'per_unit' => $perUnit($finished->where('warehouse_id', $w->id)),
        ])->values();

        $byProduct = $units->pluck('product_id')->merge($finished->pluck('product_id'))->unique()
            ->map(function ($pid) use ($units, $finished, $opened, $products, $perUnit) {
                $product = $products->get($pid);
                $avg = $perUnit($finished->where('product_id', $pid));

                return [
                    'product' => $product?->name,
                    'unit' => $product?->unit,
                    'clients' => (int) $units->where('product_id', $pid)->sum('clients'),
                    'units' => $units->where('product_id', $pid)->count(),
                    'opened' => (int) $opened->where('product_id', $pid)->sum('n'),
                    'finished' => $finished->where('product_id', $pid)->count(),
                    'per_unit' => $avg,
                    'cost_per_client' => $avg ? round((float) $product?->cost / $avg) : null,
                ];
            })
            ->sortByDesc('clients')->values();

        $rows = $units->map(fn ($u) => [
            'code' => $items->get($u->stock_item_id)?->code,
            'product' => $products->get($u->product_id)?->name,
            'location' => $names[$u->warehouse_id] ?? null,
            'status' => $items->get($u->stock_item_id)?->status,
            'clients' => (int) $u->clients,
            'lifetime' => (int) ($lifetime[$u->stock_item_id] ?? $u->clients),
            'first_at' => Carbon::parse($u->first_at),
            'last_at' => Carbon::parse($u->last_at),
        ])->sortByDesc('last_at')->values();

        $daily = $served()->selectRaw('DATE(created_at) as d, SUM(quantity) as n')->groupBy('d')->pluck('n', 'd');

        $byWorker = $served()->with('user:id,name', 'warehouse:id,name')
            ->selectRaw('user_id, station, warehouse_id, SUM(quantity) as clients, COUNT(DISTINCT stock_item_id) as items, MAX(created_at) as last_at')
            ->groupBy('user_id', 'station', 'warehouse_id')
            ->orderByDesc('clients')
            ->get()
            ->map(fn ($r) => [
                'worker' => $r->user?->name ?? '—',
                'station' => $r->station,
                'location' => $r->warehouse?->name,
                'clients' => (int) $r->clients,
                'items' => (int) $r->items,
                'last_at' => Carbon::parse($r->last_at),
            ]);

        return [
            'byLocation' => $byLocation,
            'byProduct' => $byProduct,
            'byWorker' => $byWorker,
            'rows' => $rows,
            'fills' => $this->finishedFillRows(),
            'daily' => collect(\Carbon\CarbonPeriod::create($this->from, $this->to))->mapWithKeys(fn ($d) => [$d->format('j M') => (int) ($daily[$d->toDateString()] ?? 0)]),
            'totals' => [
                'clients' => $byLocation->sum('clients'),
                'units' => $units->count(),
                'opened' => $byLocation->sum('opened'),
                'finished' => $finished->count(),
                'per_unit' => $perUnit($finished),
            ],
        ];
    }

    /**
     * Each fill finished in the period: what it held, what services and
     * repacks took out, and the residual written off (negative: written back).
     * Their system holds a residual above its tolerance for review.
     */
    public function finishedFillRows(): Collection
    {
        return \App\Models\ItemDisposal::query()
            ->with('item:id,code,product_id', 'item.product:id,name,base_uom', 'warehouse:id,name', 'user:id,name')
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest('created_at')->latest('id')
            ->get()
            ->map(function (\App\Models\ItemDisposal $d) {
                $posting = $d->posting();

                return [
                    'date' => $d->created_at,
                    'code' => $d->item?->code,
                    'product' => $d->item?->product?->name,
                    'unit' => $d->item?->product?->baseUnit(),
                    'location' => $d->warehouse?->name,
                    'fill' => $d->fill_no,
                    'initial' => (float) $d->initial_quantity,
                    'services' => (float) $d->service_deductions,
                    'repacked' => (float) $d->repacked_out,
                    'residual' => (float) $d->residual,
                    'percent' => $d->residualPercent(),
                    'above_tolerance' => $d->above_tolerance,
                    'reason' => $d->reason,
                    'by' => $d->user?->name,
                    // Their answer: POSTED, or PENDING_REVIEW when above their tolerance.
                    'review' => $posting?->response['data']['status'] ?? ($posting ? ucfirst($posting->status) : null),
                ];
            });
    }

    /**
     * Items finished (disposed / emptied for refill) in the period at the given
     * locations, and the customers each one served on that fill. A refillable item
     * is finished once per fill, so each finish counts the customers since that
     * fill was opened.
     *
     * @return array{0: Collection, 1: Collection} finished scans, and customers keyed by finish scan id
     */
    private function finishedFills(array $ids): array
    {
        $finished = StockScan::query()
            ->whereIn('action', [ScanAction::DISPOSED, ScanAction::RETURNED_FOR_REFILL])
            ->whereIn('warehouse_id', $ids)
            ->whereBetween('created_at', [$this->from, $this->to])
            ->get(['id', 'stock_item_id', 'product_id', 'warehouse_id', 'created_at']);

        // Order by time, then id for scans made in the same second.
        $order = fn ($scan) => $scan->created_at->format('YmdHis') . str_pad((string) $scan->id, 12, '0', STR_PAD_LEFT);
        $history = StockScan::query()
            ->whereIn('stock_item_id', $finished->pluck('stock_item_id')->unique())
            ->whereIn('action', [ScanAction::IN_USE, ScanAction::SERVED_CLIENT])
            ->get(['id', 'stock_item_id', 'action', 'quantity', 'created_at'])
            ->groupBy('stock_item_id');

        $clients = $finished->mapWithKeys(function ($f) use ($history, $order) {
            $scans = $history->get($f->stock_item_id, collect())->filter(fn ($s) => $order($s) < $order($f));
            $opened = $scans->where('action', ScanAction::IN_USE)->map($order)->max() ?? '';

            return [$f->id => (int) $scans->where('action', ScanAction::SERVED_CLIENT)
                ->filter(fn ($s) => $order($s) > $opened)
                ->sum('quantity')];
        });

        return [$finished, $clients];
    }

    /**
     * Branch comparison: for each product, customers per item (per fill) at each
     * location, against the average across locations. Only fills finished in the
     * period are compared, so every figure is a complete item.
     */
    public function branchComparison(): array
    {
        $locations = $this->locations();
        [$finished, $clients] = $this->finishedFills($locations->pluck('id')->all());

        $served = StockScan::query()
            ->where('action', ScanAction::SERVED_CLIENT)
            ->whereIn('warehouse_id', $locations->pluck('id'))
            ->whereBetween('created_at', [$this->from, $this->to])
            ->selectRaw('product_id, warehouse_id, SUM(quantity) as n')
            ->groupBy('product_id', 'warehouse_id')
            ->get();

        $productIds = $finished->pluck('product_id')->merge($served->pluck('product_id'))->unique();
        $products = \App\Models\Product::withTrashed()->whereIn('id', $productIds)->get(['id', 'name', 'cost'])->keyBy('id');

        // Only show locations that used something in the period.
        $active = $locations->filter(fn ($w) => $finished->contains('warehouse_id', $w->id) || $served->contains('warehouse_id', $w->id))->values();

        $rows = $productIds->map(function ($pid) use ($active, $finished, $clients, $served, $products) {
            $cells = $active->mapWithKeys(function ($w) use ($pid, $finished, $clients, $served) {
                $fills = $finished->where('product_id', $pid)->where('warehouse_id', $w->id);

                return [$w->id => [
                    'fills' => $fills->count(),
                    'per_fill' => $fills->isEmpty() ? null : round($fills->sum(fn ($f) => $clients[$f->id] ?? 0) / $fills->count(), 1),
                    'customers' => (int) $served->where('product_id', $pid)->where('warehouse_id', $w->id)->sum('n'),
                ]];
            });

            // Average across locations, each location weighted equally.
            $values = $cells->pluck('per_fill')->filter(fn ($v) => $v !== null);
            $average = $values->isEmpty() ? null : round($values->avg(), 1);

            $cells = $cells->map(fn ($c) => $c + [
                'vs_average' => ($c['per_fill'] !== null && $average) ? (int) round(($c['per_fill'] - $average) / $average * 100) : null,
            ]);

            $best = $cells->filter(fn ($c) => $c['per_fill'] !== null)->sortByDesc('per_fill')->keys()->first();
            $worst = $cells->filter(fn ($c) => $c['per_fill'] !== null)->sortBy('per_fill')->keys()->first();
            $cost = (float) ($products->get($pid)?->cost ?? 0);

            return [
                'product_id' => $pid,
                'product' => $products->get($pid)?->name,
                'cells' => $cells,
                'average' => $average,
                'best' => $values->count() > 1 ? $best : null,
                'worst' => $values->count() > 1 ? $worst : null,
                // Extra cost per customer at the lowest branch compared with the best one.
                'cost_gap' => ($values->count() > 1 && $cost > 0 && $cells[$worst]['per_fill'] > 0 && $cells[$best]['per_fill'] > 0)
                    ? (int) round($cost / $cells[$worst]['per_fill'] - $cost / $cells[$best]['per_fill'])
                    : null,
                'customers' => (int) $cells->sum('customers'),
            ];
        })->sortByDesc('customers')->values();

        return ['locations' => $active, 'rows' => $rows];
    }

    // ----------------------------------------------------------- Corrections

    /** Undone deliveries and cancelled dispatches, with who and why. */
    public function corrections(): Collection
    {
        return \App\Models\StockCorrection::query()
            ->with('user:id,name', 'warehouse:id,name')
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest()
            ->get()
            ->map(fn ($c) => [
                'date' => $c->created_at,
                'type' => $c->label(),
                'reference' => $c->reference,
                'location' => $c->warehouse?->name,
                'by' => $c->user?->name,
                'reason' => $c->reason,
                'units' => count($c->details['units'] ?? []),
            ]);
    }

    // ------------------------------------------------------------- Movements

    public function movementsQuery(?string $action = null)
    {
        return StockScan::query()
            ->with('product:id,name', 'warehouse:id,name', 'user:id,name', 'transfer:id,reference')
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->when($action, fn ($q) => $q->where('action', $action))
            ->latest('id');
    }

    public function movementSummary(): Collection
    {
        $counts = StockScan::query()
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->selectRaw('action, COUNT(*) as n')->groupBy('action')->pluck('n', 'action');

        return collect(ScanAction::cases())->map(fn (ScanAction $a) => ['action' => $a, 'count' => (int) ($counts[$a->value] ?? 0)]);
    }

    // ----------------------------------------------------------- As a table

    /**
     * One report as a table: headings, rows and summary figures. The Excel/PDF
     * downloads use every report this way; the screen shows the newer ones so.
     *
     * @return array{0: array<string>, 1: iterable<array>, 2: array<string, string>}
     */
    public function table(string $tab, ?string $action = null): array
    {
        $ugx = fn ($v) => 'UGX ' . number_format((float) $v);

        return match ($tab) {
            'losses' => (function () use ($ugx) {
                $d = $this->losses();

                return [
                    ['Date', 'Unit', 'Status', 'Product', 'Location', 'Transfer', 'Sent by', 'Received by', 'Cost (UGX)', 'Selling (UGX)'],
                    $d['rows']->map(fn ($r) => [$r['date']->format('Y-m-d H:i'), $r['code'], $r['status'], $r['product'], $r['location'], $r['transfer'], $r['dispatched_by'], $r['received_by'], $r['cost'], $r['price']]),
                    ['Units missing' => (string) $d['totals']['units'], 'Value lost (cost)' => $ugx($d['totals']['cost']), 'Loss rate' => $d['totals']['rate'] === null ? '—' : $d['totals']['rate'] . '%', 'Units sent' => (string) $d['totals']['sent']],
                ];
            })(),
            'transfers' => (function () {
                $d = $this->transfers();

                return [
                    ['Transfer', 'From', 'To', 'Dispatched', 'Dispatched by', 'Received', 'Received by', 'Hours', 'Sent', 'Received units', 'Missing', 'Status'],
                    $d['rows']->map(fn ($r) => [$r['reference'], $r['from'], $r['to'], $r['dispatched_at']->format('Y-m-d H:i'), $r['dispatched_by'], $r['received_at']?->format('Y-m-d H:i'), $r['received_by'], $r['hours'], $r['sent'], $r['received'], $r['missing'], $r['status']->label()]),
                    ['Transfers' => (string) $d['totals']['count'], 'Units sent' => (string) $d['totals']['units'], 'Average delivery' => $d['totals']['avg_hours'] === null ? '—' : $d['totals']['avg_hours'] . ' h', 'Arrived complete' => $d['totals']['full_rate'] === null ? '—' : $d['totals']['full_rate'] . '%'],
                ];
            })(),
            'usage' => (function () {
                $d = $this->usage();

                return [
                    ['Item', 'Product', 'Branch', 'Status', 'Clients (period)', 'Clients (all time)', 'First used', 'Last used'],
                    $d['rows']->map(fn ($r) => [$r['code'], $r['product'], $r['location'], $r['status']?->label(), $r['clients'], $r['lifetime'], $r['first_at']->format('Y-m-d H:i'), $r['last_at']->format('Y-m-d H:i')]),
                    ['Clients served' => (string) $d['totals']['clients'], 'Items used' => (string) $d['totals']['units'], 'Items finished' => (string) $d['totals']['finished'], 'Clients per item' => $d['totals']['per_unit'] === null ? '—' : (string) $d['totals']['per_unit']]
                    + $d['byLocation']->filter(fn ($r) => $r['clients'] > 0)->mapWithKeys(fn ($r) => ['Clients – ' . $r['location'] => (string) $r['clients']])->all(),
                ];
            })(),
            'compare' => (function () {
                $d = $this->branchComparison();
                $locs = $d['locations'];

                return [
                    ['Product', ...$locs->map(fn ($w) => $w->name . ' – customers per item')->all(), 'Average', 'Extra cost per customer (UGX)'],
                    $d['rows']->map(fn ($r) => [$r['product'], ...$locs->map(fn ($w) => $r['cells'][$w->id]['per_fill'])->all(), $r['average'], $r['cost_gap']]),
                    ['Products compared' => (string) $d['rows']->count(), 'Locations' => $locs->pluck('name')->join(', ')],
                ];
            })(),
            'corrections' => (function () {
                $rows = $this->corrections();

                return [
                    ['Date', 'Correction', 'Reference', 'Location', 'Units', 'By', 'Reason'],
                    $rows->map(fn ($r) => [$r['date']->format('Y-m-d H:i'), $r['type'], $r['reference'], $r['location'], $r['units'], $r['by'], $r['reason']]),
                    ['Corrections' => (string) $rows->count()],
                ];
            })(),
            'value' => (function () use ($ugx) {
                $d = $this->stockValue();

                return [
                    ['Location', 'Units in stock (sealed + in use)', 'Of which in use', 'Value at cost (UGX)', 'Value at selling price (UGX)'],
                    $d['byLocation']->map(fn ($r) => [$r['location'], $r['units'], $r['in_use'], $r['cost'], $r['price']])
                        ->push(['Total', $d['totals']['units'], $d['totals']['in_use'], $d['totals']['cost'], $d['totals']['price']])
                        ->push(['In transit', $d['inTransit']['units'], null, $d['inTransit']['cost'], $d['inTransit']['price']]),
                    ['Units in stock' => (string) $d['totals']['units'], 'Value at cost' => $ugx($d['totals']['cost']), 'Value at selling price' => $ugx($d['totals']['price'])],
                ];
            })(),
            'emergency' => $this->emergencyTable(),
            'requests' => $this->clientRequestTable(),
            'alerts' => $this->alertTable(),
            'stocktakes' => $this->stockTakeTable(),
            'refills' => $this->refillTable(),
            'activity' => $this->activityTable($action),
            default => [
                ['When', 'Unit', 'Product', 'Action', 'Location', 'By', 'Transfer'],
                $this->movementsQuery($action)->limit(20000)->get()->map(fn ($s) => [
                    $s->created_at->format('Y-m-d H:i'), $s->code, $s->product?->name, $s->action->label(), $s->warehouse?->name, $s->user?->name, $s->transfer?->reference,
                ]),
                $this->movementSummary()->filter(fn ($s) => $s['count'] > 0)->mapWithKeys(fn ($s) => [$s['action']->label() => (string) $s['count']])->all(),
            ],
        };
    }

    // ----------------------------------------------------- Emergency purchases

    private function emergencyTable(): array
    {
        $rows = \App\Models\EmergencyPurchase::query()
            ->with('warehouse:id,name', 'product:id,name', 'requester:id,name', 'approver:id,name', 'purchaser:id,name', 'supplier:id,name', 'submission')
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest('id')->get();
        $bought = $rows->whereNotNull('actual_amount')->where('status', '!=', \App\Models\EmergencyPurchase::OVER_LIMIT);
        $ugx = fn ($v) => 'UGX ' . number_format((float) $v);

        return [
            ['Requested', 'Reference', 'Branch', 'Product', 'Packs', 'Reason', 'Status', 'Requested by', 'Approved by', 'Approved maximum', 'Bought by', 'Paid', 'Reference price', 'Above reference', 'Supplier', 'Receipt'],
            $rows->map(fn ($p) => [
                $p->created_at->format('Y-m-d H:i'), $p->reference, $p->warehouse?->name, $p->product?->name, $p->quantity_packs, $p->reason, $p->statusLabel(),
                $p->requester?->name, $p->approver?->name, $p->approved_maximum, $p->purchaser?->name, $p->actual_amount, $p->reference_amount,
                $p->variance() !== null && $p->variance() > 0 ? $p->variance() : null, $p->supplierName(),
                $p->actual_amount === null ? null : ($p->missing_receipt ? 'Missing: ' . $p->missing_receipt_reason : 'Photo'),
            ]),
            [
                'Requests' => (string) $rows->count(),
                'Bought' => (string) $bought->count(),
                'Paid in total' => $ugx($bought->sum('actual_amount')),
                'Paid above reference price' => $ugx($bought->sum(fn ($p) => max(0, (float) $p->variance()))),
                'Over the approved maximum' => (string) ($rows->whereNotNull('over_limit_approved_by')->count() + $rows->where('status', \App\Models\EmergencyPurchase::OVER_LIMIT)->count()),
                'Without a receipt' => (string) $bought->where('missing_receipt', true)->count(),
            ],
        ];
    }

    // --------------------------------------------------------- Client requests

    private function clientRequestTable(): array
    {
        $rows = \App\Models\ClientRequest::query()->with('warehouse:id,name', 'requester:id,name')
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest('id')->get();
        $collected = $rows->where('status', \App\Models\ClientRequest::COLLECTED);
        $ugx = fn ($v) => 'UGX ' . number_format((float) $v);

        return [
            ['Requested', 'Reference', 'Branch', 'Client', 'Item', 'Qty', 'Status', 'Taken by', 'Quoted', 'Deposit', 'Cost to salon', 'Paid by client', 'Difference', 'Till receipt'],
            $rows->map(fn ($r) => [
                $r->created_at->format('Y-m-d H:i'), $r->reference, $r->warehouse?->name, $r->client_name, $r->item, $r->quantity, $r->statusLabel(),
                $r->requester?->name, $r->quoted_price, (float) $r->deposit ?: null, $r->cost, $r->amount_paid, $r->difference(), $r->receipt_no,
            ]),
            [
                'Requests' => (string) $rows->count(),
                'Collected' => (string) $collected->count(),
                'Waiting for the client' => (string) $rows->where('status', \App\Models\ClientRequest::ARRIVED)->count(),
                'Paid by clients' => $ugx($collected->sum('amount_paid')),
                'Cost to the salon' => $ugx($collected->sum('cost')),
                'Not covered by the client' => $ugx($collected->sum(fn ($r) => max(0, -(float) $r->difference()))),
            ],
        ];
    }

    // --------------------------------------------------------------- Low stock

    /** Alerts raised in the period, and any still open from before it. */
    public function alertRows(): Collection
    {
        return \App\Models\StockAlert::query()->with('warehouse:id,name', 'product:id,name,base_uom')
            ->whereIn('warehouse_id', $this->locationIds())
            ->where(fn ($q) => $q->whereBetween('raised_at', [$this->from, $this->to])
                ->orWhere(fn ($q) => $q->whereNull('cleared_at')->where('raised_at', '<', $this->from)))
            ->orderByRaw('cleared_at IS NOT NULL')->latest('raised_at')->latest('id')->get();
    }

    private function alertTable(): array
    {
        $rows = $this->alertRows();
        $f = fn ($a, $v) => $v === null ? null : \App\Support\Quantity::format((float) $v, $a->product?->baseUnit());

        return [
            ['Low since', 'Location', 'Product', 'Lowest level', 'Minimum', 'Minimum from', 'Emailed', 'Back above', 'Days low'],
            $rows->map(fn ($a) => [
                $a->raised_at->format('Y-m-d H:i'), $a->warehouse?->name, $a->product?->name, $f($a, $a->level_base), $f($a, $a->minimum_base),
                $a->minimum_source === \App\Models\StockAlert::FROM_EXISTING_SYSTEM ? 'Existing system' : 'Product re-order level',
                $a->emailed_at?->format('Y-m-d H:i'), $a->cleared_at?->format('Y-m-d H:i') ?? 'Still low',
                (int) $a->raised_at->diffInDays($a->cleared_at ?? now()),
            ]),
            [
                'Low now' => (string) $rows->whereNull('cleared_at')->count(),
                'Raised in the period' => (string) $rows->filter(fn ($a) => $a->raised_at->gte($this->from))->count(),
                'Back above in the period' => (string) $rows->filter(fn ($a) => $a->cleared_at?->between($this->from, $this->to))->count(),
                'Locations affected' => (string) $rows->pluck('warehouse_id')->unique()->count(),
            ],
        ];
    }

    // ------------------------------------------------------------- Stock takes

    private function stockTakeTable(): array
    {
        $rows = \App\Models\StockTake::query()->with('warehouse:id,name', 'counter:id,name', 'approver:id,name')
            ->withCount(['lines', 'lines as differences_count' => fn ($q) => $q->where('delta_base', '!=', 0)])
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('started_at', [$this->from, $this->to])
            ->latest('started_at')->latest('id')->get();

        return [
            ['Started', 'Reference', 'Location', 'Status', 'Counted by', 'Sent for approval', 'Decided by', 'Decided', 'Products counted', 'With a difference', 'Note', 'Existing system'],
            $rows->map(fn ($t) => [
                $t->started_at->format('Y-m-d H:i'), $t->reference, $t->warehouse?->name, $t->statusLabel(), $t->counter?->name,
                $t->submitted_at?->format('Y-m-d H:i'), $t->approver?->name, $t->approved_at?->format('Y-m-d H:i'),
                $t->lines_count, $t->differences_count, $t->decision_note,
                $t->status === \App\Models\StockTake::APPROVED ? ($t->needsRecount() ? 'Count again' : \App\Models\OutboundTransaction::label($t->posting()?->status)) : null,
            ]),
            [
                'Stock takes' => (string) $rows->count(),
                'Approved' => (string) $rows->where('status', \App\Models\StockTake::APPROVED)->count(),
                'Waiting for approval' => (string) $rows->where('status', \App\Models\StockTake::SUBMITTED)->count(),
                'Products with a difference' => (string) $rows->where('status', \App\Models\StockTake::APPROVED)->sum('differences_count'),
            ],
        ];
    }

    // ----------------------------------------------------------------- Refills

    private function refillTable(): array
    {
        $rows = \App\Models\ItemRefill::query()->with('item:id,code,product_id', 'item.product:id,name,base_uom', 'source:id,code', 'warehouse:id,name', 'user:id,name')
            ->whereIn('warehouse_id', $this->locationIds())
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest('id')->get();

        return [
            ['When', 'Item', 'Product', 'Location', 'Fill no.', 'How', 'Amount', 'From bulk item', 'By', 'Note'],
            $rows->map(fn ($r) => [
                $r->created_at->format('Y-m-d H:i'), $r->item?->code, $r->item?->product?->name, $r->warehouse?->name, $r->refill_no, $r->typeLabel(),
                \App\Support\Quantity::format((float) $r->quantity_base, $r->item?->product?->baseUnit()), $r->source?->code, $r->user?->name, $r->note,
            ]),
            [
                'Refills' => (string) $rows->count(),
                'Repacked from bulk' => (string) $rows->where('type', \App\Models\ItemRefill::REPACK)->count(),
                'Bought as refills' => (string) $rows->where('type', \App\Models\ItemRefill::PURCHASED)->count(),
                'Items refilled' => (string) $rows->pluck('stock_item_id')->unique()->count(),
            ],
        ];
    }

    // ------------------------------------------------------------ Activity log

    /**
     * Everything done in the period. Super admins see it all (sign-ins and team
     * changes have no location); branch admins see their branches and their own.
     */
    public function activityQuery(?string $kind = null)
    {
        $all = Branches::ids() === null && $this->warehouseId === null;

        return \App\Models\ActivityLog::query()->with('user:id,name', 'warehouse:id,name')
            ->whereBetween('occurred_at', [$this->from, $this->to])
            ->when(! $all, fn ($q) => $q->where(fn ($q) => $q->whereIn('warehouse_id', $this->locationIds())
                ->when($this->warehouseId === null, fn ($q) => $q->orWhere('user_id', auth()->id()))))
            ->when($kind !== null && $kind !== '' && isset(\App\Models\ActivityLog::KINDS[$kind]), fn ($q) => $q->kind($kind))
            ->latest('occurred_at')->latest('id');
    }

    /** @return Collection<string, int> entries per kind in the period */
    public function activitySummary(): Collection
    {
        $counts = $this->activityQuery()->reorder()->toBase()
            ->selectRaw("SUBSTR(action, 1, INSTR(action, '.') - 1) as kind, COUNT(*) as n")
            ->groupBy('kind')->pluck('n', 'kind');

        return collect(\App\Models\ActivityLog::KINDS)->keys()->mapWithKeys(fn ($k) => [$k => (int) ($counts[$k] ?? 0)]);
    }

    private function activityTable(?string $kind): array
    {
        $kinds = \App\Models\ActivityLog::KINDS;

        return [
            ['When', 'Who', 'Location', 'What', 'Description', 'Reference'],
            $this->activityQuery($kind)->limit(20000)->get()->map(fn ($e) => [
                $e->occurred_at->format('Y-m-d H:i:s'), $e->user?->name ?? 'System', $e->warehouse?->name, $e->kindLabel(), $e->description, $e->reference,
            ]),
            $this->activitySummary()->filter()->mapWithKeys(fn ($n, $k) => [$kinds[$k] => (string) $n])->all(),
        ];
    }
}
