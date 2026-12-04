<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Livewire\Integration\Status;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\ExistingSystemException;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\ExistingSystem\PostResult;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->actingAs(User::query()->where('external_id', '101')->first()->assignRole('admin'));
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->tracking = app(StockTrackingService::class);
    $this->sender = app(OutboundSender::class);
});

function product(string $externalId): Product
{
    return Product::query()->where('external_id', $externalId)->first();
}

function posting(string $type): OutboundTransaction
{
    return OutboundTransaction::query()->where('type', $type)->latest('id')->firstOrFail();
}

// --- Queueing -----------------------------------------------------------------

it('queues a dispatch and a receipt with their ids, packs and base units', function () {
    $items = $this->tracking->receiveArrival(product('1'), $this->hq->id, 3);
    $transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, $items->pluck('id')->all());
    $this->tracking->receive($transfer->fresh(), $items->take(2)->pluck('id')->all());

    $dispatch = posting(Postings::TRANSFER_DISPATCH);
    $receipt = posting(Postings::TRANSFER_RECEIPT);

    expect($dispatch->path)->toBe('/v1/transfer-dispatches')
        ->and($dispatch->natural_key)->toBe($transfer->id)
        ->and($dispatch->payload)->toMatchArray([
            'module_dispatch_id' => $transfer->id,
            'from_location' => 'HEAD_OFFICE',
            'to_branch_id' => 1,
            'actor_user_id' => 101,
        ])
        ->and($dispatch->payload['lines'][0])->toMatchArray(['product_id' => 1, 'quantity_packs' => 3, 'quantity_base' => '3000.000'])
        ->and($receipt->depends_on_id)->toBe($dispatch->id)
        ->and($receipt->payload['lines'][0]['quantity_packs'])->toBe(2)
        ->and($receipt->payload['missing'][0])->toMatchArray(['quantity_packs' => 1, 'item_barcodes' => [$items->last()->code]]);
});

it('queues disposals per fill cycle and refills, counting customers since the last fill', function () {
    [$item] = $this->tracking->receiveArrival(product('2'), $this->hq->id, 1)->all();
    $this->tracking->serveClient($item, 3);
    $this->tracking->finish($item->fresh());
    $this->tracking->refill($item->fresh());
    $this->tracking->serveClient($item->fresh(), 2);
    $this->tracking->finish($item->fresh());

    $disposals = OutboundTransaction::query()->where('type', Postings::ITEM_DISPOSAL)->orderBy('id')->get();

    expect($disposals->pluck('natural_key')->all())->toBe(["{$item->code}:1", "{$item->code}:2"])
        ->and($disposals[0]->payload)->toMatchArray(['outcome' => 'FINISHED_NEEDS_REFILL', 'customers_served' => 3, 'initial_quantity_base' => '5000.000', 'location' => 'HEAD_OFFICE'])
        ->and($disposals[1]->payload['customers_served'])->toBe(2)
        ->and(posting(Postings::REFILL)->payload)->toMatchArray(['item_barcode' => $item->code, 'refill_no' => 1, 'product_id' => 2]);
});

// --- Sending ------------------------------------------------------------------

it('sends in order, waiting for the dispatch before the receipt, and stores their reference', function () {
    $items = $this->tracking->receiveArrival(product('1'), $this->hq->id, 2);
    $transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, $items->pluck('id')->all());
    $this->tracking->receive($transfer->fresh(), $items->pluck('id')->all());

    // Their system is briefly down for the dispatch: the receipt must not overtake it.
    fakeSystem()->respondNextWith(new PostResult(503, ['error' => ['code' => 'SERVICE_UNAVAILABLE']]));
    expect($this->sender->sendDue())->toMatchArray(['retrying' => 1, 'waiting' => 1, 'accepted' => 0]);

    $this->travel(2)->minutes();
    expect($this->sender->sendDue())->toMatchArray(['accepted' => 2]);

    expect(posting(Postings::TRANSFER_DISPATCH)->es_reference)->toStartWith('ES-TX-')
        ->and(collect(fakeSystem()->posted)->pluck('path')->all())
        ->toBe(['/v1/transfer-dispatches', '/v1/transfer-dispatches', '/v1/transfer-receipts']);
});

it('puts their dispatch reference in the cancellation path', function () {
    $items = $this->tracking->receiveArrival(product('1'), $this->hq->id, 1);
    $transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, $items->pluck('id')->all());
    $this->tracking->cancelTransfer($transfer, 'Wrong branch');

    $this->sender->sendDue();

    $reference = posting(Postings::TRANSFER_DISPATCH)->es_reference;
    expect(collect(fakeSystem()->posted)->last()['path'])->toBe("/v1/transfer-dispatches/{$reference}/cancellation")
        ->and(StockItem::query()->find($items->first()->id)->status)->toBe(ItemStatus::IN_STOCK);
});

it('marks a posting refused by their rules as rejected, and a retry gets a new key', function () {
    [$item] = $this->tracking->receiveArrival(product('2'), $this->hq->id, 1)->all();
    $this->tracking->serveClient($item, 1);
    $this->tracking->finish($item->fresh());

    fakeSystem()->respondNextWith(new PostResult(422, ['error' => ['code' => 'BUSINESS_RULE_VIOLATION', 'message' => 'Item not known']]));
    $this->sender->sendDue();

    $disposal = posting(Postings::ITEM_DISPOSAL);
    $oldKey = $disposal->idempotency_key;
    expect($disposal->status)->toBe(OutboundTransaction::REJECTED)
        ->and($disposal->last_error)->toBe('BUSINESS_RULE_VIOLATION: Item not known');

    $this->sender->retry($disposal);
    $this->sender->sendDue();

    expect($disposal->fresh()->status)->toBe(OutboundTransaction::ACCEPTED)
        ->and($disposal->fresh()->idempotency_key)->not->toBe($oldKey);
});

it('gives up after the last retry when their system stays unreachable', function () {
    config(['existing_system.max_attempts' => 2]);
    [$item] = $this->tracking->receiveArrival(product('2'), $this->hq->id, 1)->all();
    $this->tracking->serveClient($item, 1);
    $this->tracking->finish($item->fresh());

    fakeSystem()->respondNextWith(new ExistingSystemException('timeout'))->respondNextWith(new ExistingSystemException('timeout'));
    $this->sender->sendDue();
    $this->travel(5)->minutes();
    $this->sender->sendDue();

    expect(posting(Postings::ITEM_DISPOSAL)->status)->toBe(OutboundTransaction::FAILED)
        ->and(posting(Postings::ITEM_DISPOSAL)->attempts)->toBe(2);
});

it('never queues the same event twice', function () {
    [$item] = $this->tracking->receiveArrival(product('2'), $this->hq->id, 1)->all();
    $this->tracking->serveClient($item, 1);
    $this->tracking->finish($item->fresh());

    app(Postings::class)->itemFinished($item->fresh(), App\Enums\ScanAction::RETURNED_FOR_REFILL, App\Models\ItemDisposal::query()->sole());

    expect(OutboundTransaction::query()->where('type', Postings::ITEM_DISPOSAL)->count())->toBe(1);
});

// --- Status page ----------------------------------------------------------------

it('shows the link status to the super admin and lets them send and retry', function () {
    [$item] = $this->tracking->receiveArrival(product('2'), $this->hq->id, 1)->all();
    $this->tracking->serveClient($item, 1);
    $this->tracking->finish($item->fresh());
    fakeSystem()->respondNextWith(new PostResult(422, ['error' => ['code' => 'BUSINESS_RULE_VIOLATION']]));

    $this->get(route('integration.status'))->assertOk()->assertSee('Existing system link')->assertSee('Purchase Orders');

    Livewire::test(Status::class)
        ->call('sendNow')
        ->assertSee('BUSINESS_RULE_VIOLATION')
        ->call('retry', posting(Postings::ITEM_DISPOSAL)->id)
        ->call('sendNow')
        ->assertSet('flash.type', 'success');

    expect(posting(Postings::ITEM_DISPOSAL)->status)->toBe(OutboundTransaction::ACCEPTED);
});

it('keeps branch admins out of the link status page', function () {
    $this->actingAs(User::factory()->create()->assignRole('branch-admin'));

    $this->get(route('integration.status'))->assertForbidden();
});
