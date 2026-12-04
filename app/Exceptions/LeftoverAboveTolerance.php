<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** An item is being finished with much more left in it than the services recorded would leave. */
class LeftoverAboveTolerance extends RuntimeException
{
    public function __construct(public readonly float $residual, public readonly float $percent, string $message)
    {
        parent::__construct($message);
    }
}
