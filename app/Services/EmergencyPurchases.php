<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EmergencyPurchase;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\ExistingSystem\Locations;
use App\Services\ExistingSystem\Postings;
use App\Support\Branches;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A branch buys something it has run out of, paid from petty cash. Their
 * rules: approved first, with a maximum; the approver is not the purchaser;
 * posted at the actual amount paid, which must be within the approved
 * maximum or approved over it; a receipt photo, or flagged missing (held for
 * review); the supplier one of theirs, or a submission of a new one.
 */
class EmergencyPurchases
{
    public function __construct(
        private readonly StockTrackingService $tracking,
        private readonly SupplierSubmissions $submissions,
    ) {}

    /** Super admins approve anywhere; branch admins at their own branches. Never their own purchase. */
    public static function canApprove(EmergencyPurchase $purchase): bool
    {
        $user = auth()->user();
        if (! $user || ! Branches::allows($purchase->warehouse_id) || ! $user->hasAnyRole(['admin', 'branch-admin'])) {
            return false;
        }

        $mine = $purchase->status === EmergencyPurchase::OVER_LIMIT ? $purchase->purchased_by : $purchase->requested_by;

        return $user->id !== $mine;
    }

    public function request(int $warehouseId, Product $product, ?ProductPack $pack, int $packs, string $reason, ?float $estimate = null): EmergencyPurchase
    {
        Branches::authorize($warehouseId);
        $warehouse = Warehouse::query()->findOrFail($warehouseId);

        if ($warehouse->external_id === Locations::HEAD_OFFICE_EXTERNAL_ID) {
            throw new RuntimeException(__('Emergency purchases are for branches; Head Office buys through purchase orders.'));
        }
        if ($packs < 1 || $packs > 500) {
            throw new RuntimeException(__('Enter how many packs (1–500).'));
        }
        if (trim($reason) === '') {
            throw new RuntimeException(__('Say why it cannot wait for a requisition.'));
        }
        if ($pack && $pack->product_id !== $product->id) {
            throw new RuntimeException(__('That pack size belongs to another product.'));
        }

        $purchase = EmergencyPurchase::query()->create([
            'reference' => 'EP-' . now()->format('ymd') . '-' . Str::upper(Str::random(4)),
            'warehouse_id' => $warehouseId,
            'product_id' => $product->id,
            'pack_id' => ($pack ?? $product->defaultPack())?->id,
            'quantity_packs' => $packs,
            'reason' => trim($reason),
            'estimated_amount' => $estimate && $estimate > 0 ? $estimate : null,
            'status' => EmergencyPurchase::REQUESTED,
            'requested_by' => auth()->id(),
        ]);

        return $purchase;
    }

    public function approve(EmergencyPurchase $purchase, float $maximum, ?string $note = null): EmergencyPurchase
    {
        $this->expect($purchase, EmergencyPurchase::REQUESTED);
        $this->mayApprove($purchase);

        if ($maximum <= 0) {
            throw new RuntimeException(__('Set the most that may be spent.'));
        }

        $purchase->update([
            'status' => EmergencyPurchase::APPROVED,
            'approved_by' => auth()->id(),
            'approved_at' => now(),
            'approved_maximum' => $maximum,
            'decision_note' => trim((string) $note) ?: null,
        ]);

        return $purchase;
    }

    public function reject(EmergencyPurchase $purchase, string $note): EmergencyPurchase
    {
        $this->expect($purchase, EmergencyPurchase::REQUESTED);
        $this->mayApprove($purchase);

        if (trim($note) === '') {
            throw new RuntimeException(__('Say why it is rejected.'));
        }

        $purchase->update(['status' => EmergencyPurchase::REJECTED, 'approved_by' => auth()->id(), 'approved_at' => now(), 'decision_note' => trim($note)]);

        return $purchase;
    }

    public function cancel(EmergencyPurchase $purchase): EmergencyPurchase
    {
        if (! in_array($purchase->status, [EmergencyPurchase::REQUESTED, EmergencyPurchase::APPROVED], true)) {
            throw new RuntimeException(__('Only a purchase not yet bought can be cancelled.'));
        }
        Branches::authorize($purchase->warehouse_id);

        $purchase->update(['status' => EmergencyPurchase::CANCELLED]);

        return $purchase;
    }

    /**
     * What was bought: the amount paid, how many packs, from whom, and the
     * receipt. Within the approved maximum it goes into stock and is posted;
     * over it, it waits for an approver.
     *
     * @param array{id?: string, name?: string, phone?: string, tin?: string} $supplier an existing supplier id, or a new one
     */
    public function recordPurchase(EmergencyPurchase $purchase, float $amount, int $packs, array $supplier, ?string $receiptPath, bool $missingReceipt = false, ?string $missingReason = null): EmergencyPurchase
    {
        $this->expect($purchase, EmergencyPurchase::APPROVED);
        Branches::authorize($purchase->warehouse_id);

        if (auth()->id() === $purchase->approved_by) {
            throw new RuntimeException(__('You approved this purchase, so someone else must record buying it.'));
        }
        if ($amount <= 0) {
            throw new RuntimeException(__('Enter the amount actually paid.'));
        }
        if ($packs < 1 || $packs > 500) {
            throw new RuntimeException(__('Enter how many packs were bought (1–500).'));
        }
        if (! $receiptPath && ! $missingReceipt) {
            throw new RuntimeException(__('Add a photo of the receipt, or say there is none.'));
        }
        if ($missingReceipt && ! $receiptPath && trim((string) $missingReason) === '') {
            throw new RuntimeException(__('Say why there is no receipt.'));
        }

        $existing = isset($supplier['id']) && $supplier['id'] !== ''
            ? (Supplier::query()->where('status', true)->find($supplier['id']) ?? throw new RuntimeException(__('Pick the supplier.')))
            : null;
        if (! $existing && trim((string) ($supplier['name'] ?? '')) === '') {
            throw new RuntimeException(__('Pick the supplier, or add a new one.'));
        }
        if ($existing && ! $existing->external_id) {
            throw new RuntimeException(__(':name is not in the existing system. Add it as a new supplier instead.', ['name' => $existing->name]));
        }

        return DB::transaction(function () use ($purchase, $amount, $packs, $existing, $supplier, $receiptPath, $missingReceipt, $missingReason): EmergencyPurchase {
            $submission = $existing ? null : $this->submissions->submit($supplier['name'], $supplier['phone'] ?? null, $supplier['tin'] ?? null, $purchase->warehouse_id);
            $reference = $purchase->product?->reference_price;

            $purchase->update([
                'purchased_by' => auth()->id(),
                'purchased_at' => now(),
                'actual_amount' => $amount,
                'quantity_packs' => $packs,
                'reference_amount' => $reference !== null ? round((float) $reference * $packs, 2) : null,
                'supplier_id' => $existing?->id ?? $submission?->supplier_id,
                'supplier_submission_id' => $submission?->id,
                'receipt_path' => $receiptPath,
                'missing_receipt' => ! $receiptPath && $missingReceipt,
                'missing_receipt_reason' => ! $receiptPath && $missingReceipt ? trim((string) $missingReason) : null,
                'status' => EmergencyPurchase::OVER_LIMIT,
            ]);

            if ($amount <= (float) $purchase->approved_maximum + 0.004) {
                $this->post($purchase);
            }

            return $purchase;
        });
    }

    /** Paid more than approved: an approver (not the purchaser) accepts the amount. */
    public function approveOverLimit(EmergencyPurchase $purchase): EmergencyPurchase
    {
        $this->expect($purchase, EmergencyPurchase::OVER_LIMIT);
        $this->mayApprove($purchase);

        return DB::transaction(function () use ($purchase): EmergencyPurchase {
            $purchase->update(['over_limit_approved_by' => auth()->id(), 'over_limit_approved_at' => now()]);
            $this->post($purchase);

            return $purchase;
        });
    }

    /** Into the branch's stock (labelled or counted), and queued for their system. */
    private function post(EmergencyPurchase $purchase): Collection
    {
        $items = $this->tracking->receiveArrival($purchase->product, $purchase->warehouse_id, $purchase->quantity_packs,
            $purchase->reference, __('Emergency purchase :ref', ['ref' => $purchase->reference]), $purchase->pack);

        $purchase->update(['status' => EmergencyPurchase::POSTED, 'posted_at' => now()]);
        app(Postings::class)->emergencyPurchased($purchase->fresh(), $items);

        return $items;
    }

    private function expect(EmergencyPurchase $purchase, string $status): void
    {
        if ($purchase->status !== $status) {
            throw new RuntimeException(__(':ref is :status.', ['ref' => $purchase->reference, 'status' => Str::lower($purchase->statusLabel())]));
        }
    }

    private function mayApprove(EmergencyPurchase $purchase): void
    {
        if (! self::canApprove($purchase)) {
            throw new RuntimeException(auth()->id() === ($purchase->status === EmergencyPurchase::OVER_LIMIT ? $purchase->purchased_by : $purchase->requested_by)
                ? __('Someone else must approve your own purchase.')
                : __('Only a branch admin of :branch or a super admin can approve this.', ['branch' => $purchase->warehouse?->name]));
        }
    }
}
