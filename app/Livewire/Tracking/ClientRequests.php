<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Models\ClientRequest;
use App\Models\Warehouse;
use App\Services\ClientRequests as Requests;
use App\Services\ExistingSystem\Locations;
use App\Support\Branches;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * Items clients ask for that the salon does not stock: take the request (and
 * any deposit), buy it, tell the client it is in, hand it over when they pay.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Client requests')]
class ClientRequests extends Component
{
    use WithPagination;

    #[Url]
    public string $show = 'open'; // open | done

    #[Url(as: 'q')]
    public string $search = '';

    // New request
    public bool $adding = false;

    public ?int $warehouseId = null;

    public string $clientName = '';

    public string $clientPhone = '';

    public string $item = '';

    public int $quantity = 1;

    public string $quoted = '';

    public string $deposit = '';

    public string $note = '';

    // Moving one along: order | arrived | collect | cancel
    public ?int $actingId = null;

    public string $step = '';

    public string $amount = '';

    public string $boughtFrom = '';

    public string $receiptNo = '';

    public string $reason = '';

    public ?array $flash = null;

    public function mount(): void
    {
        abort_if(Gate::denies('transfer_access'), 403);
        $this->warehouseId = $this->branches()->first()?->id;
    }

    public function updatedShow(): void
    {
        $this->resetPage();
        $this->stop();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function save(Requests $requests): void
    {
        try {
            $request = $requests->create(
                (int) $this->warehouseId, $this->clientName, $this->clientPhone ?: null, $this->item, $this->quantity,
                $this->money($this->quoted), $this->money($this->deposit) ?? 0, null, $this->note ?: null,
            );
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = ['type' => 'success', 'message' => __(':ref: :item for :client. Buy it, then mark it in when it arrives.', ['ref' => $request->reference, 'item' => $request->item, 'client' => $request->client_name])];
        $this->reset('adding', 'clientName', 'clientPhone', 'item', 'quantity', 'quoted', 'deposit', 'note');
    }

    public function act(int $id, string $step): void
    {
        $request = ClientRequest::query()->findOrFail($id);
        abort_unless(Requests::canManage($request), 403);

        $this->actingId = $request->id;
        $this->step = in_array($step, ['order', 'arrived', 'collect', 'cancel'], true) ? $step : 'order';
        $this->amount = match ($this->step) {
            'collect' => (string) ($request->quoted_price !== null ? (float) $request->quoted_price : ''),
            'arrived' => (string) ($request->cost !== null ? (float) $request->cost : ''),
            default => '',
        };
        $this->boughtFrom = (string) $request->bought_from;
        $this->receiptNo = '';
        $this->reason = '';
        $this->flash = null;
    }

    public function stop(): void
    {
        $this->reset('actingId', 'step', 'amount', 'boughtFrom', 'receiptNo', 'reason');
    }

    public function confirm(Requests $requests): void
    {
        $request = ClientRequest::query()->findOrFail($this->actingId);

        try {
            match ($this->step) {
                'order' => $requests->order($request, $this->boughtFrom, $this->money($this->amount)),
                'arrived' => $requests->arrived($request, $this->money($this->amount), $this->boughtFrom),
                'collect' => $requests->collect($request, $this->money($this->amount) ?? 0, $this->receiptNo),
                default => $requests->cancel($request, $this->reason),
            };
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $this->flash = ['type' => 'success', 'message' => match ($this->step) {
            'order' => __(':ref ordered.', ['ref' => $request->reference]),
            'arrived' => __(':ref is in. Let :client know it is ready to collect.', ['ref' => $request->reference, 'client' => $request->client_name]),
            'collect' => __(':ref collected by :client.', ['ref' => $request->reference, 'client' => $request->client_name]),
            default => __(':ref cancelled.', ['ref' => $request->reference]),
        }];
        $this->stop();
    }

    private function money(string $value): ?float
    {
        $value = preg_replace('/[^\d.]/', '', $value);

        return $value === '' || $value === null ? null : (float) $value;
    }

    /** The user's branches (requests are taken at branches, not Head Office). */
    private function branches()
    {
        return Branches::scope(Warehouse::query(), 'id')
            ->where(fn ($q) => $q->whereNull('external_id')->orWhere('external_id', '!=', Locations::HEAD_OFFICE_EXTERNAL_ID))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function render()
    {
        $requests = Branches::scope(ClientRequest::query())
            ->with('warehouse:id,name', 'requester:id,name')
            ->when($this->show === 'done', fn ($q) => $q->whereNotIn('status', ClientRequest::OPEN)->latest('updated_at'), fn ($q) => $q->open()
                ->orderByRaw("CASE status WHEN 'arrived' THEN 0 WHEN 'requested' THEN 1 ELSE 2 END")->oldest('id'))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('client_name', 'like', "%{$this->search}%")
                ->orWhere('client_phone', 'like', "%{$this->search}%")
                ->orWhere('item', 'like', "%{$this->search}%")
                ->orWhere('reference', 'like', "%{$this->search}%")))
            ->paginate(25);

        return view('livewire.tracking.client-requests', [
            'requests' => $requests,
            'openCount' => Branches::scope(ClientRequest::query())->open()->count(),
            'branches' => $this->branches(),
        ]);
    }
}
