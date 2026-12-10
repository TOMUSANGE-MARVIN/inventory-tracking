<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Livewire\Tracking\Missing;
use App\Models\MissingItem;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockScan;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\MissingItems;
use App\Services\StockTrackingService;
use App\Services\TrackingReports;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->actingAs(User::query()->where('external_id', '101')->first()->assignRole('admin'));
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->tracking = app(StockTrackingService::class);
    $this->missing = app(MissingItems::class);

    $this->shampoo = Product::query()->where('external_id', '1')->first(); // labelled, 1 L bottles (pack 11)
    $this->tips = Product::query()->where('external_id', '5')->first();    // counted, packs of 100 (pack 51)

    // 3 bottles and 4 packs of tips go to Kansanga; 1 bottle and 1 pack arrive.
    $this->bottles = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 3);
    $this->tracking->receiveArrival($this->tips, $this->hq->id, 4);
    $this->transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, $this->bottles->pluck('id')->all(), counted: [$this->tips->id => 4]);
    $line = $this->transfer->transferDetails()->where('is_counted', true)->value('id');
    $this->tracking->receive($this->transfer->fresh(), [$this->bottles->first()->id], countedPacks: [$line => 1]);

    $this->lostBottle = MissingItem::query()->where('stock_item_id', $this->bottles->last()->id)->sole();
    $this->lostTips = MissingItem::query()->whereNull('stock_item_id')->sole();
});

function locationStock(Product $product, Warehouse $warehouse): array
{
    $row = ProductWarehouse::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->first();

    return ['qty' => (int) ($row->qty ?? 0), 'base' => (float) ($row->quantity_base ?? 0)];
}

it('opens a case for each unit and counted line that did not arrive', function () {
    expect(MissingItem::query()->open()->count())->toBe(3)
        ->and($this->lostBottle)->packs->toBe(1)->quantity_base->toEqual('1000.000')->to_warehouse_id->toBe($this->kansanga->id)->from_warehouse_id->toBe($this->hq->id)
        ->and($this->lostTips)->packs->toBe(3)->quantity_base->toEqual('300.000')->product_id->toBe($this->tips->id)
        ->and($this->bottles->last()->fresh()->status)->toBe(ItemStatus::MISSING);
});

it('writes a missing unit off: it leaves the books and the outcome is posted', function () {
    $before = (int) $this->shampoo->fresh()->quantity;

    expect(fn () => $this->missing->writeOff($this->lostBottle, '  '))->toThrow(RuntimeException::class, 'Say why');

    $this->missing->writeOff($this->lostBottle, 'Not on the van; driver did not see it');

    $item = $this->bottles->last()->fresh();
    $posting = OutboundTransaction::query()->where('type', Postings::MISSING_CONFIRMATION)->sole();

    expect($item->status)->toBe(ItemStatus::WRITTEN_OFF)
        ->and((int) $this->shampoo->fresh()->quantity)->toBe($before - 1)
        ->and(locationStock($this->shampoo, $this->kansanga))->toBe(['qty' => 1, 'base' => 1000.0])
        ->and($this->lostBottle->fresh())->status->toBe(MissingItem::WRITTEN_OFF)->decided_by->not->toBeNull()
        ->and(StockScan::query()->where('stock_item_id', $item->id)->latest('id')->first()->action)->toBe(ScanAction::WRITTEN_OFF)
        ->and($posting->path)->toBe('/v1/missing-item-confirmations')
        ->and($posting->depends_on_id)->toBe(OutboundTransaction::query()->where('type', Postings::TRANSFER_RECEIPT)->value('id'))
        ->and($posting->payload)->toMatchArray([
            'module_missing_id' => $this->lostBottle->id,
            'module_dispatch_id' => $this->transfer->id,
            'product_id' => 1, 'pack_id' => 11,
            'item_barcode' => $item->code,
            'quantity_packs' => 1, 'quantity_base' => '1000.000',
            'outcome' => 'WRITE_OFF', 'found_location' => null,
            'reason' => 'Not on the van; driver did not see it',
            'approver_user_id' => 101,
        ]);

    expect(fn () => $this->missing->writeOff($this->lostBottle, 'again'))->toThrow(RuntimeException::class, 'already been decided');
});

it('returns found stock to the location it was found at', function () {
    $this->missing->found($this->lostBottle, $this->hq->id, 'Left behind at Head Office');
    $this->missing->found($this->lostTips, $this->kansanga->id);

    $item = $this->bottles->last()->fresh();

    expect($item)->status->toBe(ItemStatus::IN_STOCK)->warehouse_id->toBe($this->hq->id)
        ->and(locationStock($this->shampoo, $this->hq))->toBe(['qty' => 1, 'base' => 1000.0])
        ->and(locationStock($this->tips, $this->kansanga))->toBe(['qty' => 4, 'base' => 400.0])
        ->and(MissingItem::query()->open()->count())->toBe(1);

    $payloads = OutboundTransaction::query()->where('type', Postings::MISSING_CONFIRMATION)->orderBy('id')->pluck('payload');
    expect($payloads[0])->toMatchArray(['outcome' => 'FOUND_AT_LOCATION', 'found_location' => 'HEAD_OFFICE', 'item_barcode' => $item->code])
        ->and($payloads[1])->toMatchArray(['outcome' => 'FOUND_AT_LOCATION', 'found_location' => 1, 'item_barcode' => null, 'quantity_packs' => 3, 'quantity_base' => '300.000', 'pack_id' => 51]);
});

it('sends the outcome only after the receipt that reported it missing', function () {
    $this->missing->writeOff($this->lostTips, 'Short from supplier pack');

    app(OutboundSender::class)->sendDue();

    expect(OutboundTransaction::query()->pluck('status', 'type')->all())->toMatchArray([
        Postings::TRANSFER_DISPATCH => OutboundTransaction::ACCEPTED,
        Postings::TRANSFER_RECEIPT => OutboundTransaction::ACCEPTED,
        Postings::MISSING_CONFIRMATION => OutboundTransaction::ACCEPTED,
    ]);
});

it('leaves found stock out of the losses report', function () {
    $this->missing->found($this->lostBottle, $this->hq->id);
    $this->missing->writeOff($this->lostTips, 'Lost');

    $losses = (new TrackingReports(now()->subDay(), now()))->losses();

    // The other bottle is still awaiting a decision: still a loss until it turns up.
    expect($losses['rows']->pluck('status', 'code')->all())->toBe(['3 packs (counted)' => 'Written off', $this->bottles[1]->code => 'Awaiting decision'])
        ->and($losses['totals']['units'])->toBe(4);
});

it('lets Head Office decide on screen; branch admins only see their cases', function () {
    Livewire::test(Missing::class)
        ->assertSee([$this->bottles->last()->code, '3 packs (counted)'])
        ->call('start', $this->lostBottle->id, 'write_off')
        ->call('confirm')
        ->assertSet('flash.type', 'error')
        ->set('reason', 'Broken in transit')
        ->call('confirm')
        ->assertSet('flash.type', 'success')
        ->call('start', $this->lostTips->id, 'found')
        ->assertSet('foundWarehouseId', $this->kansanga->id)
        ->call('confirm')
        ->assertSet('flash.type', 'success')
        ->set('show', 'decided')
        ->assertSee(['Written off', 'Broken in transit', 'Found', 'Waiting to send']);

    $other = Warehouse::query()->where('external_id', '2')->value('id');
    $branchAdmin = User::factory()->create()->assignRole('branch-admin');
    $branchAdmin->warehouses()->sync([$other]);
    $this->actingAs($branchAdmin);

    expect(MissingItem::query()->visible()->count())->toBe(0);

    $branchAdmin->warehouses()->sync([$this->kansanga->id]);
    $this->get(route('tracking.missing'))->assertOk()->assertSee('Head Office decides');
    expect(fn () => $this->missing->writeOff($this->lostBottle->fresh(), 'x'))->toThrow(RuntimeException::class, 'Only Head Office');
});
