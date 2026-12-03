<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

/** One page of a list: the records, and the cursor for the next page (null on the last). */
final readonly class Page
{
    /** @param array<int, array<string, mixed>> $data */
    public function __construct(
        public array $data,
        public ?string $nextCursor = null,
    ) {}
}
