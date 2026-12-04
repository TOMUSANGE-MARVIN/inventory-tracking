<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Enums\TransferStatus;
use App\Models\Transfer;
use App\Services\StockTrackingService;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app', ['plain' => true])]
#[Title('Receive transfer')]
class Receive extends Component
{
    public Transfer $transfer;

    /** @var array<int> ids of items scanned in so far */
    public array $scannedIds = [];

    /** @var array<int, int> packs counted in, per counted transfer line id (QUANTITY-tracked products) */
    public array $countedPacks = [];

    public string $note = '';

    public string $cancelReason = '';

    public ?array $flash = null;

    public function mount(Transfer $transfer): void
    {
        abort_if(Gate::denies('transfer_access'), 403);

        abort_unless(Branches::allows($transfer->from_warehouse_id) || Branches::allows($transfer->to_warehouse_id), 403);

        $this->transfer = $transfer;

        if ($transfer->status !== TransferStatus::IN_TRANSIT) {
            $this->scannedIds = $transfer->items()->wherePivotNotNull('received_at')->pluck('stock_items.id')->all();
        }

        // Counted lines start at what was sent; the branch lowers a line if fewer arrived.
        foreach ($transfer->transferDetails()->where('is_counted', true)->get() as $line) {
            $this->countedPacks[$line->id] = (int) ($transfer->status === TransferStatus::IN_TRANSIT ? $line->quantity : $line->received_quantity);
        }
    }

    public function scanned(string $code): void
    {
        if ($this->transfer->status !== TransferStatus::IN_TRANSIT || ! Branches::canReceiveAt($this->transfer->to_warehouse_id)) {
            return;
        }

        $code = strtoupper(trim($code));

        $item = $this->transfer->items()->where('code', $code)->first();

        if (! $item) {
            $this->flash = ['type' => 'error', 'message' => __(':code is not on this transfer – keep it aside and tell head office.', ['code' => $code])];

            return;
        }

        if (in_array($item->id, $this->scannedIds, true)) {
            $this->flash = ['type' => 'warning', 'message' => __(':code was already scanned.', ['code' => $item->code])];

            return;
        }

        $this->scannedIds[] = $item->id;
        $this->flash = ['type' => 'success', 'message' => __(':code received', ['code' => $item->code])];
    }

    public function confirm(StockTrackingService $service): void
    {
        abort_unless(Branches::canReceiveAt($this->transfer->to_warehouse_id), 403, __('Only the receiving branch can confirm this delivery.'));

        try {
            $service->receive($this->transfer, $this->scannedIds, $this->note ?: null, array_map('intval', $this->countedPacks));
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        session()->flash('tracking', $this->transfer->status === TransferStatus::RECEIVED
            ? ['type' => 'success', 'message' => __('Transfer :ref received in full.', ['ref' => $this->transfer->reference])]
            : ['type' => 'warning', 'message' => __('Transfer :ref received with missing items – they have been flagged to management.', ['ref' => $this->transfer->reference])]);

        $this->redirectRoute('tracking.transfers', navigate: true);
    }

    /** The sending side (or a super admin) can cancel a dispatch until it is received. */
    private function canCancel(): bool
    {
        return $this->transfer->status === TransferStatus::IN_TRANSIT
            && Gate::allows('transfer_create')
            && Branches::allows($this->transfer->from_warehouse_id); // super admins are allowed everywhere
    }

    public function cancelDispatch(StockTrackingService $service): void
    {
        abort_unless($this->canCancel(), 403);

        $this->validate(['cancelReason' => ['required', 'string', 'min:3', 'max:300']], [], ['cancelReason' => __('reason')]);

        try {
            $service->cancelTransfer($this->transfer, $this->cancelReason);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        session()->flash('tracking', ['type' => 'success', 'message' => __('Dispatch :ref cancelled. Everything is back at :where.', ['ref' => $this->transfer->reference, 'where' => $this->transfer->fromWarehouse?->name])]);
        $this->redirect(route('tracking.transfers'), navigate: true);
    }

    public function render()
    {
        $this->transfer->loadMissing('fromWarehouse', 'toWarehouse', 'dispatcher', 'receiver');

        $units = $this->transfer->items()->with('product:id,name')->orderBy('stock_items.id')->get();

        return view('livewire.tracking.receive', [
            'groups' => $units->groupBy('product.name'),
            'countedLines' => $this->transfer->transferDetails()->with('product:id,name,base_uom')->where('is_counted', true)->get(),
            // Only the receiving branch scans a transfer in.
            'open' => $this->transfer->status === TransferStatus::IN_TRANSIT && Branches::canReceiveAt($this->transfer->to_warehouse_id),
            'awaitingBranch' => $this->transfer->status === TransferStatus::IN_TRANSIT && ! Branches::canReceiveAt($this->transfer->to_warehouse_id),
            'canCancel' => $this->canCancel(),
        ]);
    }
}
