<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Enums\ScanAction;
use App\Models\ServiceLine;
use App\Models\ServiceUsage;
use App\Models\StockScan;
use App\Models\Warehouse;
use App\Services\ServiceLines;
use App\Services\ServiceUsages;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app', ['plain' => true])]
#[Title('Scan station')]
class Station extends Component
{
    #[Url]
    public string $action = 'served_client';

    /** Clients worked on with the item in this scan (client-served mode). */
    public int $clients = 1;

    public ?array $flash = null;

    /** The last client scan, for the running count and Undo. */
    public ?int $lastServeId = null;

    /** The branch whose bookings are listed. */
    #[Url(as: 'branch')]
    public ?int $branchId = null;

    /** The booked service the items being scanned are used on. */
    public ?int $lineId = null;

    /** Why the bookings could not be refreshed (the last copy is shown). */
    public ?string $bookingsError = null;

    public ?int $reversingId = null;

    /** An item that would be finished with a lot left: asked to confirm, with a reason. */
    public ?int $confirmFinishId = null;

    public string $finishReason = '';

    public string $reverseReason = '';

    public function mount(): void
    {
        abort_if(Gate::denies('station_scan'), 403);

        $branches = $this->bookingBranches();
        if (! $branches->contains('id', $this->branchId)) {
            $this->branchId = $branches->first()?->id;
        }
        $this->refreshBookings();
    }

    /** The user's branches that take bookings (Head Office does not). */
    private function bookingBranches()
    {
        return Branches::scope(Warehouse::query()->orderBy('id'), 'id')->get(['id', 'name', 'external_id'])
            ->filter(fn (Warehouse $w) => ServiceLines::hasBookings($w))->values();
    }

    public function updatedBranchId(): void
    {
        $this->lineId = null;
        $this->refreshBookings();
    }

    public function refreshBookings(bool $force = false): void
    {
        $branch = $this->branchId ? Warehouse::query()->find($this->branchId) : null;
        if (! $branch || ! Branches::allows($branch->id)) {
            return;
        }

        $this->bookingsError = app(ServiceLines::class)->refresh($branch, $force);

        if ($this->lineId && ! ServiceLine::query()->open()->whereKey($this->lineId)->exists()) {
            $this->lineId = null;
            $this->flash = ['type' => 'error', 'message' => __('That booking is no longer open in the existing system.')];
        }
    }

    public function pickLine(int $lineId): void
    {
        $line = ServiceLine::query()->open()->find($lineId);
        abort_unless($line && Branches::allows($line->warehouse_id), 404);

        $this->lineId = $line->id;
        $this->action = 'served_client';
        $this->flash = null;
    }

    public function clearLine(): void
    {
        $this->lineId = null;
    }

    public function startReverse(int $usageId): void
    {
        abort_if($this->isWorker(), 403);
        $this->reversingId = $usageId;
        $this->reverseReason = '';
    }

    public function cancelReverse(): void
    {
        $this->reset('reversingId', 'reverseReason');
    }

    public function reverse(ServiceUsages $usages): void
    {
        $usage = ServiceUsage::query()->with('item:id,code')->findOrFail($this->reversingId);

        try {
            $usages->reverse($usage, $this->reverseReason);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = ['type' => 'success', 'message' => __(':code: usage reversed. The amount is back on the item and the branch.', ['code' => $usage->item?->code])];
        $this->cancelReverse();
    }

    /** Workers record clients and mark items done; opening items is for branch admins. */
    private function isWorker(): bool
    {
        return AccessRoles::isWorkerOnly(auth()->user());
    }

    /** served_client | done | in_use (in_use is not offered to workers). */
    private function mode(): string
    {
        $modes = $this->isWorker() ? ['served_client', 'done'] : ['served_client', 'done', 'in_use'];

        return in_array($this->action, $modes, true) ? $this->action : 'served_client';
    }

    /** Used up: refillable items go to "Needs refill", others are disposed of. */
    private function finishItem(\App\Models\StockItem $item, StockTrackingService $service, bool $confirmed = false): void
    {
        try {
            $service->finish($item, reason: $confirmed ? trim($this->finishReason) : null, leftoverConfirmed: $confirmed);
        } catch (\App\Exceptions\LeftoverAboveTolerance $e) {
            $this->confirmFinishId = $item->id;
            $this->finishReason = '';
            $this->flash = ['type' => 'error', 'message' => $e->getMessage()];

            return;
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $clients = (int) StockScan::query()->where('stock_item_id', $item->id)->where('action', ScanAction::SERVED_CLIENT)->sum('quantity');
        $this->lastServeId = null;
        $this->reset('confirmFinishId', 'finishReason');
        $this->flash = ['type' => 'success', 'message' => ($item->product->is_refillable
            ? __(':code – :product is empty and waiting for a refill (same barcode).', ['code' => $item->code, 'product' => $item->product->name])
            : __(':code – :product is finished and disposed of.', ['code' => $item->code, 'product' => $item->product->name]))
            . ' ' . trans_choice('It served :n client.|It served :n clients.', $clients, ['n' => $clients])];
    }

    /** Finish anyway, with a reason (their system holds it for review). */
    public function confirmFinish(StockTrackingService $service): void
    {
        $item = $this->confirmFinishId ? \App\Models\StockItem::query()->find($this->confirmFinishId) : null;
        if (! $item || ! Branches::allows($item->warehouse_id)) {
            return;
        }
        if (trim($this->finishReason) === '') {
            $this->flash = ['type' => 'error', 'message' => __('Say why there is so much left, e.g. spilled, expired or the wrong item was scanned.')];

            return;
        }

        $this->finishItem($item, $service, confirmed: true);
    }

    public function cancelFinish(): void
    {
        $this->reset('confirmFinishId', 'finishReason');
        $this->flash = null;
    }

    /** "Mark as done" for the item just scanned for a client. */
    public function finishLast(StockTrackingService $service): void
    {
        $scan = $this->lastServeId ? StockScan::query()->find($this->lastServeId) : null;
        $item = $scan?->item;

        if (! $item || ! Branches::allows($item->warehouse_id)) {
            return;
        }

        $this->finishItem($item, $service);
    }

    public function scanned(string $code, StockTrackingService $service): void
    {
        $item = $service->findItem($code);

        if (! $item) {
            $product = $service->findProduct($code);
            $this->flash = ['type' => 'error', 'message' => $product
                ? ($product->isCounted()
                    ? __(':name is counted, not labelled one by one, so there is no unit label to scan.', ['name' => $product->name])
                    : __('That is the product barcode. Scan the item\'s own SP- label instead.'))
                : __('No item found for code :code. Scan the item\'s SP- label.', ['code' => $code])];

            return;
        }

        if (! Branches::allows($item->warehouse_id)) {
            $this->flash = ['type' => 'error', 'message' => __(':code is not at your branch (:where).', ['code' => $item->code, 'where' => $item->whereabouts() ?: '—'])];

            return;
        }

        abort_if(Gate::denies('station_scan'), 403);

        $mode = $this->mode();

        if ($mode === 'served_client') {
            $this->lineId ? $this->useOnBooking($item) : $this->serve($item, $service);

            return;
        }

        if ($mode === 'done') {
            $this->finishItem($item, $service);

            return;
        }

        $action = ScanAction::IN_USE;

        try {
            $service->record($item, $action);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = ['type' => 'success', 'message' => $action->label() . ': ' . $item->code . ' – ' . $item->product->name . ' (' . $item->warehouse?->name . ')'];
    }

    private function useOnBooking(\App\Models\StockItem $item): void
    {
        $line = ServiceLine::query()->with('service:id,name')->find($this->lineId);

        try {
            $usage = app(ServiceUsages::class)->record($line, $item);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->lastServeId = $usage->stock_scan_id;
        $this->flash = ['type' => 'success', 'message' => __(':code – :product used on :service (booking :ref): :amount.', [
            'code' => $item->code,
            'product' => $item->product->name,
            'service' => $line->service?->name,
            'ref' => $line->booking_number ?? $line->external_id,
            'amount' => \App\Support\Quantity::format((float) $usage->quantity_base, $item->product->baseUnit()),
        ]) . ($usage->allocation_group_size > 1 ? ' ' . __('Shared with the other :n items of this product on the booking.', ['n' => $usage->allocation_group_size - 1]) : '')];
    }

    private function serve(\App\Models\StockItem $item, StockTrackingService $service): void
    {
        // With bookings open at the item's branch, each use belongs to one of them.
        if (ServiceLine::query()->open()->where('warehouse_id', $item->warehouse_id)->exists()) {
            $this->flash = ['type' => 'error', 'message' => __('Pick the client\'s booking first, then scan the items used on it.')];

            return;
        }

        try {
            $scan = $service->serveClient($item, max(1, min(50, $this->clients)));
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->lastServeId = $scan->id;
        $this->clients = 1;
        $total = (int) StockScan::query()->where('stock_item_id', $item->id)->where('action', ScanAction::SERVED_CLIENT)->sum('quantity');

        $this->flash = ['type' => 'success', 'message' => trans_choice(':code – :product: :n client recorded at :where.|:code – :product: :n clients recorded at :where.', $scan->quantity, [
            'code' => $item->code, 'product' => $item->product->name, 'n' => $scan->quantity, 'where' => $item->warehouse?->name,
        ]) . ' ' . trans_choice('This item has now served :total client.|This item has now served :total clients.', $total, ['total' => $total])];
    }

    public function undo(StockTrackingService $service): void
    {
        $scan = $this->lastServeId ? StockScan::query()->find($this->lastServeId) : null;

        if (! $scan) {
            return;
        }

        try {
            $service->undoServe($scan);
            $this->flash = ['type' => 'success', 'message' => __('Undone – :code client scan removed.', ['code' => $scan->code])];
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];
        }

        $this->lastServeId = null;
    }

    public function render()
    {
        $worker = $this->isWorker();

        $this->action = $this->mode();
        $last = $this->lastServeId ? StockScan::query()->with('item.product:id,name,is_refillable')->find($this->lastServeId) : null;

        // A worker sees only their own scans; admins see the branch's.
        $mine = fn ($q) => $q->when($worker, fn ($q) => $q->where('user_id', auth()->id()));

        $lines = $this->branchId
            ? ServiceLine::query()->open()->where('warehouse_id', $this->branchId)
                ->with(['service:id,name', 'staff:id,name,employee_id', 'usages' => fn ($q) => $q->posted()->with('item:id,code', 'product:id,name')])
                ->orderBy('booking_number')->get()
                // A worker's own bookings first.
                ->sortBy(fn (ServiceLine $l) => $l->staff_employee_id !== null && $l->staff_employee_id === auth()->user()->employee_id ? 0 : 1)->values()
            : collect();

        $recent = Branches::scope(StockScan::query())->tap($mine)
            ->with('product:id,name', 'warehouse:id,name', 'user:id,name')
            ->whereIn('action', ScanAction::stationActions())
            ->latest('id')
            ->limit(10)
            ->get();

        return view('livewire.tracking.station', [
            'worker' => $worker,
            'branches' => $this->bookingBranches(),
            'lines' => $lines,
            'line' => $lines->firstWhere('id', $this->lineId),
            'usages' => ServiceUsage::query()->whereIn('stock_scan_id', $recent->pluck('id'))->with('line:id,booking_number,external_id')->get()->keyBy('stock_scan_id'),
            'modes' => array_filter([
                'served_client' => ['user-check', __('Client served'), 'bg-teal-100 text-teal-800'],
                'done' => ['flag-checkered', __('Item finished'), 'bg-gray-200 text-gray-800'],
                'in_use' => $worker ? null : ['box-open', __('Open (put into use)'), 'bg-blue-100 text-blue-800'],
            ]),
            'lastItem' => $last?->item,
            'confirmItem' => $this->confirmFinishId ? \App\Models\StockItem::query()->with('product:id,name')->find($this->confirmFinishId) : null,
            'servedToday' => (int) Branches::scope(StockScan::query())->tap($mine)
                ->where('action', ScanAction::SERVED_CLIENT)->whereDate('created_at', today())->sum('quantity'),
            'recent' => $recent,
        ]);
    }
}
