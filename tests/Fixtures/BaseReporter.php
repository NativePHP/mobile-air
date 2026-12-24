<?php

namespace Tests\Fixtures;

use Closure;

/** The class an app would put under its services, with what each of them needs. */
abstract class BaseReporter
{
    public function __construct(protected readonly string $name, private readonly mixed $source = null) {}

    public function source(): mixed
    {
        return $this->source;
    }

    protected function named(): string
    {
        return $this->name.' of the parent';
    }

    public function callable(): Closure
    {
        return $this->named(...);
    }
}
