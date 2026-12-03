<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use RuntimeException;

/** A call to the existing system failed: no answer, or an error answer to a read. */
class ExistingSystemException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
