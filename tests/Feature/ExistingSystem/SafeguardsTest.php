<?php

declare(strict_types=1);

use App\Livewire\Integration\Status;
use App\Livewire\Tracking\Dispatch;
use App\Models\GoodsReceipt;
use App\Models\IntegrationSyncState;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\TransferRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\ExistingSystem\ReferenceSync;
use App\Services\GoodsReceiving;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-05 10:00'); // the sample documents are dated late November / early December 2026
    AccessRoles::ensure();
    syncAll();

    $this->actingAs(User::query()->where('external_id', '101')->first()->assignRole('admin'));
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->ntinda = Warehouse::query()->where('external_id', '2')->first();
    $this->shampoo = Product::query()->where('external_id', '1')->first();
    $this->tracking = app(StockTrackingService::class);
    $this->sender = app(OutboundSender::class);
});

function approveRequisition(): TransferRequest
{
    $requisitions = fakeSystem()->records('requisitions');
    $requisitions[0]['status'] = 'APPROVED_FOR_DISPATCH';
    fakeSystem()->put('requisitions', $requisitions);
    app(ReferenceSync::class)->run(['requisitions']);

    return TransferRequest::query()->where('external_id', 'RQ-2026-0045')->sole();
}

it('holds Head Office dispatches, and everything that follows them, while their system still issues the stock', function () {
    config(['existing_system.post.head_office_dispatches' => false]);

    $items = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 3);
    $transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, $items->pluck('id')->all());
    $this->tracking->receive($transfer->fresh(), $items->take(2)->pluck('id')->all());

    // Branch to branch is still posted: their system moves that stock only when told.
    $this->actingAs(User::query()->where('external_id', '101')->first());
    $onward = $this->tracking->dispatch($this->kansanga->id, $this->ntinda->id, [$items->first()->id]);

    $dispatch = OutboundTransaction::query()->where('type', Postings::TRANSFER_DISPATCH)->where('natural_key', $transfer->id)->sole();
    $receipt = OutboundTransaction::query()->where('type', Postings::TRANSFER_RECEIPT)->where('natural_key', $transfer->id)->sole();
    expect($dispatch->status)->toBe(OutboundTransaction::NOT_SENT)
        ->and($dispatch->last_error)->toContain('head_office_dispatches')
        ->and($receipt->status)->toBe(OutboundTransaction::NOT_SENT)
        ->and(OutboundTransaction::query()->where('type', Postings::TRANSFER_DISPATCH)->where('natural_key', $onward->id)->value('status'))->toBe(OutboundTransaction::PENDING)
        // The module itself tracked it all as usual.
        ->and($items->first()->fresh()->transfer_id)->toBe($onward->id);

    expect($this->sender->sendDue())->toMatchArray(['accepted' => 1]);
    expect($dispatch->fresh()->status)->toBe(OutboundTransaction::NOT_SENT);

    // Turning the switch on later does not send what was held.
    config(['existing_system.post.head_office_dispatches' => true]);
    $this->sender->sendDue();
    expect($receipt->fresh()->status)->toBe(OutboundTransaction::NOT_SENT);

    Livewire::test(Status::class)->assertSee(['Not sent: their system moves it', 'Not sent'])
        ->set('status', 'not_sent')->assertSee('Transfer Receipt');
});

it('ties a dispatch to their requisition and sends its number and lines', function () {
    // Only requisitions approved for dispatch are offered; this one is still only submitted.
    expect(TransferRequest::query()->dispatchableFrom($this->hq->id)->pluck('reference')->all())->toBe(['TR-2026-0012']);
    $requisition = approveRequisition();

    $items = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 4);

    $screen = Livewire::test(Dispatch::class)
        ->assertSee(['RQ-2026-0045', 'TR-2026-0012'])
        ->set('requestId', $requisition->id)
        ->assertSet('toWarehouseId', $this->kansanga->id)
        ->assertSee(['RQ-2026-0045 asks for', '0 / 4 packs']);
    foreach ($items as $item) {
        $screen->call('scanned', $item->code);
    }
    $screen->assertSee('4 / 4 packs')
        ->call('dispatchTransfer')
        ->assertRedirect(route('tracking.transfers'));

    $posting = OutboundTransaction::query()->where('type', Postings::TRANSFER_DISPATCH)->sole();
    expect($posting->payload)->toMatchArray(['requisition_number' => 'RQ-2026-0045', 'transfer_number' => null])
        ->and($posting->payload['lines'][0])->toMatchArray(['line_id' => '701'])
        // Fulfilled: no longer offered.
        ->and(TransferRequest::query()->dispatchableFrom($this->hq->id)->pluck('reference')->all())->toBe(['TR-2026-0012']);
});

it('refuses a requisition for another branch, one already dispatched, or one no longer approved', function () {
    $requisition = approveRequisition();
    $items = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 2);

    expect(fn () => $this->tracking->dispatch($this->hq->id, $this->ntinda->id, [$items[0]->id], transferRequestId: $requisition->id))
        ->toThrow(RuntimeException::class, 'not this destination');

    $first = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, [$items[0]->id], transferRequestId: $requisition->id);
    expect($first->transfer_request_id)->toBe($requisition->id)
        ->and(fn () => $this->tracking->dispatch($this->hq->id, $this->kansanga->id, [$items[1]->id], transferRequestId: $requisition->id))
        ->toThrow(RuntimeException::class, 'can no longer be dispatched');

    // Cancelled, it can be dispatched again; but not once their system has moved it on.
    $this->tracking->cancelTransfer($first->fresh(), 'Wrong van');
    $requisition->update(['status' => 'SUBMITTED']);
    expect(fn () => $this->tracking->dispatch($this->hq->id, $this->kansanga->id, [$items[1]->id], transferRequestId: $requisition->id))
        ->toThrow(RuntimeException::class, 'can no longer be dispatched');
});

it('reads documents every 5 minutes only from recent days, and everything in the nightly read', function () {
    $this->travelTo('2027-03-01 10:00'); // the sample order (28 Nov 2026) is now older than 60 days

    $orders = fakeSystem()->records('purchase-orders');
    $orders[0]['total_cost'] = '999.00';
    fakeSystem()->put('purchase-orders', $orders);

    $this->artisan('existing-system:sync --frequent --recent')->assertSuccessful();
    expect(PurchaseOrder::query()->sole()->total_cost)->toEqual('1212000.00') // kept, not removed
        ->and(IntegrationSyncState::query()->where('last_started_at', '>=', now()->subMinute())->pluck('resource')->sort()->values()->all())
        ->toBe(['purchase-orders', 'requisitions', 'stock-levels', 'transfers']);

    $this->artisan('existing-system:sync --reference')->assertSuccessful();
    expect(IntegrationSyncState::query()->where('last_started_at', '>=', now()->subMinute())->count())->toBe(count(ReferenceSync::RESOURCES));

    $this->artisan('existing-system:sync')->assertSuccessful();
    expect(PurchaseOrder::query()->sole()->total_cost)->toEqual('999.00');
});

it('keeps a partly delivered order open when their system marks it received', function () {
    $order = PurchaseOrder::query()->sole();
    $line = $order->lines()->where('external_id', '501')->first();
    app(GoodsReceiving::class)->receive($order, [$line->id => ['delivered' => 10]]);
    $this->sender->sendDue();

    // Their order has only ORDERED and RECEIVED: it is RECEIVED after the first delivery.
    $orders = fakeSystem()->records('purchase-orders');
    $orders[0]['status'] = 'RECEIVED';
    $orders[0]['lines'][0]['received_packs'] = '10';
    fakeSystem()->put('purchase-orders', $orders);
    syncAll();

    expect($order->fresh()->status)->toBe(PurchaseOrder::PARTIALLY_RECEIVED)
        ->and($line->fresh()->outstandingPacks())->toBe(14.0)
        ->and(GoodsReceipt::query()->sole()->reflected_at)->not->toBeNull();

    // The rest arrives: received in the module as usual.
    app(GoodsReceiving::class)->receive($order->fresh(), [
        $line->id => ['delivered' => 14],
        $order->lines()->where('external_id', '502')->value('id') => ['delivered' => 1],
        $order->lines()->where('external_id', '503')->value('id') => ['delivered' => 10],
    ]);
    expect($order->fresh()->status)->toBe(PurchaseOrder::RECEIVED);

    // An order never received in the module keeps their status.
    $orders[] = ['order_number' => 'PO-2026-0102', 'supplier_id' => 31, 'order_date' => '2026-12-01', 'status' => 'RECEIVED', 'lines' => [
        ['line_id' => 601, 'product_id' => 1, 'pack_id' => 11, 'ordered_packs' => '5', 'ordered_base_quantity' => '5000.000', 'received_packs' => '2'],
    ]];
    fakeSystem()->put('purchase-orders', $orders);
    syncAll();
    expect(PurchaseOrder::query()->where('external_id', 'PO-2026-0102')->value('status'))->toBe(PurchaseOrder::RECEIVED);
});
