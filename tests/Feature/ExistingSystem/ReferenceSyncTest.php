<?php

declare(strict_types=1);

use App\Models\ExternalStockLevel;
use App\Models\IntegrationSyncState;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\TransferRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\ExistingSystemClient;
use App\Services\ExistingSystem\ExistingSystemException;
use App\Services\ExistingSystem\Page;
use App\Services\ExistingSystem\PostResult;
use App\Services\ExistingSystem\ReferenceSync;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;

it('copies every kind of record from the existing system', function () {
    $results = syncAll();

    expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
        ->and($results['products']->records)->toBe(6)
        ->and(IntegrationSyncState::query()->count())->toBe(count(ReferenceSync::RESOURCES));
});

it('stores Head Office and branches by their location ids', function () {
    syncAll();

    $hq = Warehouse::query()->where('external_id', 'HO')->first();

    expect($hq->is_head_office)->toBeTrue()
        ->and(Warehouse::query()->where('is_head_office', true)->count())->toBe(1)
        ->and(Warehouse::query()->where('external_id', '2')->value('name'))->toBe('Ntinda')
        ->and(app(StockTrackingService::class)->headOffice()->id)->toBe($hq->id);
});

it('stores products with packs, manufacturer barcodes and how they are tracked', function () {
    syncAll();

    $shampoo = Product::query()->where('external_id', '1')->first();
    $relaxer = Product::query()->where('external_id', '3')->first();

    expect($shampoo->category->name)->toBe('Hair care')
        ->and($shampoo->base_uom)->toBe('ml')
        ->and((float) $shampoo->grams_per_unit)->toBe(1000.0)
        ->and((float) $shampoo->reference_price)->toBe(30000.0)
        ->and($shampoo->tracking_mode)->toBe('individual')
        ->and($relaxer->packs)->toHaveCount(2)
        ->and((float) $relaxer->grams_per_unit)->toBe(1800.0) // the default pack
        ->and($relaxer->barcodes->pluck('barcode')->sort()->values()->all())->toBe(['6001234500018', '6001234500025'])
        ->and(Product::query()->where('external_id', '2')->value('is_refillable'))->toBeTrue()
        ->and(Product::query()->where('external_id', '5')->value('tracking_mode'))->toBe('quantity')
        ->and(Product::query()->where('external_id', '6')->value('status'))->toBeFalse();

    // A manufacturer barcode scanned at receiving finds the product.
    expect(app(StockTrackingService::class)->findProduct('6001234500025')?->id)->toBe($relaxer->id);
});

it('stores services with grams per product, flagging grams it cannot read', function () {
    syncAll();

    $wash = Service::query()->where('external_id', '21')->first();
    $old = Service::query()->where('external_id', '24')->first();

    expect($wash->products->mapWithKeys(fn ($p) => [$p->external_id => (float) $p->pivot->grams])->sortKeys()->all())->toBe(['1' => 20.0, '2' => 15.0])
        ->and($old->status)->toBeFalse()
        ->and((bool) $old->products->first()->pivot->invalid_config)->toBeTrue();
});

it('stores users with their location and maps roles only when configured', function () {
    AccessRoles::ensure();
    config(['existing_system.roles' => ['Branch Manager' => 'branch-admin']]);
    syncAll();

    $sarah = User::query()->where('external_id', '102')->first();
    $joan = User::query()->where('external_id', '103')->first();
    $grace = User::query()->where('external_id', '101')->first();

    expect($sarah->hasRole('branch-admin'))->toBeTrue()
        ->and($sarah->warehouses()->pluck('external_id')->all())->toBe(['1'])
        ->and($sarah->email)->toBe('user-102@existing-system.invalid')
        ->and($joan->roles()->count())->toBe(0)
        ->and($grace->warehouses()->pluck('external_id')->all())->toBe(['HO'])
        ->and(User::query()->where('external_id', '105')->first()->status)->toBe(App\Enums\Status::INACTIVE);
});

it('stores suppliers, purchase orders, requisitions, transfers and stock levels', function () {
    syncAll();

    $order = PurchaseOrder::query()->where('external_id', 'PO-2026-0101')->first();
    $requisition = TransferRequest::query()->where('kind', 'requisition')->sole();
    $transfer = TransferRequest::query()->where('kind', 'transfer')->sole();
    $hq = Warehouse::query()->where('external_id', 'HO')->value('id');

    expect(Supplier::query()->where('external_id', '32')->value('is_emergency_supplier'))->toBeTrue()
        ->and($order->supplier_name)->toBe('Beauty Supplies Ltd')
        ->and($order->warehouse_id)->toBe($hq)
        ->and($order->lines)->toHaveCount(3)
        ->and((float) $order->lines->firstWhere('external_id', '501')->quantity)->toBe(24000.0)
        ->and($requisition->from_warehouse_id)->toBeNull()
        ->and($requisition->toWarehouse->external_id)->toBe('1')
        ->and($transfer->from_warehouse_id)->toBe($hq)
        ->and($transfer->toWarehouse->external_id)->toBe('2')
        ->and(ExternalStockLevel::query()->count())->toBe(4)
        ->and((int) ExternalStockLevel::query()->where('warehouse_id', $hq)->max('version'))->toBe(7);
});

it('updates what changed on the next run without duplicating anything', function () {
    syncAll();

    $products = fakeSystem()->records('products');
    $products[0]['name'] = 'Keratin Shampoo 1L (new label)';
    $products[0]['tracking']['manufacturer_barcodes'] = ['6001067009999'];
    fakeSystem()->put('products', $products);

    syncAll();

    $shampoo = Product::query()->where('external_id', '1')->first();
    expect(Product::query()->whereNotNull('external_id')->count())->toBe(6)
        ->and($shampoo->name)->toBe('Keratin Shampoo 1L (new label)')
        ->and($shampoo->barcodes->pluck('barcode')->all())->toBe(['6001067009999'])
        ->and(Warehouse::query()->whereNotNull('external_id')->count())->toBe(4)
        ->and(PurchaseOrder::query()->sole()->lines)->toHaveCount(3);
});

it('skips a record that refers to something unknown and still saves the rest', function () {
    syncAll();
    $services = fakeSystem()->records('services');
    $services[] = ['id' => 99, 'name' => 'Mystery', 'status' => 'ACTIVE', 'product_usage' => [['product_id' => 999, 'quantity_per_service' => '5']]];
    fakeSystem()->put('services', $services);

    $state = app(ReferenceSync::class)->sync('services');

    expect($state->status)->toBe('partial')
        ->and($state->records)->toBe(4)
        ->and($state->error)->toContain('service 99: Unknown product 999.')
        ->and(Service::query()->where('external_id', '99')->exists())->toBeFalse();
});

it('marks a resource failed when the existing system cannot be reached', function () {
    app()->instance(ExistingSystemClient::class, new class implements ExistingSystemClient
    {
        public function list(string $resource, array $query = [], ?string $cursor = null): Page
        {
            throw new ExistingSystemException('The existing system could not be reached: timeout');
        }

        public function post(string $path, array $payload, string $idempotencyKey): PostResult
        {
            throw new LogicException('not used');
        }

        public function get(string $path): array
        {
            throw new LogicException('not used');
        }
    });

    $this->artisan('existing-system:sync', ['resource' => ['branches']])->assertFailed();

    expect(IntegrationSyncState::query()->where('resource', 'branches')->value('status'))->toBe('failed');
});

it('reads every page of a long list', function () {
    config(['existing_system.page_size' => 2]);

    $state = app(ReferenceSync::class)->sync('products');

    expect($state->records)->toBe(6);
});
