<?php

declare(strict_types=1);

use App\Livewire\Tracking\PurchaseOrders;
use App\Models\GoodsReceipt;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\PurchaseOrder;
use App\Models\StockItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExistingSystem\OutboundSender;
use App\Services\ExistingSystem\Postings;
use App\Services\GoodsReceiving;
use App\Support\AccessRoles;
use Livewire\Livewire;

beforeEach(function () {
    AccessRoles::ensure();
    syncAll();

    $this->actingAs(User::query()->where('external_id', '101')->first()->assignRole('admin'));
    $this->hq = Warehouse::query()->where('external_id', 'HO')->first();
    $this->order = PurchaseOrder::query()->where('external_id', 'PO-2026-0101')->first();
    $this->line = fn (string $externalId) => $this->order->lines()->where('external_id', $externalId)->first();
    $this->receiving = app(GoodsReceiving::class);
});

function stockAtHo(string $productExternalId): array
{
    $product = Product::query()->where('external_id', $productExternalId)->first();
    $row = ProductWarehouse::query()->where('product_id', $product->id)->where('warehouse_id', test()->hq->id)->first();

    return ['qty' => (int) ($row->qty ?? 0), 'base' => (float) ($row->quantity_base ?? 0)];
}

it('receives a delivery against the order: labels, counted packs, rejects, and one posting', function () {
    $receipt = $this->receiving->receive($this->order, [
        ($this->line)('501')->id => ['delivered' => 10, 'rejected' => 1, 'reason' => 'Damaged in transit'],
        ($this->line)('503')->id => ['delivered' => 10],
    ], 'DN-4471');

    // 9 shampoo bottles labelled at Head Office, 10 packs of nail tips counted; the damaged one is not stock.
    $items = StockItem::query()->where('goods_receipt_line_id', $receipt->lines()->where('po_line_external_id', '501')->value('id'))->get();
    expect($items)->toHaveCount(9)
        ->and($items->first()->warehouse_id)->toBe($this->hq->id)
        ->and($items->first()->batch)->toBe($receipt->reference)
        ->and(stockAtHo('1'))->toBe(['qty' => 9, 'base' => 9000.0])
        ->and(stockAtHo('5'))->toBe(['qty' => 10, 'base' => 1000.0])
        ->and(($this->line)('501')->outstandingPacks())->toBe(15.0)
        ->and(($this->line)('503')->outstandingPacks())->toBe(0.0)
        ->and($this->order->fresh()->status)->toBe(PurchaseOrder::PARTIALLY_RECEIVED);

    $payload = OutboundTransaction::query()->where('type', Postings::GOODS_RECEIPT)->sole();
    expect($payload->path)->toBe('/v1/goods-receipts')
        ->and($payload->natural_key)->toBe((string) $receipt->id)
        ->and($payload->payload)->toMatchArray(['module_receipt_id' => $receipt->id, 'order_number' => 'PO-2026-0101', 'supplier_id' => 31, 'location' => 'HEAD_OFFICE', 'delivery_note' => 'DN-4471', 'actor_user_id' => 101]);

    [$shampoo, $tips] = $payload->payload['lines'];
    expect($shampoo)->toMatchArray([
        'line_id' => 501, 'product_id' => 1, 'pack_id' => 11,
        'delivered_packs' => '10.000', 'accepted_packs' => '9.000', 'rejected_packs' => '1.000', 'rejection_reason' => 'Damaged in transit',
        'accepted_base_quantity' => '9000.000', 'unit_cost_per_pack' => '28000.00', 'over_delivery_approved' => false,
        'barcodes_generated' => 9, 'single_use_quantity' => '0.000',
    ])->and($shampoo['item_barcodes'])->toHaveCount(9)
        ->and($tips)->toMatchArray(['line_id' => 503, 'accepted_packs' => '10.000', 'accepted_base_quantity' => '1000.000', 'barcodes_generated' => 0, 'single_use_quantity' => '10.000', 'item_barcodes' => []]);
});

it('marks the order received once nothing is outstanding', function () {
    $this->receiving->receive($this->order, [
        ($this->line)('501')->id => ['delivered' => 24],
        ($this->line)('502')->id => ['delivered' => 1],
        ($this->line)('503')->id => ['delivered' => 10],
    ]);

    expect($this->order->fresh()->status)->toBe(PurchaseOrder::RECEIVED)
        ->and(fn () => $this->receiving->receive($this->order->fresh(), [($this->line)('501')->id => ['delivered' => 1]]))
        ->toThrow(RuntimeException::class, 'cannot be received against');
});

it('needs a reason for rejected packs and approval for an over-delivery', function () {
    $line = ($this->line)('503')->id;

    expect(fn () => $this->receiving->receive($this->order, [$line => ['delivered' => 2, 'rejected' => 1]]))
        ->toThrow(RuntimeException::class, 'say why')
        ->and(fn () => $this->receiving->receive($this->order, [$line => ['delivered' => 12]]))
        ->toThrow(RuntimeException::class, 'needs approval')
        ->and(fn () => $this->receiving->receive($this->order, [$line => ['delivered' => 1.5]]))
        ->toThrow(RuntimeException::class, 'whole packs')
        ->and(GoodsReceipt::query()->count())->toBe(0);

    $this->receiving->receive($this->order, [$line => ['delivered' => 12, 'over_delivery_approved' => true]]);

    expect(OutboundTransaction::query()->where('type', Postings::GOODS_RECEIPT)->sole()->payload['lines'][0])
        ->toMatchArray(['accepted_packs' => '12.000', 'over_delivery_approved' => true, 'over_delivery_approved_by' => 101]);
});

it('does not count a receipt twice once the existing system reports it', function () {
    $this->receiving->receive($this->order, [($this->line)('501')->id => ['delivered' => 10]]);

    // A sync while the receipt is still queued: their figures do not include it yet.
    syncAll();
    expect(($this->line)('501')->outstandingPacks())->toBe(14.0);

    // Accepted, but the order has not been synced since: still ours to count.
    app(OutboundSender::class)->sendDue();
    expect(($this->line)('501')->outstandingPacks())->toBe(14.0);

    // Their next sync shows the 10 packs as received.
    $orders = fakeSystem()->records('purchase-orders');
    $orders[0]['lines'][0]['received_packs'] = '10';
    $orders[0]['status'] = 'ORDERED';
    fakeSystem()->put('purchase-orders', $orders);
    syncAll();

    expect(($this->line)('501')->outstandingPacks())->toBe(14.0)
        ->and(($this->line)('501')->id)->toBe(GoodsReceipt::query()->sole()->lines()->value('purchase_order_line_id'));
});

it('receives on screen: scan to count, save, print labels', function () {
    Livewire::test(PurchaseOrders::class)
        ->assertSee('PO-2026-0101')
        ->call('scanned', 'PO-2026-0101')
        ->assertSet('orderId', $this->order->id)
        ->call('scanned', '6001067004516')->call('scanned', '6001067004516')
        ->assertSet('lines.' . ($this->line)('501')->id . '.delivered', 2)
        ->call('scanned', '6009695840001')
        ->assertSet('flash.type', 'error')
        ->set('deliveryNote', 'DN-9')
        ->call('save')
        ->assertSet('flash.type', 'success')
        ->assertSee(['Labels for this receipt', 'Recent receipts', 'Waiting to send']);

    expect(GoodsReceipt::query()->sole())->delivery_note->toBe('DN-9');
});

it('keeps branch staff out: purchase orders are received at Head Office', function () {
    $branchAdmin = User::factory()->create()->assignRole('branch-admin');
    $branchAdmin->warehouses()->sync([Warehouse::query()->where('external_id', '1')->value('id')]);
    $this->actingAs($branchAdmin);

    $this->get(route('tracking.purchase-orders'))->assertForbidden();
    expect(fn () => $this->receiving->receive($this->order, [($this->line)('501')->id => ['delivered' => 1]]))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});
