<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Enums\TransferStatus;
use App\Livewire\Tracking\Arrivals;
use App\Livewire\Tracking\Dispatch;
use App\Livewire\Tracking\Receive;
use App\Models\Category;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\ProductWarehouse;
use App\Models\StockItem;
use App\Models\StockScan;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\Postings;
use App\Services\StockTrackingService;
use App\Support\Quantity;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create()->assignRole('admin'));

    $this->hq = Warehouse::factory()->create(['name' => 'Head Office']);
    $this->branch = Warehouse::factory()->create(['name' => 'Kansanga Branch']);
    $category = Category::factory()->create();

    // Labelled: a 1 L bottle (default) or a 5 L drum.
    $this->shampoo = Product::factory()->create(['name' => 'Shampoo', 'code' => '6001067004516', 'category_id' => $category->id,
        'base_uom' => 'ml', 'grams_per_unit' => 1000, 'tracking_mode' => Product::TRACK_INDIVIDUAL, 'is_refillable' => true]);
    $this->bottle = ProductPack::query()->create(['external_id' => '11', 'product_id' => $this->shampoo->id, 'package_type' => 'Bottle', 'net_quantity' => 1000, 'is_default' => true]);
    $this->drum = ProductPack::query()->create(['external_id' => '12', 'product_id' => $this->shampoo->id, 'package_type' => 'Drum', 'net_quantity' => 5000]);

    // Counted: nail tips, 500 a pack.
    $this->tips = Product::factory()->create(['name' => 'Nail Tips', 'code' => '6009880000017', 'category_id' => $category->id,
        'base_uom' => 'pcs', 'grams_per_unit' => 500, 'tracking_mode' => Product::TRACK_QUANTITY]);
    $this->tipsPack = ProductPack::query()->create(['external_id' => '51', 'product_id' => $this->tips->id, 'package_type' => 'Pack', 'net_quantity' => 500, 'is_default' => true]);

    ProductWarehouse::query()->delete();
    $this->service = app(StockTrackingService::class);
});

function stockRow(Product $product, Warehouse $warehouse): array
{
    $row = ProductWarehouse::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->first();

    return ['qty' => (int) ($row->qty ?? 0), 'base' => (float) ($row->quantity_base ?? 0)];
}

it('labels each pack with its size and keeps stock in base units', function () {
    $bottles = $this->service->receiveArrival($this->shampoo, $this->hq->id, 2);
    $drums = $this->service->receiveArrival($this->shampoo, $this->hq->id, 1, pack: $this->drum);

    expect($bottles->first())->pack_id->toBe($this->bottle->id)
        ->and((float) $bottles->first()->initial_quantity)->toBe(1000.0)
        ->and((float) $drums->first()->initial_quantity)->toBe(5000.0)
        ->and(stockRow($this->shampoo, $this->hq))->toBe(['qty' => 3, 'base' => 7000.0]);
});

it('counts a QUANTITY-tracked product in packs, without labels', function () {
    $items = $this->service->receiveArrival($this->tips, $this->hq->id, 10);

    expect($items)->toBeEmpty()
        ->and(StockItem::query()->count())->toBe(0)
        ->and(stockRow($this->tips, $this->hq))->toBe(['qty' => 10, 'base' => 5000.0])
        ->and(StockScan::query()->sole())->action->toBe(ScanAction::RECEIVED_STOCK)->quantity->toBe(10);
});

it('sends counted packs with labelled units, and flags packs that did not arrive', function () {
    $bottles = $this->service->receiveArrival($this->shampoo, $this->hq->id, 2);
    $this->service->receiveArrival($this->tips, $this->hq->id, 10);

    $transfer = $this->service->dispatch($this->hq->id, $this->branch->id, $bottles->pluck('id')->all(), null, [$this->tips->id => 4]);
    expect(stockRow($this->tips, $this->hq))->toBe(['qty' => 6, 'base' => 3000.0])
        ->and(stockRow($this->shampoo, $this->hq))->toBe(['qty' => 0, 'base' => 0.0])
        ->and($transfer->total_qty)->toBe(6);

    $line = $transfer->transferDetails()->where('is_counted', true)->sole();
    $this->service->receive($transfer, $bottles->pluck('id')->all(), null, [$line->id => 3]);

    expect($transfer->fresh()->status)->toBe(TransferStatus::DISCREPANCY)
        ->and(stockRow($this->tips, $this->branch))->toBe(['qty' => 3, 'base' => 1500.0])
        ->and(stockRow($this->shampoo, $this->branch))->toBe(['qty' => 2, 'base' => 2000.0])
        ->and(StockScan::query()->where('action', ScanAction::MARKED_MISSING)->sole())->quantity->toBe(1)->product_id->toBe($this->tips->id);

    $dispatch = OutboundTransaction::query()->where('type', Postings::TRANSFER_DISPATCH)->sole()->payload;
    expect($dispatch['lines'])->toHaveCount(2)
        ->and(collect($dispatch['lines'])->firstWhere('item_barcodes', []))->toMatchArray(['quantity_packs' => 4, 'quantity_base' => '2000.000', 'pack_id' => 51])
        ->and(collect($dispatch['lines'])->firstWhere('pack_id', 11))->toMatchArray(['quantity_packs' => 2, 'quantity_base' => '2000.000']);

    $receipt = OutboundTransaction::query()->where('type', Postings::TRANSFER_RECEIPT)->sole()->payload;
    expect($receipt['missing'])->toBe([['product_id' => null, 'pack_id' => 51, 'quantity_packs' => 1, 'quantity_base' => '500.000', 'item_barcodes' => []]]);
});

it('refuses to send more counted packs than the location holds, and puts them back on cancel', function () {
    $this->service->receiveArrival($this->tips, $this->hq->id, 3);

    expect(fn () => $this->service->dispatch($this->hq->id, $this->branch->id, [], null, [$this->tips->id => 4]))
        ->toThrow(RuntimeException::class, 'Only 3 of Nail Tips');

    $transfer = $this->service->dispatch($this->hq->id, $this->branch->id, [], null, [$this->tips->id => 2]);
    $this->service->cancelTransfer($transfer, 'Wrong branch');

    expect(stockRow($this->tips, $this->hq))->toBe(['qty' => 3, 'base' => 1500.0]);
});

it('writes off what is left in an item when it is finished, and reports it', function () {
    $item = $this->service->receiveArrival($this->shampoo, $this->hq->id, 1)->first();
    $this->service->record($item, ScanAction::IN_USE);

    // Services deducted 300 ml (the service scan will do this; here by hand).
    $item->update(['used_quantity' => 300]);
    ProductWarehouse::query()->where('product_id', $this->shampoo->id)->where('warehouse_id', $this->hq->id)->decrement('quantity_base', 300);

    $this->service->record($item->fresh(), ScanAction::RETURNED_FOR_REFILL);

    expect(stockRow($this->shampoo, $this->hq))->toBe(['qty' => 0, 'base' => 0.0])
        ->and($item->fresh()->remainingQuantity())->toBe(0.0)
        ->and((float) StockScan::query()->where('action', ScanAction::RETURNED_FOR_REFILL)->sole()->quantity_base)->toBe(700.0);

    $disposal = OutboundTransaction::query()->where('type', Postings::ITEM_DISPOSAL)->sole()->payload;
    expect($disposal)->toMatchArray(['initial_quantity_base' => '1000.000', 'configured_deductions_base' => '300.000', 'residual_quantity_base' => '700.000']);

    // A refill fills it to its pack size again: a new fill, nothing used yet.
    $this->service->refill($item->fresh());

    expect($item->fresh())->status->toBe(ItemStatus::IN_STOCK)
        ->and($item->fresh()->remainingQuantity())->toBe(1000.0)
        ->and(stockRow($this->shampoo, $this->hq))->toBe(['qty' => 1, 'base' => 1000.0])
        ->and(OutboundTransaction::query()->where('type', Postings::REFILL)->sole()->payload)->toMatchArray(['quantity_base' => '1000.000', 'pack_id' => 11]);
});

it('receives a mixed delivery on screen: a pack size per product, labels only for labelled products', function () {
    Livewire::test(Arrivals::class)
        ->set('warehouseId', $this->hq->id)
        ->call('scanned', '6001067004516')->call('setLine', $this->shampoo->id, 2)
        ->set("packIds.{$this->shampoo->id}", $this->drum->id)
        ->assertSee('10 L')
        ->call('scanned', '6009880000017')->call('setLine', $this->tips->id, 20)
        ->assertSee(['Labelled', 'Counted'])
        ->call('save')
        ->assertSet('flash.type', 'success')
        ->assertSee('20 counted packs added to stock');

    expect(StockItem::query()->count())->toBe(2)
        ->and(StockItem::query()->pluck('pack_id')->unique()->all())->toBe([$this->drum->id])
        ->and(stockRow($this->tips, $this->hq))->toBe(['qty' => 20, 'base' => 10000.0]);
});

it('dispatches and receives counted packs on screen', function () {
    $this->service->receiveArrival($this->tips, $this->hq->id, 5);

    Livewire::test(Dispatch::class)
        ->set('fromWarehouseId', $this->hq->id)
        ->set('toWarehouseId', $this->branch->id)
        ->call('scanned', '6009880000017')->call('scanned', '6009880000017')
        ->assertSet('counted', [$this->tips->id => 2])
        ->call('setCounted', $this->tips->id, 9)
        ->assertSet('counted', [$this->tips->id => 5])
        ->call('dispatchTransfer')
        ->assertRedirect(route('tracking.transfers'));

    $transfer = App\Models\Transfer::query()->sole();
    $line = $transfer->transferDetails()->sole();

    $this->actingAs(User::factory()->create()->assignRole('admin'));
    Livewire::test(Receive::class, ['transfer' => $transfer])
        ->assertSet("countedPacks.{$line->id}", 5)
        ->set("countedPacks.{$line->id}", 5)
        ->call('confirm')
        ->assertRedirect(route('tracking.transfers'));

    expect($transfer->fresh()->status)->toBe(TransferStatus::RECEIVED)
        ->and(stockRow($this->tips, $this->branch))->toBe(['qty' => 5, 'base' => 2500.0]);
});

it('shows amounts the way staff say them', function () {
    expect(Quantity::format(750, 'ml'))->toBe('750 ml')
        ->and(Quantity::format(1500, 'ml'))->toBe('1.5 L')
        ->and(Quantity::format(1800, 'g'))->toBe('1.8 kg')
        ->and(Quantity::format(12, null))->toBe('12 pcs')
        ->and(Quantity::format(2500, 'pcs'))->toBe('2,500 pcs');
});
