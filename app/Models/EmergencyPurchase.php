<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Services\ExistingSystem\Postings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something a branch bought urgently from petty cash, with approval and a receipt. */
class EmergencyPurchase extends Model
{
    use RecordsActivity;

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const OVER_LIMIT = 'over_limit';

    public const POSTED = 'posted';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'reference', 'warehouse_id', 'product_id', 'pack_id', 'quantity_packs', 'reason', 'estimated_amount', 'status',
        'requested_by', 'approved_by', 'approved_at', 'approved_maximum', 'decision_note',
        'purchased_by', 'purchased_at', 'actual_amount', 'reference_amount', 'supplier_id', 'supplier_submission_id',
        'receipt_path', 'missing_receipt', 'missing_receipt_reason', 'over_limit_approved_by', 'over_limit_approved_at', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_packs' => 'integer',
            'estimated_amount' => 'decimal:2',
            'approved_maximum' => 'decimal:2',
            'actual_amount' => 'decimal:2',
            'reference_amount' => 'decimal:2',
            'missing_receipt' => 'boolean',
            'approved_at' => 'datetime',
            'purchased_at' => 'datetime',
            'over_limit_approved_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(SupplierSubmission::class, 'supplier_submission_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function purchaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'purchased_by');
    }

    public function overLimitApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'over_limit_approved_by');
    }

    public function supplierName(): ?string
    {
        return $this->supplier?->name ?? $this->submission?->name;
    }

    /** Actual − reference: reported, never posted twice. */
    public function variance(): ?float
    {
        return $this->actual_amount !== null && $this->reference_amount !== null
            ? round((float) $this->actual_amount - (float) $this->reference_amount, 2)
            : null;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::REQUESTED => __('Awaiting approval'),
            self::APPROVED => __('Approved – to buy'),
            self::REJECTED => __('Rejected'),
            self::OVER_LIMIT => __('Over the approved amount'),
            self::POSTED => __('Bought – in stock'),
            self::CANCELLED => __('Cancelled'),
            default => (string) $this->status,
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::REQUESTED, self::OVER_LIMIT => 'bg-amber-100 text-amber-800',
            self::APPROVED => 'bg-blue-100 text-blue-800',
            self::POSTED => 'bg-green-100 text-green-800',
            default => 'bg-gray-200 text-gray-700',
        };
    }

    public function posting(): ?OutboundTransaction
    {
        return OutboundTransaction::query()->where('type', Postings::EMERGENCY_PURCHASE)->where('natural_key', (string) $this->id)->first();
    }
}
