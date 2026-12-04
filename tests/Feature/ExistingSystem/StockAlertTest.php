<?php

declare(strict_types=1);

use App\Enums\ScanAction;
use App\Mail\LowStockAlert;
use App\Mail\LowStockSummary;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockAlert;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockAlerts;
use App\Services\StockTrackingService;
use App\Support\AccessRoles;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    Mail::fake();
    config(['tracking.low_stock.recipients' => ['lisa@sparkle.test']]);
    syncAll(); // official levels: Kansanga shampoo 2,450 ml (minimum 3,000); Ntinda relaxer 1,650 g (minimum 1,800)

    $this->grace = User::query()->where('external_id', '101')->first()->assignRole('admin');
    $this->sarah = User::query()->where('external_id', '102')->first()->assignRole('branch-admin');
    $this->grace->update(['email' => 'grace@sparkle.test']);
    $this->sarah->update(['email' => 'sarah@sparkle.test']); // Peter (Ntinda) keeps the placeholder address: never emailed
    User::query()->where('external_id', '104')->first()->assignRole('branch-admin');

    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->ntinda = Warehouse::query()->where('external_id', '2')->first();
    $this->shampoo = Product::query()->where('external_id', '1')->first();
    $this->relaxer = Product::query()->where('external_id', '3')->first();
    $this->tracking = app(StockTrackingService::class);
    $this->alerts = app(StockAlerts::class);
});

function openAlert(Warehouse $w, Product $p): ?StockAlert
{
    return StockAlert::query()->open()->where('warehouse_id', $w->id)->where('product_id', $p->id)->first();
}

it('raises an alert at the minimum and emails that location once', function () {
    expect($this->alerts->check())->toBe(['raised' => 2, 'cleared' => 0])
        ->and(openAlert($this->kansanga, $this->shampoo))->level_base->toEqual('2450.000')->minimum_base->toEqual('3000.000')->minimum_source->toBe(StockAlert::FROM_EXISTING_SYSTEM)
        ->and(openAlert($this->hq, $this->shampoo))->toBeNull(); // 36 L against 10 L

    Mail::assertQueued(LowStockAlert::class, fn ($m) => $m->warehouse->is($this->kansanga)
        && $m->hasTo('sarah@sparkle.test') && $m->hasTo('grace@sparkle.test') && $m->hasTo('lisa@sparkle.test')
        && $m->alerts->pluck('product_id')->all() === [$this->shampoo->id]);
    Mail::assertQueued(LowStockAlert::class, fn ($m) => $m->warehouse->is($this->ntinda) && ! $m->hasTo('sarah@sparkle.test'));
    Mail::assertQueued(LowStockAlert::class, 2);

    // Still low: no second email.
    expect($this->alerts->check())->toBe(['raised' => 0, 'cleared' => 0]);
    Mail::assertQueued(LowStockAlert::class, 2);
});

it('follows the module\'s own scans between reads of the official level', function () {
    $this->alerts->check();
    $this->actingAs($this->grace);

    // A bottle arrives at Kansanga: 2,450 + 1,000 is above the minimum, cleared straight away.
    [$bottle] = $this->tracking->receiveArrival($this->shampoo, $this->kansanga->id, 1)->all();
    expect(openAlert($this->kansanga, $this->shampoo))->toBeNull()
        ->and(StockAlert::query()->where('warehouse_id', $this->kansanga->id)->sole())->cleared_level_base->toEqual('3450.000');

    // 500 ml used on clients: 2,950 is at the minimum again, and the branch hears at once.
    $this->tracking->record($bottle, ScanAction::IN_USE);
    $this->tracking->removeStock($this->shampoo->id, $this->kansanga->id, 0, 500);
    expect(openAlert($this->kansanga, $this->shampoo))->level_base->toEqual('2950.000');
    Mail::assertQueued(LowStockAlert::class, fn ($m) => $m->warehouse->is($this->kansanga) && $m->alerts->first()->level_base == 2950);

    // Their next read already includes all that: the level is theirs again, not counted twice.
    $levels = fakeSystem()->records('stock-levels');
    $levels[2]['quantity_base_units'] = '2950.000';
    fakeSystem()->put('stock-levels', $levels);
    syncAll();
    expect($this->alerts->levels([$this->kansanga->id], [$this->shampoo->id])->sole()['level'])->toBe(2950.0)
        ->and($this->alerts->check())->toBe(['raised' => 0, 'cleared' => 0])
        ->and(ActivityLog::query()->where('action', 'stock_alert.raised')->count())->toBe(3)
        ->and(ActivityLog::query()->where('action', 'stock_alert.cleared')->value('description'))->toContain('Keratin Shampoo 1L');
});

it('uses the product\'s re-order level where their system reports no level, and clears when a minimum is dropped', function () {
    $tips = Product::query()->where('external_id', '5')->first();
    $tips->update(['reorder_level' => 500]);
    $this->actingAs($this->grace);
    $this->tracking->addStock($tips->id, $this->kansanga->id, 3, 300);

    expect(openAlert($this->kansanga, $tips))->minimum_source->toBe(StockAlert::FROM_PRODUCT)->level_base->toEqual('300.000');

    $tips->update(['reorder_level' => null]);
    $this->alerts->check();
    expect(openAlert($this->kansanga, $tips))->toBeNull();
});

it('sends a daily summary: everything to Head Office, each branch its own', function () {
    $this->alerts->check();
    expect($this->alerts->sendSummary())->toBe(4); // Lisa, Grace, Sarah, and the base app's seeded super admin

    Mail::assertQueued(LowStockSummary::class, fn ($m) => $m->hasTo('lisa@sparkle.test') && $m->alerts->count() === 2);
    Mail::assertQueued(LowStockSummary::class, fn ($m) => $m->hasTo('grace@sparkle.test') && $m->alerts->count() === 2);
    Mail::assertQueued(LowStockSummary::class, fn ($m) => $m->hasTo('sarah@sparkle.test') && $m->alerts->pluck('warehouse_id')->unique()->all() === [$this->kansanga->id]);

    $html = (new LowStockSummary(StockAlert::query()->with('product', 'warehouse')->get()))->render();
    expect($html)->toContain('Kansanga')->toContain('Keratin Shampoo 1L')->toContain('2.45 L')->toContain('3 L');
});

it('shows on the dashboard, in the bell and in the low-stock report', function () {
    $this->alerts->check();
    $this->actingAs($this->sarah);

    Livewire::test(App\Livewire\Tracking\Overview::class)->assertViewHas('lowStock', 1);
    $this->get(route('dashboard'))->assertOk()->assertSee('2.45 L')->assertDontSee('1.65 kg'); // the bell: Kansanga's, not Ntinda's

    Livewire::test(App\Livewire\Tracking\Reports::class, ['tab' => 'alerts'])
        ->set('tab', 'alerts')
        ->assertSee(['Low now', 'Keratin Shampoo 1L', 'Still low', 'Existing system'])
        ->assertDontSee('Hair Relaxer');

    $this->get(route('tracking.reports.export', ['tab' => 'alerts', 'format' => 'xlsx']))->assertOk();
});
