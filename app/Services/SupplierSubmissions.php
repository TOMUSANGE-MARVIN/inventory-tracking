<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EmergencyPurchase;
use App\Models\OutboundTransaction;
use App\Models\Supplier;
use App\Models\SupplierSubmission;
use App\Services\ExistingSystem\ExistingSystemClient;
use App\Services\ExistingSystem\Postings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * New suppliers met on an emergency purchase. The existing system keeps the
 * one supplier list: it matches the submission to a supplier it has or
 * creates one, and gives back the id (possible duplicates wait for Finance).
 */
class SupplierSubmissions
{
    public function __construct(private readonly ExistingSystemClient $client) {}

    public function submit(string $name, ?string $phone, ?string $tin, ?int $warehouseId): SupplierSubmission
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new RuntimeException(__('Give the supplier\'s name (at most 100 characters).'));
        }
        $phone = self::phone($phone);
        $tin = trim((string) $tin) ?: null;
        $normalised = SupplierSubmission::normalise($name);

        // Their duplicate check is on normalised name, phone and TIN: spare them the obvious ones.
        $existing = Supplier::query()->where('status', true)->get(['id', 'name', 'phone', 'tax_number'])
            ->first(fn (Supplier $s) => SupplierSubmission::normalise($s->name) === $normalised
                || ($phone && self::phone($s->phone, strict: false) === $phone)
                || ($tin && $s->tax_number === $tin));
        if ($existing) {
            throw new RuntimeException(__(':name is already a supplier – pick it from the list.', ['name' => $existing->name]));
        }

        // Already submitted and not turned down: use that one.
        $open = SupplierSubmission::query()->where('normalised_name', $normalised)->where('status', '!=', SupplierSubmission::REJECTED)->first();
        if ($open) {
            return $open;
        }

        return DB::transaction(function () use ($name, $normalised, $phone, $tin, $warehouseId): SupplierSubmission {
            $submission = SupplierSubmission::query()->create([
                'reference' => 'SS-' . now()->format('ymd') . '-' . Str::upper(Str::random(4)),
                'name' => $name,
                'normalised_name' => $normalised,
                'phone' => $phone,
                'tin' => $tin,
                'warehouse_id' => $warehouseId,
                'submitted_by' => auth()->id(),
                'status' => SupplierSubmission::SUBMITTED,
            ]);
            app(Postings::class)->supplierSubmitted($submission);

            return $submission;
        });
    }

    /**
     * Ask their system how each accepted submission came out. A supplier id
     * found is copied in as a supplier here, and given to the purchases that
     * were waiting on it.
     *
     * @return int submissions resolved
     */
    public function refresh(): int
    {
        $resolved = 0;

        $open = SupplierSubmission::query()->whereIn('status', [SupplierSubmission::SUBMITTED, SupplierSubmission::PENDING_REVIEW])->get();
        foreach ($open as $submission) {
            $posting = $submission->posting();
            if ($posting?->status !== OutboundTransaction::ACCEPTED) {
                continue;
            }

            try {
                $answer = $this->client->get('/v1/supplier-submissions/' . rawurlencode((string) ($posting->es_reference ?? $submission->reference)));
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            $status = strtoupper((string) ($answer['status'] ?? ''));
            $submission->checked_at = now();

            if (in_array($status, ['MATCHED', 'CREATED'], true) && isset($answer['supplier_id'])) {
                DB::transaction(function () use ($submission, $answer, $status): void {
                    $supplier = Supplier::withTrashed()->firstOrNew(['external_id' => (string) $answer['supplier_id']]);
                    if (! $supplier->exists) {
                        // Their next supplier sync fills in the rest.
                        $supplier->fill(['name' => $submission->name, 'phone' => $submission->phone, 'tax_number' => $submission->tin, 'status' => true, 'is_emergency_supplier' => true])->save();
                    }

                    $submission->fill([
                        'status' => $status === 'MATCHED' ? SupplierSubmission::MATCHED : SupplierSubmission::CREATED,
                        'es_supplier_id' => (string) $answer['supplier_id'],
                        'supplier_id' => $supplier->id,
                    ])->save();

                    EmergencyPurchase::query()->where('supplier_submission_id', $submission->id)->whereNull('supplier_id')->update(['supplier_id' => $supplier->id]);
                });
                $resolved++;

                continue;
            }

            $submission->status = match ($status) {
                'PENDING_REVIEW' => SupplierSubmission::PENDING_REVIEW,
                'REJECTED' => SupplierSubmission::REJECTED,
                default => $submission->status,
            };
            $submission->save();
        }

        return $resolved;
    }

    /** A phone number in E.164 (their rule); a Ugandan 07… number is written as +2567…. */
    public static function phone(?string $phone, bool $strict = true): ?string
    {
        $digits = preg_replace('/[^\d+]/', '', (string) $phone);
        if ($digits === '' || $digits === null) {
            return null;
        }
        if (preg_match('/^0\d{9}$/', $digits)) {
            $digits = '+256' . substr($digits, 1);
        } elseif (preg_match('/^256\d{9}$/', $digits)) {
            $digits = '+' . $digits;
        }

        if (! preg_match('/^\+[1-9]\d{6,14}$/', $digits)) {
            if ($strict) {
                throw new RuntimeException(__('The phone number :phone is not valid. Use e.g. 0772 123456 or +256772123456.', ['phone' => $phone]));
            }

            return null;
        }

        return $digits;
    }
}
