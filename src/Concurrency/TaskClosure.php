<?php

namespace Native\Mobile\Concurrency;

use Closure;

/** @internal What a task runs, in a small file, as Laravel keeps all tokens of a file that it reads a closure from. */
final class TaskClosure
{
    public static function envelope(Closure $closure, string $secret): Closure
    {
        return static fn () => AsyncTaskDriver::envelope($closure, $secret);
    }

    public static function reported(Closure $closure): Closure
    {
        return static fn () => AsyncTaskDriver::reported($closure);
    }
}
