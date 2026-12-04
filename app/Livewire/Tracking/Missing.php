<?php

declare(strict_types=1);

namespace App\Livewire\Tracking;

use App\Models\MissingItem;
use App\Models\Warehouse;
use App\Services\MissingItems;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * What did not arrive on transfers, and Head Office's decision on each:
 * written off, or found at a location and returned to stock. Branch admins
 * see the cases for their branches; only Head Office decides.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Missing items')]
class Missing extends Component
{
    use WithPagination;

    #[Url]
    public string $show = 'open'; // open | decided

    #[Url(as: 'q')]
    public string $search = '';

    /** The case being decided, and how. */
    public ?int $decidingId = null;

    public string $outcome = '';

    public string $reason = '';

    public ?int $foundWarehouseId = null;

    public ?array $flash = null;

    public function updatedShow(): void
    {
        $this->resetPage();
        $this->cancel();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function start(int $caseId, string $outcome): void
    {
        abort_unless(MissingItems::canDecide(), 403);

        $case = MissingItem::query()->open()->findOrFail($caseId);
        $this->decidingId = $case->id;
        $this->outcome = $outcome === 'found' ? 'found' : 'write_off';
        $this->reason = '';
        $this->foundWarehouseId = $case->to_warehouse_id;
        $this->flash = null;
    }

    public function cancel(): void
    {
        $this->reset('decidingId', 'outcome', 'reason', 'foundWarehouseId');
    }

    public function confirm(MissingItems $missing): void
    {
        $case = MissingItem::query()->with('item', 'product:id,name')->findOrFail($this->decidingId);

        try {
            $this->outcome === 'found'
                ? $missing->found($case, (int) $this->foundWarehouseId, $this->reason)
                : $missing->writeOff($case, $this->reason);
        } catch (Throwable $throwable) {
            $this->flash = ['type' => 'error', 'message' => $throwable->getMessage()];

            return;
        }

        $what = $case->product?->name . ' (' . $case->label() . ')';
        $this->flash = ['type' => 'success', 'message' => $this->outcome === 'found'
            ? __(':what is back in stock at :place.', ['what' => $what, 'place' => Warehouse::query()->whereKey($this->foundWarehouseId)->value('name')])
            : __(':what was written off.', ['what' => $what])];
        $this->cancel();
    }

    public function render()
    {
        $cases = MissingItem::query()->visible()
            ->with('item:id,code', 'product:id,name,base_uom', 'pack', 'transfer:id,reference,received_at', 'fromWarehouse:id,name', 'toWarehouse:id,name', 'foundWarehouse:id,name', 'decider:id,name')
            ->when($this->show === 'decided', fn ($q) => $q->where('status', '!=', MissingItem::OPEN)->latest('decided_at'), fn ($q) => $q->open()->oldest('id'))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('item', fn ($i) => $i->where('code', 'like', "%{$this->search}%"))
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$this->search}%"))
                ->orWhereHas('transfer', fn ($t) => $t->where('reference', 'like', "%{$this->search}%"))))
            ->paginate(25);

        return view('livewire.tracking.missing', [
            'cases' => $cases,
            'openCount' => MissingItem::query()->open()->visible()->count(),
            'canDecide' => MissingItems::canDecide(),
            'locations' => Warehouse::query()->orderByDesc('is_head_office')->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
