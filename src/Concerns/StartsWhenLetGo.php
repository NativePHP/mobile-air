<?php

namespace Native\Mobile\Concerns;

use Throwable;

/**
 * What a pending task and a group of tasks share: each starts
 * as its chain is let go of, and a start that throws there
 * ends in failed(), for nothing may leave a destructor.
 *
 * @internal
 */
trait StartsWhenLetGo
{
    /** Whether `start()` has run already. A second call answers false. */
    protected bool $started = false;

    /** Whether it starts when it is let go of. A task of a group does not. */
    protected bool $startsWhenLetGo = true;

    /**
     * Whether the outcome reached its callback in this PHP, as
     * under the fake, or for a group. Anything that start()
     * throws after that came from a callback of the app.
     */
    protected bool $settled = false;

    abstract public function start(): bool;

    abstract protected function failLocally(string $message, string $exceptionClass): void;

    /**
     * Start when the chain is let go of, unless `start()` was called.
     *
     * Nothing may leave a destructor, for PHP runs one wherever the last
     * reference goes, even while an exception unwinds, and a throw at
     * shutdown is fatal. So a start that throws ends in `failed()`
     * here. Call `start()` yourself to be given that exception.
     */
    public function __destruct()
    {
        if ($this->started || ! $this->startsWhenLetGo) {
            return;
        }

        try {
            $this->start();
        } catch (Throwable $e) {
            // Once the outcome was handed over, what came out
            // is what a callback of the app threw, and the
            // work is not failed a second time over it.
            if ($this->settled) {
                $this->reportQuietly($e);

                return;
            }

            try {
                $this->failLocally($e->getMessage(), $e::class);
            } catch (Throwable) {
                // Reporting the failure must not mask the original either.
            }
        }
    }

    /** Report what a callback of the app threw, and keep what reporting throws in here too. */
    protected function reportQuietly(Throwable $e): void
    {
        try {
            report($e);
        } catch (Throwable) {
            error_log('[nativephp] a callback of an async task threw '.$e::class.', and it could not be reported: '.$e->getMessage());
        }
    }
}
