<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Service;
use App\Models\ServiceLine;
use App\Models\Warehouse;
use App\Services\ExistingSystem\ExistingSystemClient;
use App\Services\ExistingSystem\Locations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A branch's open service lines (booked services checked in or in progress on
 * its open business day), read from the existing system when the scan station
 * needs them. The last copy is kept, so scanning goes on if their system is
 * briefly out of reach.
 */
class ServiceLines
{
    /** Seconds a fresh copy is used before asking their system again. */
    private const FRESH_FOR = 30;

    public function __construct(private readonly ExistingSystemClient $client) {}

    /** Only branches have bookings: Head Office has no branch id in their system. */
    public static function hasBookings(?Warehouse $warehouse): bool
    {
        return $warehouse?->external_id !== null && $warehouse->external_id !== Locations::HEAD_OFFICE_EXTERNAL_ID;
    }

    /**
     * Refresh the branch's open lines unless refreshed in the last few seconds.
     *
     * @return string|null why the refresh failed (the last copy is still used), or null
     */
    public function refresh(Warehouse $branch, bool $force = false): ?string
    {
        if (! self::hasBookings($branch)) {
            return null;
        }

        $key = "service-lines:{$branch->id}";
        if (! $force && Cache::has($key)) {
            return null;
        }

        try {
            $records = [];
            $cursor = null;
            do {
                $page = $this->client->list('service-transactions', ['branch_id' => Locations::forPosting($branch), 'limit' => 200], $cursor);
                array_push($records, ...$page->data);
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        } catch (Throwable $e) {
            report($e);

            return $e->getMessage();
        }

        $services = Service::query()->pluck('id', 'external_id')->mapWithKeys(fn ($id, $ext) => [(string) $ext => $id]);
        $now = now();

        DB::transaction(function () use ($records, $branch, $services, $now): void {
            $seen = [];

            foreach ($records as $r) {
                $id = (string) ($r['service_line_id'] ?? $r['id']);
                $seen[] = $id;

                ServiceLine::query()->updateOrCreate(['external_id' => $id], [
                    'warehouse_id' => $branch->id,
                    'booking_number' => isset($r['booking_number']) ? (string) $r['booking_number'] : null,
                    'service_id' => $services[(string) ($r['service_id'] ?? '')] ?? null,
                    'staff_employee_id' => isset($r['staff_employee_id']) ? (string) $r['staff_employee_id'] : null,
                    'status' => $r['status'] ?? null,
                    'business_date' => $r['business_date'] ?? null,
                    'client_reference' => $r['client_reference'] ?? null,
                    'is_open' => true,
                    'last_seen_at' => $now,
                ]);
            }

            // No longer listed: completed or cancelled in their POS, or the business day closed.
            ServiceLine::query()->where('warehouse_id', $branch->id)->open()->whereNotIn('external_id', $seen)->update(['is_open' => false]);
        });

        Cache::put($key, true, self::FRESH_FOR);

        return null;
    }
}
