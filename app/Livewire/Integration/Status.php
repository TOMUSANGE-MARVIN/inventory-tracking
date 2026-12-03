<?php

declare(strict_types=1);

namespace App\Livewire\Integration;

use App\Models\IntegrationLog;
use App\Models\IntegrationSyncState;
use App\Models\OutboundTransaction;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\ReferenceSync;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * The link to the existing system: how the last copy of each kind of record
 * went, and every posting sent to it, with failed or refused ones to retry.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Existing system link')]
class Status extends Component
{
    use WithPagination;

    #[Url]
    public string $status = '';

    public ?array $flash = null;

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function syncNow(ReferenceSync $sync): void
    {
        $results = collect($sync->run());
        $failed = $results->where('status', 'failed')->keys();
        $partial = $results->where('status', 'partial')->keys();

        $this->flash = $failed->isEmpty() && $partial->isEmpty()
            ? ['type' => 'success', 'message' => __('Copied :n records from the existing system.', ['n' => $results->sum('records')])]
            : ['type' => 'error', 'message' => __('Copy finished with problems in: :list. See the table below.', ['list' => $failed->merge($partial)->implode(', ')])];
    }

    public function sendNow(OutboundSender $sender): void
    {
        $counts = $sender->sendDue(200);

        $this->flash = ['type' => $counts['rejected'] + $counts['failed'] > 0 ? 'error' : 'success', 'message' => __(
            'Sent: :accepted accepted, :rejected refused, :retrying to retry, :waiting waiting for an earlier posting.',
            $counts,
        )];
    }

    public function retry(int $id, OutboundSender $sender): void
    {
        try {
            $sender->retry(OutboundTransaction::query()->findOrFail($id));
            $this->flash = ['type' => 'success', 'message' => __('Queued again. It will be sent on the next run.')];
        } catch (Throwable $e) {
            $this->flash = ['type' => 'error', 'message' => $e->getMessage()];
        }
    }

    public function render()
    {
        $states = IntegrationSyncState::query()->get()->keyBy('resource');

        return view('livewire.integration.status', [
            'driver' => config('existing_system.driver'),
            'enabled' => (bool) config('existing_system.enabled'),
            'resources' => collect(ReferenceSync::RESOURCES)->map(fn ($r) => ['resource' => $r, 'state' => $states->get($r)]),
            'counts' => OutboundTransaction::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'transactions' => OutboundTransaction::query()
                ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
                ->latest('id')
                ->paginate(20),
            'callErrors' => IntegrationLog::query()->where(fn ($q) => $q->where('status', '>=', 400)->orWhere('status', 0))->latest('id')->limit(10)->get(),
        ]);
    }
}
