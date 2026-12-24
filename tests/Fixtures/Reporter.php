<?php

namespace Tests\Fixtures;

use Closure;

/** An object of an app that dispatches work of its own, and is no screen. */
class Reporter extends BaseReporter
{
    public function reads(): Closure
    {
        return fn () => $this->named();
    }
}
