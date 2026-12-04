<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A supplier not yet in the existing system, sent there to be matched to one or created. */
class SupplierSubmission extends Model
{
    use RecordsActivity;

    public const SUBMITTED = 'submitted';

    public const MATCHED = 'matched';

    public const CREATED = 'created';

    public const PENDING_REVIEW = 'pending_review';

    public const REJECTED = 'rejected';

    protected $fillable = [
        'reference', 'name', 'normalised_name', 'phone', 'tin', 'warehouse_id', 'submitted_by',
        'status', 'es_supplier_id', 'supplier_id', 'checked_at',
    ];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    /** Their duplicate check is on normalised name (+ phone, TIN): lower case, letters and digits only. */
    public static function normalise(string $name): string
    {
        return Str::of($name)->lower()->ascii()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->value();
    }

    /** Waiting on their answer (or their Finance team's review). */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::SUBMITTED, self::PENDING_REVIEW], true);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::MATCHED => __('Matched to an existing supplier'),
            self::CREATED => __('Added as a new supplier'),
            self::PENDING_REVIEW => __('Being checked by Finance'),
            self::REJECTED => __('Rejected'),
            default => __('Submitted'),
        };
    }

    public function posting(): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', Postings::SUPPLIER_SUBMISSION)->where('natural_key', $this->reference)->first();
    }
}
