<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Livewire\Tracking\Arrivals;
use App\Livewire\Tracking\Dispatch;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockItem;
use App\Models\User;
use App\Models\Warehouse;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create()->assignRole('admin'));

    $this->hq = Warehouse::factory()->create(['name' => 'Head Office']);
    $this->branch = Warehouse::factory()->create(['name' => 'Kansanga Branch']);

    $category = Category::factory()->create();
    $this->shampoo = Product::factory()->create(['code' => '6001067004516', 'category_id' => $category->id]);
    $this->polish = Product::factory()->create(['code' => '8809557560041', 'category_id' => $category->id]);
    ProductWarehouse::query()->delete();
});

it('labels every unit of a delivery with its own barcode', function () {
    Livewire::test(Arrivals::class)
        ->set('warehouseId', $this->hq->id)
        ->call('scanned', '6001067004516')->call('scanned', '6001067004516')
        ->call('scanned', '8809557560041')
        ->call('save')
        ->assertSet('flash.type', 'success')
        ->assertSee('Labels for this delivery');

    $items = StockItem::query()->get();

    expect($items)->toHaveCount(3)
        ->and($items->where('product_id', $this->shampoo->id))->toHaveCount(2)
        ->and($items->every(fn ($i) => str_starts_with($i->code, 'SP-') && $i->status === ItemStatus::IN_STOCK && $i->warehouse_id === $this->hq->id))->toBeTrue()
        ->and((int) ProductWarehouse::query()->where('product_id', $this->shampoo->id)->where('warehouse_id', $this->hq->id)->value('qty'))->toBe(2);
});

it('adds a scanned product with quantity 1 and only the quantity is adjusted after that', function () {
    Livewire::test(Arrivals::class)->set('warehouseId', $this->hq->id)
        ->call('scanned', '6001067004516')
        ->assertSet('lines', [$this->shampoo->id => 1])
        ->assertSet('lastProductId', $this->shampoo->id)
        ->call('scanned', '8809557560041')
        ->call('setLine', $this->shampoo->id, 12)
        ->call('setLine', $this->polish->id, 0)
        ->assertSet('lines', [$this->shampoo->id => 12]);
});

it('dispatches units scanned one by one, and refuses the product barcode', function () {
    Livewire::test(Arrivals::class)->set('warehouseId', $this->hq->id)
        ->call('scanned', '6001067004516')->call('setLine', $this->shampoo->id, 2)->call('save');
    $codes = StockItem::query()->orderBy('id')->pluck('code');

    Livewire::test(Dispatch::class)
        ->set('fromWarehouseId', $this->hq->id)
        ->set('toWarehouseId', $this->branch->id)
        ->call('scanned', '6001067004516')
        ->assertSet('flash.type', 'error')
        ->call('scanned', $codes[0])
        ->call('dispatchTransfer')
        ->assertRedirect(route('tracking.transfers'));

    expect(StockItem::query()->where('code', $codes[0])->first()->status)->toBe(ItemStatus::IN_TRANSIT)
        ->and(StockItem::query()->where('code', $codes[1])->first()->status)->toBe(ItemStatus::IN_STOCK);
});
