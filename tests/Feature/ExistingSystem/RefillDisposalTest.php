<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Exceptions\LeftoverAboveTolerance;
use App\Livewire\Tracking\Refills;
use App\Livewire\Tracking\Station;
use App\Models\ItemDisposal;
use App\Models\ItemRefill;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockScan;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\ExistingSystem\PostResult;
use App\Services\StockTrackingService;
use App\Services\TrackingReports;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->actingAs(User::query()->where('external_id', '101')->first()->assignRole('admin'));
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->tracking = app(StockTrackingService::class);

    // Leave-in conditioner, 5 L jerrycans (refillable): one used up, one full drum to repack from.
    $this->conditioner = Product::query()->where('external_id', '2')->first();
    [$this->container, $this->drum] = $this->tracking->receiveArrival($this->conditioner, $this->hq->id, 2)->all();
    $this->tracking->record($this->container, ScanAction::IN_USE);
    $this->tracking->finish($this->container->fresh());
    $this->container->refresh();
});

function conditionerAtHq(): array
{
    $row = ProductWarehouse::query()->where('product_id', test()->conditioner->id)->where('warehouse_id', test()->hq->id)->first();

    return ['qty' => (int) $row->qty, 'base' => (float) $row->quantity_base];
}

it('repacks a container from a bulk item: the bulk item gives up what went in', function () {
    expect(conditionerAtHq())->toBe(['qty' => 1, 'base' => 5000.0]);

    $this->tracking->refill($this->container, 'Topped up for Kansanga', ItemRefill::REPACK, 3000, $this->drum);

    $refill = ItemRefill::query()->sole();
    expect($this->container->fresh())->status->toBe(ItemStatus::IN_STOCK)->refill_count->toBe(1)->initial_quantity->toEqual('3000.000')->used_quantity->toEqual('0.000')
        ->and($this->drum->fresh())->status->toBe(ItemStatus::IN_USE)->used_quantity->toEqual('3000.000')
        ->and(conditionerAtHq())->toBe(['qty' => 2, 'base' => 5000.0])
        ->and($refill)->type->toBe(ItemRefill::REPACK)->source_item_id->toBe($this->drum->id)->source_fill_no->toBe(1)
        ->and(StockScan::query()->where('stock_item_id', $this->drum->id)->where('action', ScanAction::REPACKED)->value('quantity_base'))->toEqual('3000.000')
        ->and(OutboundTransaction::query()->where('type', Postings::REFILL)->sole()->payload)->toMatchArray([
            'item_barcode' => $this->container->code, 'refill_no' => 1, 'refill_type' => 'REPACK', 'product_id' => 2, 'pack_id' => 21,
            'location' => 'HEAD_OFFICE', 'quantity_base' => '3000.000',
            'source_product_id' => 2, 'source_pack_id' => 21, 'source_item_barcode' => $this->drum->code, 'note' => 'Topped up for Kansanga',
        ]);
});

it('records a bought refill, and checks what a refill can be', function () {
    $relaxer = $this->tracking->receiveArrival(Product::query()->where('external_id', '3')->first(), $this->hq->id, 1)->first();

    expect(fn () => $this->tracking->refill($this->container, null, ItemRefill::REPACK, 6000, $this->drum))->toThrow(RuntimeException::class, 'holds 5 L')
        ->and(fn () => $this->tracking->refill($this->container, null, ItemRefill::REPACK, 0, $this->drum))->toThrow(RuntimeException::class, 'how much')
        ->and(fn () => $this->tracking->refill($this->container, null, ItemRefill::REPACK, 1000))->toThrow(RuntimeException::class, 'Scan the bulk item')
        ->and(fn () => $this->tracking->refill($this->container, null, ItemRefill::REPACK, 1000, $this->container))->toThrow(RuntimeException::class, 'from itself')
        ->and(fn () => $this->tracking->refill($this->container, null, ItemRefill::REPACK, 1000, $relaxer))->toThrow(RuntimeException::class, 'measured in g');

    $this->tracking->refill($this->container, null, ItemRefill::REPACK, 4000, $this->drum);
    $this->tracking->record($this->container->fresh(), ScanAction::IN_USE);
    $this->container->fresh()->update(['used_quantity' => 4000]);
    $this->tracking->finish($this->container->fresh());

    expect(fn () => $this->tracking->refill($this->container->fresh(), null, ItemRefill::REPACK, 2000, $this->drum->fresh()))->toThrow(RuntimeException::class, 'only 1 L left');

    $this->tracking->refill($this->container->fresh(), 'From Kampala Beauty Supplies', ItemRefill::PURCHASED, 2500);

    expect($this->container->fresh())->refill_count->toBe(2)->initial_quantity->toEqual('2500.000')
        ->and(OutboundTransaction::query()->where('type', Postings::REFILL)->where('natural_key', "{$this->container->code}:2")->value('payload'))
        ->toMatchArray(['refill_type' => 'PURCHASED', 'quantity_base' => '2500.000', 'source_product_id' => null, 'source_item_barcode' => null]);
});

it('reconciles a finished fill: services, repacked out and the residual, reported apart', function () {
    $this->tracking->refill($this->container, null, ItemRefill::REPACK, 3000, $this->drum);

    // The drum gave 3 L to the container; finishing it with 2 L left is checked first.
    expect(fn () => $this->tracking->finish($this->drum->fresh()))->toThrow(LeftoverAboveTolerance::class, '2 L (40%)');
    $this->tracking->finish($this->drum->fresh(), reason: 'Went off – smelled wrong', leftoverConfirmed: true);

    $disposal = ItemDisposal::query()->where('stock_item_id', $this->drum->id)->sole();
    expect($disposal)->fill_no->toBe(1)->outcome->toBe(ItemDisposal::NEEDS_REFILL)->repacked_out->toEqual('3000.000')->service_deductions->toEqual('0.000')
        ->residual->toEqual('2000.000')->above_tolerance->toBeTrue()->reason->toBe('Went off – smelled wrong')
        ->and(conditionerAtHq())->toBe(['qty' => 1, 'base' => 3000.0])
        ->and(OutboundTransaction::query()->where('type', Postings::ITEM_DISPOSAL)->where('natural_key', "{$this->drum->code}:1")->value('payload'))
        ->toMatchArray(['lifecycle_cycle_no' => 1, 'initial_quantity_base' => '5000.000', 'configured_deductions_base' => '0.000', 'repacked_out_base' => '3000.000', 'residual_quantity_base' => '2000.000', 'reason' => 'Went off – smelled wrong']);

    // Their system holds it for review; the report shows that.
    // Sent in order: the container's earlier disposal, the refill, then the drum's disposal.
    fakeSystem()->respondNextWith(new PostResult(201, ['data' => ['transaction_reference' => 'ES-TX-7', 'status' => 'POSTED']]))
        ->respondNextWith(new PostResult(201, ['data' => ['transaction_reference' => 'ES-TX-8', 'status' => 'POSTED']]))
        ->respondNextWith(new PostResult(201, ['data' => ['transaction_reference' => 'ES-TX-9', 'status' => 'PENDING_REVIEW']]));
    app(OutboundSender::class)->sendDue();

    $row = (new TrackingReports(now()->subDay(), now()))->finishedFillRows()->firstWhere('code', $this->drum->code);
    expect($row)->toMatchArray(['repacked' => 3000.0, 'residual' => 2000.0, 'percent' => 40.0, 'above_tolerance' => true, 'review' => 'PENDING_REVIEW']);
});

it('refills on screen: scan the container, then the bulk item, then save', function () {
    Livewire::test(Refills::class)
        ->call('scanned', $this->container->code)
        ->assertSet('refillingId', $this->container->id)
        ->assertSet('quantity', '5000')
        ->call('scanned', $this->drum->code)
        ->assertSet('sourceCode', $this->drum->code)
        ->set('quantity', '1500')
        ->call('save')
        ->assertSet('flash.type', 'success')
        ->assertSee(['1.5 L', 'Repacked from bulk']);

    expect((float) $this->drum->fresh()->used_quantity)->toBe(1500.0);
});

it('asks for a reason at the station before finishing an item with a lot left', function () {
    $this->tracking->refill($this->container, null, ItemRefill::REPACK, 1000, $this->drum);

    Livewire::test(Station::class)
        ->set('action', 'done')
        ->call('scanned', $this->drum->code)
        ->assertSet('confirmFinishId', $this->drum->id)
        ->assertSee('Finish anyway')
        ->call('confirmFinish')
        ->assertSee('Say why')
        ->set('finishReason', 'Dropped')
        ->call('confirmFinish')
        ->assertSet('flash.type', 'success')
        ->assertSet('confirmFinishId', null);

    expect(ItemDisposal::query()->where('stock_item_id', $this->drum->id)->value('reason'))->toBe('Dropped');
});
