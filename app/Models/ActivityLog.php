<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One thing someone did (or the system did), where and when. Written once; never changed or deleted. */
class ActivityLog extends Model
{
    protected $table = 'activity_log';

    public $timestamps = false;

    protected $fillable = ['occurred_at', 'user_id', 'warehouse_id', 'action', 'entity', 'entity_id', 'reference', 'description', 'before', 'after', 'ip'];

    /** Filters on the activity screen: the first part of the action. */
    public const KINDS = [
        'scan' => 'Item scans',
        'goods_receipt' => 'Goods receipts',
        'transfer' => 'Transfers',
        'missing_item' => 'Missing items',
        'service_usage' => 'Service usage',
        'emergency_purchase' => 'Emergency purchases',
        'supplier_submission' => 'New suppliers',
        'stock_take' => 'Stock takes',
        'client_request' => 'Client requests',
        'stock_alert' => 'Low stock',
        'stock_correction' => 'Corrections',
        'user' => 'Team',
        'auth' => 'Sign-ins',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'before' => 'array', 'after' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The activity log cannot be changed.'));
        static::deleting(fn () => throw new LogicException('The activity log cannot be deleted from.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function scopeKind(Builder $query, string $kind): Builder
    {
        return $query->where('action', 'like', $kind . '.%');
    }

    public function kindLabel(): string
    {
        return __(self::KINDS[strstr($this->action, '.', true) ?: $this->action] ?? 'Other');
    }
}
