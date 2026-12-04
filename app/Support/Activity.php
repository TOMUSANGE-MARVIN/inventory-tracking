<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ActivityLog;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the activity log: who did what, where and when. Tracking records
 * log themselves (see RecordsActivity); anything else calls record().
 */
class Activity
{
    public static function record(
        string $action,
        string $description,
        ?Model $subject = null,
        ?int $warehouseId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reference = null,
        ?string $userId = null,
    ): ActivityLog {
        return ActivityLog::query()->create([
            'occurred_at' => now(),
            'user_id' => $userId ?? Auth::id(),
            'warehouse_id' => $warehouseId,
            'action' => $action,
            'entity' => $subject ? str(class_basename($subject))->snake()->toString() : null,
            'entity_id' => $subject?->getKey() !== null ? (string) $subject->getKey() : null,
            'reference' => $reference !== null ? mb_substr($reference, 0, 255) : null,
            'description' => mb_substr($description, 0, 255),
            'before' => self::plain($before),
            'after' => self::plain($after),
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    /** Enums and dates as plain values, so the JSON reads the same everywhere. */
    private static function plain(?array $values): ?array
    {
        if ($values === null || $values === []) {
            return null;
        }

        return array_map(fn ($v) => match (true) {
            $v instanceof BackedEnum => $v->value,
            $v instanceof DateTimeInterface => $v->format('Y-m-d H:i:s'),
            default => $v,
        }, $values);
    }
}
