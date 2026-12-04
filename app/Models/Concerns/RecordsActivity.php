<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\Activity;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * A tracking record that writes the activity log itself: once when it is
 * created, and each time its status changes (with the values before and
 * after). A model may override the activity* methods to say it differently.
 *
 * @mixin Model
 */
trait RecordsActivity
{
    private const NOT_LOGGED = ['created_at', 'updated_at', 'details', 'payload', 'document'];

    public static function bootRecordsActivity(): void
    {
        static::created(function (Model $model): void {
            if ($model->activityLogsCreation()) {
                $model->writeActivity('created');
            }
        });

        static::updated(function (Model $model): void {
            $field = $model->activityStatusField();
            if ($field !== null && $model->wasChanged($field)) {
                $model->writeActivity('status');
            }
        });
    }

    protected function activityLogsCreation(): bool
    {
        return true;
    }

    protected function activityStatusField(): ?string
    {
        return 'status';
    }

    protected function activityEntity(): string
    {
        return str(class_basename($this))->snake()->toString();
    }

    protected function activityName(): string
    {
        return ucfirst(str(class_basename($this))->snake(' ')->toString());
    }

    protected function activityReference(): ?string
    {
        $reference = $this->getAttribute('reference') ?? $this->getAttribute('code');

        return $reference !== null ? (string) $reference : null;
    }

    protected function activityWarehouseId(): ?int
    {
        $id = $this->getAttribute('warehouse_id') ?? $this->getAttribute('to_warehouse_id') ?? $this->getAttribute('from_warehouse_id');

        return $id !== null ? (int) $id : null;
    }

    protected function activityStatusText(): string
    {
        if (method_exists($this, 'statusLabel')) {
            return $this->statusLabel();
        }

        $status = $this->getAttribute($this->activityStatusField());

        return $status instanceof BackedEnum && method_exists($status, 'label')
            ? $status->label()
            : ucfirst(str_replace('_', ' ', (string) ($status instanceof BackedEnum ? $status->value : $status)));
    }

    protected function activityDescription(string $event): string
    {
        $what = trim($this->activityName() . ' ' . $this->activityReference());

        return $event === 'created' ? __(':what recorded', ['what' => $what]) : "{$what}: {$this->activityStatusText()}";
    }

    protected function activityAction(string $event): string
    {
        if ($event === 'created') {
            return $this->activityEntity() . '.created';
        }

        $status = $this->getAttributes()[$this->activityStatusField()] ?? '';

        return $this->activityEntity() . '.' . strtolower((string) ($status instanceof BackedEnum ? $status->value : $status));
    }

    public function writeActivity(string $event): void
    {
        if ($event === 'created') {
            $before = null;
            $after = array_diff_key($this->getAttributes(), array_flip(self::NOT_LOGGED));
        } else {
            $changed = array_diff_key($this->getChanges(), array_flip(self::NOT_LOGGED));
            $before = array_intersect_key($this->getRawOriginal(), $changed);
            $after = $changed;
        }

        Activity::record(
            $this->activityAction($event),
            $this->activityDescription($event),
            $this,
            $this->activityWarehouseId(),
            $before,
            $after,
            $this->activityReference(),
        );
    }
}
