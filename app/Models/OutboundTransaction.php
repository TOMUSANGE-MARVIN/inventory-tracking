<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One posting to the existing system's API (a dispatch, a receipt, a refill…).
 * Sent with its own Idempotency-Key, so sending it again never applies it twice.
 */
class OutboundTransaction extends Model
{
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    /** Refused by their business rules: needs a person to look at it. */
    public const REJECTED = 'rejected';

    /** Could not be delivered after every retry. */
    public const FAILED = 'failed';

    /** Kept for the record but never sent: their system moves this stock itself (config existing_system.post). */
    public const NOT_SENT = 'not_sent';

    protected $fillable = [
        'idempotency_key', 'type', 'natural_key', 'method', 'path', 'payload', 'status', 'depends_on_id',
        'attempts', 'next_attempt_at', 'sent_at', 'response_status', 'response', 'es_reference', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'response' => 'array',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public static function label(?string $status): string
    {
        return match ($status) {
            self::ACCEPTED => __('Accepted'),
            self::REJECTED => __('Refused'),
            self::FAILED => __('Failed to send'),
            self::NOT_SENT => __('Not sent'),
            default => __('Waiting to send'),
        };
    }

    public function dependsOn(): BelongsTo
    {
        return $this->belongsTo(self::class, 'depends_on_id');
    }
}
