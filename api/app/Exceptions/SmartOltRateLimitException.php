<?php

namespace App\Exceptions;

use RuntimeException;

class SmartOltRateLimitException extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('SmartOLT rate limit reached. Retry after '.$retryAfter.' seconds.');
    }
}
