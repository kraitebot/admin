<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A trader cannot be removed while the engine still has positions to manage for them. */
final class OpenPositionsRemain extends RuntimeException
{
    public function __construct(int $count)
    {
        parent::__construct($count === 1
            ? 'You still have 1 open position. Close it first, then delete your account.'
            : "You still have {$count} open positions. Close them first, then delete your account.");
    }
}
