<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use RuntimeException;

/** A record refers to something not copied from the existing system yet (e.g. a product before products are synced). */
class UnknownReference extends RuntimeException
{
    public function __construct(string $what)
    {
        parent::__construct("Unknown {$what}.");
    }
}
