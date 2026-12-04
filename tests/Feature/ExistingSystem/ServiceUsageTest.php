<?php

declare(strict_types=1);

use App\Enums\ItemStatus;
use App\Enums\ScanAction;
use App\Livewire\Tracking\Station;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\ServiceLine;
use App\Models\ServiceUsage;
use App\Models\StockScan;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\ExistingSystemException;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\ServiceLines;
use App\Services\ServiceUsages;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->actingAs(User::query()->where('external_id', '101')->first()->assignRole('admin'));
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->ntinda = Warehouse::query()->where('external_id', '2')->first();
    $this->tracking = app(StockTrackingService::class);
    $this->usages = app(ServiceUsages::class);

    app(ServiceLines::class)->refresh($this->kansanga, force: true);
    $this->wash = ServiceLine::query()->where('external_id', '9001')->first();    // Wash & Blow-dry: 20 ml shampoo, 15 ml conditioner
    $this->relaxer = ServiceLine::query()->where('external_id', '9002')->first(); // Relaxer: 150 g relaxer

    $this->shampoo = Product::query()->where('external_id', '1')->first();
    [$this->bottle, $this->bottle2] = $this->tracking->receiveArrival($this->shampoo, $this->kansanga->id, 2)->all();
});

function shampooAtKansanga(): array
{
    $row = ProductWarehouse::query()->where('product_id', test()->shampoo->id)->where('warehouse_id', test()->kansanga->id)->first();

    return ['qty' => (int) $row->qty, 'base' => (float) $row->quantity_base];
}

it('lists the branch\'s open bookings and closes those no longer listed', function () {
    expect(ServiceLine::query()->open()->where('warehouse_id', $this->kansanga->id)->pluck('booking_number')->sort()->values()->all())->toBe(['BK-55012', 'BK-55013'])
        ->and($this->wash)->service->name->toBe('Wash & Blow-dry')->staff->name->toBe('Joan Atim');

    fakeSystem()->put('service-transactions', [fakeSystem()->records('service-transactions')[0]]);
    app(ServiceLines::class)->refresh($this->kansanga, force: true);
    expect($this->relaxer->fresh()->is_open)->toBeFalse()->and($this->wash->fresh()->is_open)->toBeTrue();

    // Their system out of reach: the last copy stays.
    fakeSystem()->listFailure = new ExistingSystemException('HTTP 503', 503);
    expect(app(ServiceLines::class)->refresh($this->kansanga, force: true))->toContain('503')
        ->and($this->wash->fresh()->is_open)->toBeTrue();
});

it('deducts the service\'s amount from the item and the branch, and posts one event', function () {
    $usage = $this->usages->record($this->wash, $this->bottle);

    $posting = OutboundTransaction::query()->where('type', Postings::SERVICE_USAGE)->sole();

    expect($this->bottle->fresh())->status->toBe(ItemStatus::IN_USE)->used_quantity->toEqual('20.000')
        ->and(shampooAtKansanga())->toBe(['qty' => 2, 'base' => 1980.0])
        ->and(StockScan::query()->whereKey($usage->stock_scan_id)->value('action'))->toBe(ScanAction::SERVED_CLIENT)
        ->and($posting->path)->toBe('/v1/service-usage-events')
        ->and($posting->payload)->toMatchArray([
            'module_usage_id' => $usage->id, 'service_line_id' => 9001, 'booking_number' => 'BK-55012', 'branch_id' => 1,
            'item_barcode' => $this->bottle->code, 'product_id' => 1, 'pack_id' => 11,
            'service_quantity_base' => '20.000', 'quantity_base' => '20.000', 'allocation_group_size' => 1,
            'staff_employee_id' => 7, 'actor_user_id' => 101,
        ]);
});

it('splits the amount between items of the same product on one booking', function () {
    $this->usages->record($this->wash, $this->bottle);
    $second = $this->usages->record($this->wash, $this->bottle2);

    expect((float) $this->bottle->fresh()->used_quantity)->toBe(10.0)
        ->and((float) $this->bottle2->fresh()->used_quantity)->toBe(10.0)
        ->and(shampooAtKansanga()['base'])->toBe(1980.0)
        ->and(OutboundTransaction::query()->where('type', Postings::SERVICE_USAGE)->where('natural_key', (string) $second->id)->value('payload'))
        ->toMatchArray(['quantity_base' => '10.000', 'service_quantity_base' => '20.000', 'allocation_group_size' => 2]);
});

it('refuses what their system would refuse', function () {
    $this->usages->record($this->wash, $this->bottle);

    $elsewhere = $this->tracking->receiveArrival($this->shampoo, $this->ntinda->id, 1)->first();
    $this->wash->update(['is_open' => true]);

    expect(fn () => $this->usages->record($this->wash, $this->bottle->fresh()))->toThrow(RuntimeException::class, 'already been scanned for this service')
        ->and(fn () => $this->usages->record($this->relaxer, $this->bottle2))->toThrow(RuntimeException::class, 'not set up for Relaxer Treatment')
        ->and(fn () => $this->usages->record($this->wash, $elsewhere))->toThrow(RuntimeException::class, 'not at the branch of this booking');

    $this->wash->update(['is_open' => false]);
    expect(fn () => $this->usages->record($this->wash, $this->bottle2))->toThrow(RuntimeException::class, 'no longer open')
        ->and(ServiceUsage::query()->count())->toBe(1);
});

it('reverses a usage with a reason, after the event it undoes', function () {
    $usage = $this->usages->record($this->wash, $this->bottle);

    $worker = User::factory()->create()->assignRole('worker');
    $worker->warehouses()->sync([$this->kansanga->id]);
    $this->actingAs($worker);
    expect(fn () => $this->usages->reverse($usage, 'Cancelled'))->toThrow(RuntimeException::class, 'branch admin');

    $this->actingAs(User::query()->where('external_id', '101')->first());
    expect(fn () => $this->usages->reverse($usage, ' '))->toThrow(RuntimeException::class, 'Say why');

    $this->usages->reverse($usage, 'Client left before the wash');

    expect($usage->fresh())->status->toBe(ServiceUsage::REVERSED)->stock_scan_id->toBeNull()
        ->and((float) $this->bottle->fresh()->used_quantity)->toBe(0.0)
        ->and(shampooAtKansanga()['base'])->toBe(2000.0)
        ->and(StockScan::query()->where('stock_item_id', $this->bottle->id)->where('action', ScanAction::SERVED_CLIENT)->count())->toBe(0)
        ->and(fn () => $this->usages->reverse($usage->fresh(), 'again'))->toThrow(RuntimeException::class, 'already been reversed');

    app(OutboundSender::class)->sendDue();

    $event = OutboundTransaction::query()->where('type', Postings::SERVICE_USAGE)->sole();
    $reversal = OutboundTransaction::query()->where('type', Postings::SERVICE_USAGE_REVERSAL)->sole();
    expect($reversal->depends_on_id)->toBe($event->id)
        ->and($reversal->status)->toBe(OutboundTransaction::ACCEPTED)
        ->and(collect(fakeSystem()->posted)->last()['path'])->toBe("/v1/service-usage-events/{$event->es_reference}/reversal")
        ->and($reversal->payload)->toMatchArray(['reason' => 'Client left before the wash', 'approver_user_id' => 101]);
});

it('writes off only what services did not use when the item is finished', function () {
    $this->usages->record($this->wash, $this->bottle);

    // 98% left after a service was recorded on it: checked first, then finished with a reason.
    expect(fn () => $this->tracking->finish($this->bottle->fresh()))->toThrow(App\Exceptions\LeftoverAboveTolerance::class, 'should still have 980 ml');
    $this->tracking->finish($this->bottle->fresh(), reason: 'Bottle cracked', leftoverConfirmed: true);

    expect(shampooAtKansanga())->toBe(['qty' => 1, 'base' => 1000.0])
        ->and(OutboundTransaction::query()->where('type', Postings::ITEM_DISPOSAL)->sole()->payload)
        ->toMatchArray(['configured_deductions_base' => '20.000', 'residual_quantity_base' => '980.000', 'customers_served' => 1, 'reason' => 'Bottle cracked']);
});

it('scans against a booking at the station; without one picked, asks for it', function () {
    $worker = User::factory()->create(['employee_id' => '7'])->assignRole('worker');
    $worker->warehouses()->sync([$this->kansanga->id]);
    $this->actingAs($worker);

    Livewire::test(Station::class)
        ->assertSee(['BK-55012', 'Wash & Blow-dry', 'BK-55013'])
        ->call('scanned', $this->bottle->code)
        ->assertSet('flash.type', 'error')
        ->assertSee('Pick the client')
        ->call('pickLine', $this->wash->id)
        ->call('scanned', $this->bottle->code)
        ->assertSet('flash.type', 'success')
        ->assertSee('used on Wash & Blow-dry (booking BK-55012): 20 ml')
        ->call('scanned', $this->bottle->code)
        ->assertSee('already been scanned for this service')
        ->call('undo')
        ->assertSee('A branch admin can reverse it');

    expect(ServiceUsage::query()->posted()->count())->toBe(1);
});
