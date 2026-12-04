<?php

declare(strict_types=1);

use App\Livewire\Tracking\Reports;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\EmergencyPurchases;
use App\Services\StockTrackingService;
use App\Services\TrackingReports;
use App\Support\AccessRoles;
use Illuminate\Auth\Events\Login;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->grace = User::query()->where('external_id', '101')->first()->assignRole('admin');
    $this->sarah = User::query()->where('external_id', '102')->first()->assignRole('branch-admin'); // Kansanga
    $this->peter = User::query()->where('external_id', '104')->first()->assignRole('branch-admin'); // Ntinda
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->ntinda = Warehouse::query()->where('external_id', '2')->first();
    $this->shampoo = Product::query()->where('external_id', '1')->first();
    $this->tracking = app(StockTrackingService::class);
});

it('logs scans, transfers and decisions with who, where and the change', function () {
    $this->actingAs($this->grace);
    [$a, $b] = $this->tracking->receiveArrival($this->shampoo, $this->hq->id, 2)->all();
    $transfer = $this->tracking->dispatch($this->hq->id, $this->kansanga->id, [$a->id, $b->id]);

    $this->actingAs($this->sarah);
    $this->tracking->receive($transfer->fresh(), [$a->id, $b->id]);
    $purchase = app(EmergencyPurchases::class)->request($this->kansanga->id, $this->shampoo, null, 1, 'Ran out');

    $this->actingAs($this->grace);
    app(EmergencyPurchases::class)->approve($purchase, 40000);

    $log = ActivityLog::query()->oldest('id')->get();
    $received = $log->firstWhere('action', 'scan.received_stock');
    $dispatched = $log->firstWhere('action', 'transfer.dispatched');
    $arrived = $log->firstWhere('action', 'transfer.received');
    $approved = $log->firstWhere('action', 'emergency_purchase.approved');

    expect($log->where('action', 'scan.received_stock'))->toHaveCount(2)
        ->and($received)->user_id->toBe($this->grace->id)->warehouse_id->toBe($this->hq->id)->reference->toBe($a->code)
        ->and($received->description)->toBe("Arrived – new stock: {$a->code} (Keratin Shampoo 1L)")
        ->and($dispatched)->warehouse_id->toBe($this->hq->id)->reference->toBe($transfer->reference)
        ->and($arrived)->warehouse_id->toBe($this->kansanga->id)->user_id->toBe($this->sarah->id)
        ->and($approved)->user_id->toBe($this->grace->id)->warehouse_id->toBe($this->kansanga->id)
        ->and($approved->before)->toMatchArray(['status' => 'requested'])
        ->and($approved->after)->toMatchArray(['status' => 'approved', 'approved_by' => $this->grace->id])
        ->and($approved->description)->toContain($purchase->reference);
});

it('logs sign-ins and team changes, and is never changed or deleted', function () {
    event(new Login('web', $this->sarah, false));
    $entry = ActivityLog::query()->where('action', 'auth.login')->sole();

    expect($entry->user_id)->toBe($this->sarah->id)
        ->and(fn () => $entry->update(['description' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class);

    $this->actingAs($this->grace);
    Livewire::test(App\Livewire\Team\Index::class)
        ->call('toggleActive', $this->peter->id);
    expect(ActivityLog::query()->where('action', 'user.deactivated')->sole()->description)->toContain($this->peter->name);
});

it('shows branch admins their branches and their own actions; Head Office sees everything', function () {
    $this->actingAs($this->grace);
    $this->tracking->receiveArrival($this->shampoo, $this->kansanga->id, 1);
    $this->tracking->receiveArrival($this->shampoo, $this->ntinda->id, 1);
    event(new Login('web', $this->grace, false));
    event(new Login('web', $this->sarah, false));

    $this->actingAs($this->sarah);
    $mine = (new TrackingReports(today(), today()))->activityQuery()->get();
    expect($mine->pluck('warehouse_id')->filter()->unique()->values()->all())->toBe([$this->kansanga->id])
        ->and($mine->where('action', 'auth.login')->pluck('user_id')->all())->toBe([$this->sarah->id]);

    $this->actingAs($this->grace);
    $all = new TrackingReports(today(), today());
    // Also logged: Ntinda's one bottle is below the product's re-order level (their system reports no level there).
    expect($all->activityQuery()->count())->toBe(5)
        ->and($all->activityQuery('stock_alert')->sole()->warehouse_id)->toBe($this->ntinda->id)
        ->and($all->activityQuery('auth')->count())->toBe(2)
        ->and($all->activitySummary()->only(['scan', 'auth'])->all())->toBe(['scan' => 2, 'auth' => 2]);

    Livewire::test(Reports::class)
        ->set('tab', 'activity')
        ->assertSee(['Sign-ins · 2', 'Arrived – new stock', 'Signed in', $this->sarah->name])
        ->set('action', 'auth')
        ->assertDontSee('Arrived – new stock');
});

it('exports every report to Excel and PDF', function () {
    $this->actingAs($this->grace);
    $this->tracking->receiveArrival($this->shampoo, $this->kansanga->id, 1);

    foreach (array_keys(TrackingReports::TITLES) as $tab) {
        $this->get(route('tracking.reports.export', ['tab' => $tab, 'format' => 'xlsx']))->assertOk();
        Livewire::test(Reports::class)->set('tab', $tab)->assertOk();
    }
    $this->get(route('tracking.reports.export', ['tab' => 'activity', 'format' => 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});
