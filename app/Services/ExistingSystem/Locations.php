<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use App\Models\Warehouse;

/**
 * Locations in the existing system: Head Office has no branch id there (an
 * empty location, returned as HEAD_OFFICE); every other location is a branch
 * id. Locally Head Office is the warehouse with external_id "HO".
 */
final class Locations
{
    public const HEAD_OFFICE = 'HEAD_OFFICE';

    public const HEAD_OFFICE_EXTERNAL_ID = 'HO';

    /** Their location value (HEAD_OFFICE, '', null or a branch id) → our warehouse id. */
    public static function warehouseId(mixed $location): int
    {
        $externalId = self::externalId($location);
        $id = Warehouse::query()->where('external_id', $externalId)->value('id');

        if ($id === null) {
            throw new UnknownReference($externalId === self::HEAD_OFFICE_EXTERNAL_ID ? 'Head Office' : "branch {$externalId}");
        }

        return (int) $id;
    }

    /** Their location value → the external_id we store on the warehouse. */
    public static function externalId(mixed $location): string
    {
        return $location === null || $location === '' || $location === self::HEAD_OFFICE
            ? self::HEAD_OFFICE_EXTERNAL_ID
            : (string) $location;
    }

    /** Our warehouse → their location value, for postings (HEAD_OFFICE or the branch id). */
    public static function forPosting(?Warehouse $warehouse): string|int|null
    {
        $externalId = $warehouse?->external_id;

        return match (true) {
            $externalId === null => null,
            $externalId === self::HEAD_OFFICE_EXTERNAL_ID => self::HEAD_OFFICE,
            ctype_digit($externalId) => (int) $externalId,
            default => $externalId,
        };
    }
}
