<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A booked service on a branch's open business day, from the existing system (/v1/service-transactions). */
class ServiceLine extends Model
{
    protected $fillable = [
        'external_id', 'warehouse_id', 'booking_number', 'service_id', 'staff_employee_id',
        'status', 'business_date', 'client_reference', 'is_open', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'is_open' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('is_open', true);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function usages(): HasMany
    {
        return $this->hasMany(ServiceUsage::class);
    }

    /** The staff member it is booked with, if their employee id is known here. */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_employee_id', 'employee_id');
    }

    public function staffName(): string
    {
        return $this->staff?->name ?? ($this->staff_employee_id ? __('Staff #:id', ['id' => $this->staff_employee_id]) : '—');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'CHECKED_IN' => __('Checked in'),
            'IN_PROGRESS' => __('In progress'),
            default => (string) $this->status,
        };
    }
}
