<?php

declare(strict_types=1);

use App\Livewire\Tracking\EmergencyPurchases as Screen;
use App\Models\EmergencyPurchase;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\SupplierSubmission;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\EmergencyPurchases;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\SupplierSubmissions;
use App\Support\AccessRoles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();
    Storage::fake('local');

    $this->grace = User::query()->where('external_id', '101')->first()->assignRole('admin');       // Head Office
    $this->sarah = User::query()->where('external_id', '102')->first()->assignRole('branch-admin'); // Kansanga manager
    $this->kansanga = Warehouse::query()->where('external_id', '1')->first();
    $this->shampoo = Product::query()->where('external_id', '1')->first(); // reference price 30,000 a bottle
    $this->owino = Supplier::query()->where('external_id', '32')->first();
    $this->purchases = app(EmergencyPurchases::class);

    $this->actingAs($this->sarah);
    $this->request = $this->purchases->request($this->kansanga->id, $this->shampoo, null, 2, 'Ran out during a Saturday rush', 60000);
    Storage::disk('local')->put('receipts/emergency/r1.jpg', 'jpeg');
});

function approveAs(User $user, EmergencyPurchase $purchase, float $max): EmergencyPurchase
{
    test()->actingAs($user);

    return test()->purchases->approve($purchase, $max);
}

it('is approved by someone else, bought by someone other than the approver, then stocked and posted', function () {
    expect(EmergencyPurchases::canApprove($this->request))->toBeFalse()
        ->and(fn () => $this->purchases->approve($this->request, 70000))->toThrow(RuntimeException::class, 'Someone else');

    approveAs($this->grace, $this->request, 70000);
    expect(fn () => $this->purchases->recordPurchase($this->request->fresh(), 64000, 2, ['id' => $this->owino->id], 'receipts/emergency/r1.jpg'))
        ->toThrow(RuntimeException::class, 'someone else must record');

    $this->actingAs($this->sarah);
    $purchase = $this->purchases->recordPurchase($this->request->fresh(), 64000, 2, ['id' => $this->owino->id], 'receipts/emergency/r1.jpg');

    $items = StockItem::query()->where('batch', $purchase->reference)->get();
    $posting = OutboundTransaction::query()->where('type', Postings::EMERGENCY_PURCHASE)->sole();

    expect($purchase->fresh())->status->toBe(EmergencyPurchase::POSTED)->variance()->toBe(4000.0)
        ->and($items)->toHaveCount(2)
        ->and($items->first()->warehouse_id)->toBe($this->kansanga->id)
        ->and(ProductWarehouse::query()->where('product_id', $this->shampoo->id)->where('warehouse_id', $this->kansanga->id)->value('quantity_base'))->toEqual('2000.000')
        ->and($posting->path)->toBe('/v1/emergency-purchases')
        ->and($posting->depends_on_id)->toBeNull()
        ->and($posting->payload)->toMatchArray([
            'module_purchase_id' => $purchase->id, 'branch_id' => 1, 'product_id' => 1, 'pack_id' => 11,
            'quantity_packs' => 2, 'quantity_base' => '2000.000', 'actual_amount' => '64000.00', 'approved_maximum' => '70000.00',
            'supplier_id' => 32, 'supplier_submission_ref' => null, 'missing_receipt' => false,
            'requested_by' => 102, 'approver_user_id' => 101, 'purchaser_user_id' => 102, 'over_limit_approved_by' => null,
        ])
        ->and($posting->payload['item_barcodes'])->toBe($items->pluck('code')->sort()->values()->all());

    // The receipt photo, by its signed link only.
    $this->get($posting->payload['receipt_image_url'])->assertOk();
    $this->get(route('emergency-purchases.receipt', $purchase))->assertForbidden();
});

it('waits for an approver when more was paid than approved', function () {
    approveAs($this->grace, $this->request, 50000);

    $this->actingAs($this->sarah);
    $purchase = $this->purchases->recordPurchase($this->request->fresh(), 64000, 2, ['id' => $this->owino->id], null, true, 'Market stall gives none');

    expect($purchase->status)->toBe(EmergencyPurchase::OVER_LIMIT)
        ->and(StockItem::query()->where('batch', $purchase->reference)->count())->toBe(0)
        ->and(OutboundTransaction::query()->where('type', Postings::EMERGENCY_PURCHASE)->count())->toBe(0)
        ->and(fn () => $this->purchases->approveOverLimit($purchase))->toThrow(RuntimeException::class, 'Someone else');

    $this->actingAs($this->grace);
    $this->purchases->approveOverLimit($purchase->fresh());

    expect($purchase->fresh()->status)->toBe(EmergencyPurchase::POSTED)
        ->and(OutboundTransaction::query()->where('type', Postings::EMERGENCY_PURCHASE)->sole()->payload)
        ->toMatchArray(['over_limit_approved_by' => 101, 'missing_receipt' => true, 'missing_receipt_reason' => 'Market stall gives none', 'receipt_image_url' => null]);
});

it('submits a new supplier first, and picks up the id their system gives it', function () {
    approveAs($this->grace, $this->request, 70000);
    $this->actingAs($this->sarah);

    expect(fn () => $this->purchases->recordPurchase($this->request->fresh(), 60000, 2, ['name' => 'owino market – STALL 14'], 'receipts/emergency/r1.jpg'))
        ->toThrow(RuntimeException::class, 'already a supplier')
        ->and(fn () => $this->purchases->recordPurchase($this->request->fresh(), 60000, 2, ['name' => 'Mama Rose Cosmetics', 'phone' => '12'], 'receipts/emergency/r1.jpg'))
        ->toThrow(RuntimeException::class, 'not valid');

    $purchase = $this->purchases->recordPurchase($this->request->fresh(), 60000, 2, ['name' => 'Mama Rose Cosmetics', 'phone' => '0772 123456'], 'receipts/emergency/r1.jpg');

    $submission = SupplierSubmission::query()->sole();
    $submitted = OutboundTransaction::query()->where('type', Postings::SUPPLIER_SUBMISSION)->sole();
    $posting = OutboundTransaction::query()->where('type', Postings::EMERGENCY_PURCHASE)->sole();

    expect($submission)->phone->toBe('+256772123456')->normalised_name->toBe('mama rose cosmetics')
        ->and($submitted->payload)->toMatchArray(['module_supplier_ref' => $submission->reference, 'name' => 'Mama Rose Cosmetics', 'phone' => '+256772123456', 'branch_id' => 1])
        ->and($posting->depends_on_id)->toBe($submitted->id)
        ->and($posting->payload)->toMatchArray(['supplier_id' => null, 'supplier_submission_ref' => $submission->reference]);

    // Sent, then their answer: a new supplier with its id.
    app(OutboundSender::class)->sendDue();
    expect(app(SupplierSubmissions::class)->refresh())->toBe(1);

    $supplier = Supplier::query()->where('name', 'Mama Rose Cosmetics')->sole();
    expect($submission->fresh())->status->toBe(SupplierSubmission::CREATED)->supplier_id->toBe($supplier->id)
        ->and($supplier->external_id)->not->toBeNull()
        ->and($purchase->fresh()->supplier_id)->toBe($supplier->id);
});

it('keeps a submission open while Finance checks it', function () {
    $this->actingAs($this->sarah);
    $submission = app(SupplierSubmissions::class)->submit('Kikuubo Hair Hub', null, '1009988776', $this->kansanga->id);
    app(OutboundSender::class)->sendDue();

    $reference = $submission->posting()->es_reference;
    fakeSystem()->getAnswers["/v1/supplier-submissions/{$reference}"] = ['status' => 'PENDING_REVIEW'];

    expect(app(SupplierSubmissions::class)->refresh())->toBe(0)
        ->and($submission->fresh()->status)->toBe(SupplierSubmission::PENDING_REVIEW)
        // Submitting the same name again reuses it.
        ->and(app(SupplierSubmissions::class)->submit('Kikuubo hair-hub', null, null, $this->kansanga->id)->id)->toBe($submission->id);
});

it('checks the request and the purchase', function () {
    $headOffice = Warehouse::query()->where('external_id', 'HO')->first();
    $this->actingAs($this->grace);

    expect(fn () => $this->purchases->request($headOffice->id, $this->shampoo, null, 1, 'x'))->toThrow(RuntimeException::class, 'purchase orders')
        ->and(fn () => $this->purchases->request($this->kansanga->id, $this->shampoo, null, 1, ' '))->toThrow(RuntimeException::class, 'Say why')
        ->and(fn () => $this->purchases->approve($this->request, 0))->toThrow(RuntimeException::class, 'most that may be spent');

    approveAs($this->grace, $this->request, 70000);
    $this->actingAs($this->sarah);

    expect(fn () => $this->purchases->recordPurchase($this->request->fresh(), 0, 2, ['id' => $this->owino->id], 'r.jpg'))->toThrow(RuntimeException::class, 'amount actually paid')
        ->and(fn () => $this->purchases->recordPurchase($this->request->fresh(), 100, 2, ['id' => $this->owino->id], null))->toThrow(RuntimeException::class, 'photo of the receipt')
        ->and(fn () => $this->purchases->recordPurchase($this->request->fresh(), 100, 2, ['id' => $this->owino->id], null, true))->toThrow(RuntimeException::class, 'why there is no receipt')
        ->and(fn () => $this->purchases->recordPurchase($this->request->fresh(), 100, 2, [], 'r.jpg'))->toThrow(RuntimeException::class, 'Pick the supplier')
        ->and($this->request->fresh()->status)->toBe(EmergencyPurchase::APPROVED);
});

it('runs on screen: request, approve, buy with a receipt photo, print labels', function () {
    Livewire::test(Screen::class)
        ->set('requesting', true)
        ->call('scanned', '6001067004516')
        ->assertSet('productId', $this->shampoo->id)
        ->set('packs', 1)
        ->set('reason', 'Last bottle broke')
        ->call('submitRequest')
        ->assertSet('flash.type', 'success');

    $new = EmergencyPurchase::query()->latest('id')->first();

    $this->actingAs($this->grace);
    Livewire::test(Screen::class)
        ->call('act', $new->id, 'approve')->set('amount', '35000')->call('confirm')
        ->assertSet('flash.type', 'success');

    $this->actingAs($this->sarah);
    Livewire::test(Screen::class)
        ->call('act', $new->id, 'buy')
        ->set('amount', '31000')
        ->set('supplierId', $this->owino->id)
        ->set('receipt', UploadedFile::fake()->image('receipt.jpg'))
        ->call('confirm')
        ->assertSet('flash.type', 'success')
        ->assertSee(['in stock at Kansanga', 'Print labels']);

    expect($new->fresh())->status->toBe(EmergencyPurchase::POSTED)->receipt_path->toStartWith('receipts/emergency/')
        ->and(Storage::disk('local')->exists($new->fresh()->receipt_path))->toBeTrue();
});
