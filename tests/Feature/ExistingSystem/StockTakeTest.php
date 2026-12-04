<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Livewire\Tracking\StockTakes as Screen;
use App\Models\MissingItem;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockScan;
use App\Models\StockTake;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\ExistingSystem\PostResult;
use App\Services\StockTakes;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->grace = User::query()->where('external_id', '101')->first()->assignRole('admin');       // Head Office
    $this->sarah = User::query()->where('external_id', '102')->first()->assignRole('branch-admin'); // Kansanga manager
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->shampoo = Product::query()->where('external_id', '1')->first(); // official at Kansanga: 2,450 ml, version 12
    $this->tips = Product::query()->where('external_id', '5')->first();    // counted, 100 a pack
    $this->tracking = app(StockTrackingService::class);
    $this->takes = app(StockTakes::class);

    // Kansanga has three bottles; one is opened with 400 ml used.
    $this->actingAs($this->grace);
    [$this->a, $this->b, $this->c] = $this->tracking->receiveArrival($this->shampoo, $this->kansanga->id, 3)->all();
    $this->tracking->record($this->b, ScanAction::IN_USE);
    $this->b->fresh()->update(['used_quantity' => 400]);
    $this->tracking->removeStock($this->shampoo->id, $this->kansanga->id, 0, 400);
    // One recorded at Head Office is actually at Kansanga.
    $this->d = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 1)->first();

    $this->actingAs($this->sarah);
});

function stockOf(Product $product, Warehouse $warehouse): array
{
    $row = ProductWarehouse::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->first();

    return ['qty' => (int) ($row->qty ?? 0), 'base' => (float) ($row->quantity_base ?? 0)];
}

it('counts a location against the official levels and needs a reason for each difference', function () {
    $take = $this->takes->start($this->kansanga->id);
    expect(fn () => $this->takes->start($this->kansanga->id))->toThrow(RuntimeException::class, 'already open');

    $this->takes->scan($take, $this->a);
    $this->takes->scan($take, $this->b->fresh());
    $this->takes->scan($take, $this->d);
    $this->takes->count($take, $this->tips, 3);
    expect(fn () => $this->takes->scan($take, $this->a))->toThrow(RuntimeException::class, 'already counted')
        ->and(fn () => $this->takes->count($take, $this->shampoo, 2))->toThrow(RuntimeException::class, 'scan each unit');

    ['lines' => $lines, 'unscanned' => $unscanned] = $this->takes->summary($take);
    $shampoo = $lines->firstWhere('product_id', $this->shampoo->id);
    $tips = $lines->firstWhere('product_id', $this->tips->id);

    expect($shampoo)->toMatchArray(['units' => 3, 'expected_base' => 2450.0, 'expected_version' => '12', 'module_base' => 2600.0, 'counted_base' => 2600.0, 'delta_base' => 150.0])
        ->and($tips)->toMatchArray(['units' => 3, 'expected_base' => null, 'counted_base' => 300.0, 'delta_base' => 300.0])
        ->and($unscanned->pluck('code')->all())->toBe([$this->c->code])
        ->and(fn () => $this->takes->submit($take, [$this->shampoo->id => 'Bottle from HO shelf']))->toThrow(RuntimeException::class, 'Disposable Nail Tips');

    $this->takes->submit($take, [$this->shampoo->id => 'Bottle from HO shelf', $this->tips->id => 'Opening count']);
    expect($take->fresh()->status)->toBe(StockTake::SUBMITTED);
});

it('is approved by Head Office, not the counter; the module then matches the count and the differences are posted', function () {
    $take = $this->takes->start($this->kansanga->id);
    foreach ([$this->a, $this->b->fresh(), $this->d] as $item) {
        $this->takes->scan($take, $item);
    }
    $this->takes->count($take, $this->tips, 3);
    $this->takes->submit($take, [$this->shampoo->id => 'One bottle sat at Kansanga', $this->tips->id => 'Opening count']);

    expect(fn () => $this->takes->approve($take->fresh()))->toThrow(RuntimeException::class, 'Only Head Office');

    $tipsBefore = (int) $this->tips->fresh()->quantity;
    $this->actingAs($this->grace);
    $this->takes->approve($take->fresh());

    expect($this->c->fresh()->status)->toBe(ItemStatus::WRITTEN_OFF)
        ->and($this->d->fresh()->warehouse_id)->toBe($this->kansanga->id)
        ->and(stockOf($this->shampoo, $this->kansanga))->toBe(['qty' => 3, 'base' => 2600.0])
        ->and(stockOf($this->shampoo, $this->hq))->toBe(['qty' => 0, 'base' => 0.0])
        ->and(stockOf($this->tips, $this->kansanga))->toBe(['qty' => 3, 'base' => 300.0])
        ->and((int) $this->tips->fresh()->quantity)->toBe($tipsBefore + 3)
        ->and(StockScan::query()->where('action', ScanAction::STOCK_TAKE)->where('product_id', $this->tips->id)->value('quantity'))->toBe(3);

    $posting = OutboundTransaction::query()->where('type', Postings::STOCK_ADJUSTMENT)->sole();
    expect($posting->path)->toBe('/v1/stock-adjustments')
        ->and($posting->payload)->toMatchArray(['module_stocktake_id' => $take->reference, 'location' => 1, 'counted_by' => 102, 'approver_user_id' => 101])
        ->and(collect($posting->payload['lines'])->keyBy('product_id')->all())->toMatchArray([
            1 => ['product_id' => 1, 'expected_base' => '2450.000', 'expected_version' => 12, 'counted_base' => '2600.000', 'delta_base' => '150.000', 'reason' => 'One bottle sat at Kansanga'],
            5 => ['product_id' => 5, 'expected_base' => '0.000', 'expected_version' => null, 'counted_base' => '300.000', 'delta_base' => '300.000', 'reason' => 'Opening count'],
        ]);
});

it('closes a missing-item case when the unit turns up in a stock take', function () {
    $this->actingAs($this->grace);
    $e = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 1)->first();
    $transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, [$e->id]);
    $this->tracking->receive($transfer->fresh(), []);
    expect($e->fresh()->status)->toBe(ItemStatus::MISSING);

    $this->actingAs($this->sarah);
    $take = $this->takes->start($this->kansanga->id);
    foreach ([$this->a, $this->b->fresh(), $this->c, $e->fresh()] as $item) {
        $this->takes->scan($take, $item);
    }
    $this->takes->submit($take, [$this->shampoo->id => 'Found the missing bottle']);

    $this->actingAs($this->grace);
    $this->takes->approve($take->fresh());

    expect($e->fresh())->status->toBe(ItemStatus::IN_STOCK)->warehouse_id->toBe($this->kansanga->id)
        ->and(MissingItem::query()->where('stock_item_id', $e->id)->value('status'))->toBe(MissingItem::RECOVERED)
        ->and(stockOf($this->shampoo, $this->kansanga))->toBe(['qty' => 4, 'base' => 3600.0]);
});

it('shows when their stock changed after the count and it must be counted again', function () {
    $take = $this->takes->start($this->kansanga->id);
    foreach ([$this->a, $this->b->fresh(), $this->c] as $item) {
        $this->takes->scan($take, $item);
    }
    $this->takes->submit($take, [$this->shampoo->id => 'Sales not yet posted']);
    $this->actingAs($this->grace);
    expect(fn () => $this->takes->approve(StockTake::query()->create(['reference' => 'ST-OWN', 'warehouse_id' => $this->hq->id, 'status' => StockTake::SUBMITTED, 'counted_by' => $this->grace->id, 'started_at' => now()])))
        ->toThrow(RuntimeException::class, 'Someone else');
    $this->takes->approve($take->fresh());

    fakeSystem()->respondNextWith(new PostResult(409, ['error' => ['code' => 'CONFLICT_VERSION', 'message' => 'Stock changed since the count.']]));
    app(OutboundSender::class)->sendDue();

    expect($take->fresh()->needsRecount())->toBeTrue();
});

it('runs on screen: count, explain, send; Head Office approves', function () {
    Livewire::test(Screen::class)
        ->call('start')
        ->assertSet('flash.type', 'success')
        ->call('scanned', $this->a->code)
        ->call('scanned', $this->b->code)
        ->call('scanned', $this->c->code)
        ->call('scanned', '6001067004516')
        ->assertSee('Scan each unit')
        ->call('submit')
        ->assertSet('flash.type', 'error')
        ->set('reasons.' . $this->shampoo->id, 'Opened bottle was part used')
        ->call('submit')
        ->assertSet('flash.type', 'success')
        ->assertSee('Waiting for Head Office');

    $take = StockTake::query()->sole();
    $this->actingAs($this->grace);
    Livewire::test(Screen::class, ['takeId' => $take->id])
        ->assertSee([$take->reference, 'Opened bottle was part used'])
        ->call('approve')
        ->assertSet('flash.type', 'success');

    expect($take->fresh()->status)->toBe(StockTake::APPROVED);
});
