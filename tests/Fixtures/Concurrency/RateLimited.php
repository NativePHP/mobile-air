<?php

namespace Tests\Fixtures\Concurrency;

use Closure;
use RuntimeException;

/** An exception whose arguments are public properties, so it can be built from them again. */
class RateLimited extends RuntimeException
{
    public function __construct(public string $service, public int $retryAfter, public ?Closure $then = null)
    {
        parent::__construct("{$service} is rate limited for {$retryAfter} seconds.");
    }
}
