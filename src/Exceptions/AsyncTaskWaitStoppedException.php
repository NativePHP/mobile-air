<?php

namespace Native\Mobile\Exceptions;

use Throwable;

/**
 * What a wait() for async tasks throws when a hot reload or a shutdown
 * stops it. It ends the handler, and nothing else: the error screen
 * leaves it alone, since the loop acts on the event next anyway.
 */
class AsyncTaskWaitStoppedException extends AsyncTaskException
{
    public function __construct()
    {
        parent::__construct('The app is closing or reloading.', 'RuntimeException');
    }

    /**
     * Whether an exception is this one, or was caused by it,
     * as Blade wraps what is thrown in a view in its own.
     */
    public static function isBehind(Throwable $e): bool
    {
        return $e instanceof self || ($e->getPrevious() !== null && static::isBehind($e->getPrevious()));
    }
}
