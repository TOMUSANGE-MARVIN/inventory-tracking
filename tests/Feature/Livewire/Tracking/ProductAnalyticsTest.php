<?php

declare(strict_types=1);

use App\Enums\ScanAction;
use App\Livewire\Analytics\ProductAnalytics;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockScan;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductHistory;
use App\Services\StockTrackingService;
use Livewire\Livewire;

beforeEach(function () {
    $this->hq = Warehouse::factory()->create(['name' => 'Head Office']);
    $this->kansanga = Warehouse::factory()->create(['name' => 'Kansanga Branch']);
    $this->ntinda = Warehouse::factory()->create(['name' => 'Ntinda Branch']);

    $category = Category::factory()->create();
    $this->shampoo = Product::factory()->create(['name' => 'Shampoo 5L', 'category_id' => $category->id]);
    $this->polish = Product::factory()->create(['name' => 'Gel Polish Red', 'category_id' => $category->id]);
    ProductWarehouse::query()->delete();

    $this->actingAs(User::factory()->create(['name' => 'Grace'])->assignRole('admin'));
    $service = app(StockTrackingService::class);

    // 3 shampoo → Kansanga, one goes missing.
    $this->toKansanga = $service->receiveArrival($this->shampoo, $this->hq->id, 3);
    $transfer = $service->dispatch($this->hq->id, $this->kansanga->id, $this->toKansanga->pluck('id')->all());
    $service->receive($transfer, $this->toKansanga->skip(1)->pluck('id')->all());

    // 2 more shampoo → Ntinda, still on the way.
    $this->toNtinda = $service->receiveArrival($this->shampoo, $this->hq->id, 2);
    $service->dispatch($this->hq->id, $this->ntinda->id, $this->toNtinda->pluck('id')->all());
});

it('lists every unit of the product with its grouped records', function () {
    $history = new ProductHistory((string) $this->shampoo->id, today()->subDay(), today());
    $units = $history->units();

    expect($units->total())->toBe(5);

    $d = $history->details($units->items())[$this->toKansanga->last()->id];
    expect($d['events']->pluck('action')->all())->toContain(ScanAction::RECEIVED_STOCK, ScanAction::DISPATCHED, ScanAction::RECEIVED_TRANSFER)
        ->and($d['events']->firstWhere('action', ScanAction::DISPATCHED))->toMatchArray(['location' => 'Head Office', 'route' => 'Kansanga Branch', 'by' => 'Grace']);

    expect($history->summary())->toMatchArray(['arrived' => 5, 'dispatched' => 5, 'delivered' => 2, 'missing' => 1]);
});

it('filters records by date', function () {
    StockScan::query()->whereIn('stock_item_id', $this->toNtinda->pluck('id'))->update(['created_at' => now()->subMonths(2)]);

    $history = new ProductHistory((string) $this->shampoo->id, today()->subDays(7), today());

    expect($history->units()->total())->toBe(3)
        ->and($history->summary()['arrived'])->toBe(3);
});

it('only shows a branch admin the units that passed through their branch', function () {
    $admin = User::factory()->create()->assignRole('branch-admin');
    $admin->warehouses()->sync([$this->kansanga->id]);
    $this->actingAs($admin);

    $history = new ProductHistory((string) $this->shampoo->id, today()->subDay(), today());

    expect(collect($history->units()->items())->pluck('id')->sort()->values()->all())
        ->toBe($this->toKansanga->pluck('id')->sort()->values()->all());
});

it('renders the page for a picked product, with each unit\'s records and clients', function () {
    $service = app(StockTrackingService::class);
    $served = $this->toKansanga->last()->fresh();
    $service->serveClient($served, 3);

    Livewire::withQueryParams(['product' => $this->shampoo->id])
        ->test(ProductAnalytics::class)
        ->assertOk()
        ->assertSee([$served->code, $this->toNtinda->first()->code, 'Item records', 'Missing on arrival', '3 clients served'])
        ->call('range', 'last_month')
        ->assertDontSee($served->code);
});
