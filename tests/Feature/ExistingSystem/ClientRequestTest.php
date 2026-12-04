<?php

declare(strict_types=1);

use App\Livewire\Tracking\ClientRequests as Screen;
use App\Models\ClientRequest;
use App\Models\OutboundTransaction;
use App\Models\StockItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ClientRequests;
use App\Services\TrackingReports;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->grace = User::query()->where('external_id', '101')->first()->assignRole('admin');       // Head Office
    $this->sarah = User::query()->where('external_id', '102')->first()->assignRole('branch-admin'); // Kansanga manager
    $this->peter = User::query()->where('external_id', '104')->first()->assignRole('branch-admin'); // Ntinda manager
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->requests = app(ClientRequests::class);

    $this->actingAs($this->sarah);
});

it('is taken, bought, and handed over when the client pays; never stock, never posted', function () {
    $request = $this->requests->create($this->kansanga->id, 'Amina K.', '0772 123456', 'Gold hoop earrings, small', 1, 45000, 10000);

    expect($request)->status->toBe(ClientRequest::REQUESTED)->client_phone->toBe('+256772123456')
        ->and($request->reference)->toStartWith('CR-')
        ->and($request->balanceDue())->toBe(35000.0);

    $this->requests->order($request, 'Kikuubo Jewels');
    $this->requests->arrived($request->fresh(), 30000);
    $this->requests->collect($request->fresh(), 45000, 'R-881');

    expect($request->fresh())
        ->status->toBe(ClientRequest::COLLECTED)
        ->bought_from->toBe('Kikuubo Jewels')
        ->receipt_no->toBe('R-881')
        ->collected_by->toBe($this->sarah->id)
        ->difference()->toBe(15000.0)
        ->and(StockItem::query()->count())->toBe(0)
        ->and(OutboundTransaction::query()->count())->toBe(0);
});

it('checks each step', function () {
    $headOffice = Warehouse::query()->where('external_id', 'HO')->first();
    $this->actingAs($this->grace);
    expect(fn () => $this->requests->create($headOffice->id, 'A', null, 'Earrings'))->toThrow(RuntimeException::class, 'at a branch');

    $this->actingAs($this->sarah);
    expect(fn () => $this->requests->create($this->kansanga->id, ' ', null, 'Earrings'))->toThrow(RuntimeException::class, 'client\'s name')
        ->and(fn () => $this->requests->create($this->kansanga->id, 'A', null, ' '))->toThrow(RuntimeException::class, 'asked for')
        ->and(fn () => $this->requests->create($this->kansanga->id, 'A', null, 'Earrings', 1, 20000, 25000))->toThrow(RuntimeException::class, 'deposit is more')
        ->and(fn () => $this->requests->create($this->kansanga->id, 'A', '12', 'Earrings'))->toThrow(RuntimeException::class, 'not valid');

    $request = $this->requests->create($this->kansanga->id, 'Amina', null, 'Earrings', 2, null, 5000);
    expect(fn () => $this->requests->arrived($request))->toThrow(RuntimeException::class, 'what the salon paid')
        ->and(fn () => $this->requests->collect($request))->toThrow(ArgumentCountError::class);

    // Bought on the spot: straight to "in", no separate order.
    $this->requests->arrived($request, 18000, 'Owino stall');
    expect(fn () => $this->requests->collect($request->fresh(), 4000))->toThrow(RuntimeException::class, 'less than the deposit');

    // Another branch's manager cannot move it.
    $this->actingAs($this->peter);
    expect(ClientRequests::canManage($request->fresh()))->toBeFalse()
        ->and(fn () => $this->requests->cancel($request->fresh(), 'x'))->toThrow(RuntimeException::class, 'another branch');

    $this->actingAs($this->sarah);
    expect(fn () => $this->requests->cancel($request->fresh(), ' '))->toThrow(RuntimeException::class, 'Say why');
    $this->requests->cancel($request->fresh(), 'Client changed her mind; deposit kept as credit');
    expect(fn () => $this->requests->collect($request->fresh(), 20000))->toThrow(RuntimeException::class, 'already cancelled');
});

it('runs on screen and shows in the report', function () {
    Livewire::test(Screen::class)
        ->set('adding', true)
        ->set('clientName', 'Amina K.')
        ->set('item', 'Silver anklet')
        ->set('quoted', '40,000')
        ->call('save')
        ->assertSet('flash.type', 'success')
        ->assertSee(['Amina K.', 'Silver anklet', 'To buy']);

    $request = ClientRequest::query()->sole();

    Livewire::test(Screen::class)
        ->call('act', $request->id, 'arrived')->set('amount', '28000')->call('confirm')
        ->assertSet('flash.type', 'success')
        ->assertSee('Waiting for the client')
        ->call('act', $request->id, 'collect')
        ->assertSet('amount', '40000')
        ->call('confirm')
        ->assertSet('flash.type', 'success')
        ->set('show', 'done')
        ->assertSee('UGX 40,000');

    [$headings, $rows, $summary] = (new TrackingReports(today(), today()))->table('requests');
    expect($rows->first())->toContain('Amina K.', 'Silver anklet', 'Collected')
        ->and($summary)->toMatchArray(['Requests' => '1', 'Collected' => '1', 'Paid by clients' => 'UGX 40,000', 'Not covered by the client' => 'UGX 0']);

    // Ntinda's manager does not see Kansanga's requests.
    $this->actingAs($this->peter);
    Livewire::test(Screen::class)->set('show', 'done')->assertDontSee('Amina K.');
});
