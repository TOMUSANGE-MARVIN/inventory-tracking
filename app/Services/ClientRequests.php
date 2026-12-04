<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClientRequest;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\ExistingSystem\Locations;
use App\Support\Branches;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Off-stock items a client asks for: taken at the branch, bought, handed over
 * when the client collects and pays. Module-only: the client pays, so it is
 * not stock and not a business cost, and the existing system has no record
 * of it beyond the sale at their till.
 */
class ClientRequests
{
    public static function canManage(ClientRequest $request): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['admin', 'branch-admin']) && Branches::allows($request->warehouse_id);
    }

    public function create(
        int $warehouseId,
        string $clientName,
        ?string $phone,
        string $item,
        int $quantity = 1,
        ?float $quotedPrice = null,
        float $deposit = 0,
        ?Product $product = null,
        ?string $note = null,
    ): ClientRequest {
        Branches::authorize($warehouseId);

        if (Warehouse::query()->whereKey($warehouseId)->value('external_id') === Locations::HEAD_OFFICE_EXTERNAL_ID) {
            throw new RuntimeException(__('Client requests are taken at a branch.'));
        }
        if (trim($clientName) === '') {
            throw new RuntimeException(__('Enter the client\'s name.'));
        }
        if (trim($item) === '' && ! $product) {
            throw new RuntimeException(__('Say what the client asked for.'));
        }
        if ($quantity < 1 || $quantity > 100) {
            throw new RuntimeException(__('Enter how many (1–100).'));
        }
        if ($quotedPrice !== null && $quotedPrice < 0 || $deposit < 0) {
            throw new RuntimeException(__('Amounts cannot be below zero.'));
        }
        if ($quotedPrice !== null && $quotedPrice > 0 && $deposit > $quotedPrice) {
            throw new RuntimeException(__('The deposit is more than the price quoted.'));
        }

        return ClientRequest::query()->create([
            'reference' => 'CR-' . now()->format('ymd') . '-' . Str::upper(Str::random(4)),
            'warehouse_id' => $warehouseId,
            'client_name' => trim($clientName),
            'client_phone' => SupplierSubmissions::phone($phone),
            'item' => trim($item) !== '' ? trim($item) : $product->name,
            'product_id' => $product?->id,
            'quantity' => $quantity,
            'quoted_price' => $quotedPrice ?: null,
            'deposit' => $deposit,
            'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            'status' => ClientRequest::REQUESTED,
            'requested_by' => auth()->id(),
        ]);
    }

    /** Ordered from a supplier (skip this when it is bought on the spot). */
    public function order(ClientRequest $request, ?string $boughtFrom = null, ?float $cost = null): ClientRequest
    {
        $this->check($request, [ClientRequest::REQUESTED]);

        $request->update([
            'status' => ClientRequest::ORDERED,
            'ordered_by' => auth()->id(),
            'ordered_at' => now(),
            'bought_from' => $boughtFrom !== null && trim($boughtFrom) !== '' ? trim($boughtFrom) : $request->bought_from,
            'cost' => $cost && $cost > 0 ? $cost : $request->cost,
        ]);

        return $request;
    }

    /** At the branch, waiting for the client. What the salon paid is known by now. */
    public function arrived(ClientRequest $request, ?float $cost = null, ?string $boughtFrom = null): ClientRequest
    {
        $this->check($request, [ClientRequest::REQUESTED, ClientRequest::ORDERED]);

        $cost = $cost && $cost > 0 ? $cost : ($request->cost !== null ? (float) $request->cost : null);
        if ($cost === null) {
            throw new RuntimeException(__('Enter what the salon paid for it.'));
        }

        $request->update([
            'status' => ClientRequest::ARRIVED,
            'cost' => $cost,
            'bought_from' => $boughtFrom !== null && trim($boughtFrom) !== '' ? trim($boughtFrom) : $request->bought_from,
            'ordered_by' => $request->ordered_by ?? auth()->id(),
            'ordered_at' => $request->ordered_at ?? now(),
            'arrived_by' => auth()->id(),
            'arrived_at' => now(),
        ]);

        return $request;
    }

    /** Handed to the client, who paid in full (the deposit included) at the till. */
    public function collect(ClientRequest $request, float $amountPaid, ?string $receiptNo = null): ClientRequest
    {
        $this->check($request, [ClientRequest::ARRIVED]);

        if ($amountPaid <= 0) {
            throw new RuntimeException(__('Enter what the client paid in total, the deposit included.'));
        }
        if ($amountPaid < (float) $request->deposit) {
            throw new RuntimeException(__('That is less than the deposit already paid.'));
        }

        $request->update([
            'status' => ClientRequest::COLLECTED,
            'amount_paid' => $amountPaid,
            'receipt_no' => $receiptNo !== null && trim($receiptNo) !== '' ? trim($receiptNo) : null,
            'collected_by' => auth()->id(),
            'collected_at' => now(),
        ]);

        return $request;
    }

    public function cancel(ClientRequest $request, string $reason): ClientRequest
    {
        $this->check($request, ClientRequest::OPEN);

        if (trim($reason) === '') {
            throw new RuntimeException(__('Say why it is cancelled (and what happened to any deposit).'));
        }

        $request->update([
            'status' => ClientRequest::CANCELLED,
            'cancelled_by' => auth()->id(),
            'cancelled_at' => now(),
            'cancel_reason' => trim($reason),
        ]);

        return $request;
    }

    private function check(ClientRequest $request, array $from): void
    {
        if (! self::canManage($request)) {
            throw new RuntimeException(__('This request is for another branch.'));
        }
        if (! in_array($request->status, $from, true)) {
            throw new RuntimeException(__('This request is already :status.', ['status' => mb_strtolower($request->statusLabel())]));
        }
    }
}
