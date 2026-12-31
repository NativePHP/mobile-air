<?php

namespace Native\Mobile;

use Closure;
use Native\Mobile\Testing\FakeAsyncTask;

/**
 * Run a closure (or a subclass's `handle()`) on a background PHP thread and
 * receive the result in a component callback, which can update UI state.
 *
 * ```php
 * AsyncTask::dispatch(fn () => ExpensiveReport::build()->toArray())
 *     ->finished(fn (array $result) => $this->report = $result)
 *     ->failed(fn (\Throwable $e) => $this->error = $e->getMessage());
 * ```
 *
 * Every dispatch reaches exactly one outcome: a task that can't be started, one
 * whose result won't survive the trip back, and one that outruns its timeout
 * (default 60s, `->timeout($seconds)`) all arrive at `failed()` rather than
 * leaving the UI waiting on a result that isn't coming.
 *
 * `AsyncTask::all([...])` runs several closures side by side, and its
 * wait() blocks the handler until they are done, with the results.
 * {@see PendingAsyncTaskGroup} has all the rules a group keeps.
 *
 * Or subclass it (Job-like, but NOT a queued job — this never touches the
 * standard queue or a database):
 *
 * ```php
 * class BuildReport extends AsyncTask
 * {
 *     public function handle(int $month): array { ... }
 * }
 *
 * BuildReport::dispatch($month)->finished(fn ($result) => $this->report = $result);
 * ```
 *
 * @see PendingAsyncTask
 * @see docs/async-task-design.md
 */
class AsyncTask
{
    protected static ?FakeAsyncTask $fake = null;

    /**
     * Dispatch a background task.
     *
     * On the base class, the first argument is the work: a closure. On a
     * subclass, the arguments are forwarded to the subclass's `handle()`
     * in the background context.
     *
     * Work that uses `$this` takes a copy of it along and runs on that. What
     * it assigns there the screen never sees. Set the state of the screen
     * in `finished()`, as that is handed what the work returned there.
     */
    public static function dispatch(mixed ...$args): PendingAsyncTask
    {
        if (static::class === self::class) {
            $work = $args[0] ?? null;

            if (! $work instanceof Closure) {
                throw new \InvalidArgumentException(
                    'AsyncTask::dispatch() expects a closure. To dispatch a task class, '
                    .'extend AsyncTask and call YourTask::dispatch(...$args).'
                );
            }

            return PendingAsyncTask::forClosure($work);
        }

        return PendingAsyncTask::forTask(static::class, $args);
    }

    /**
     * Run closures side by side, each as a task of its own, and hear of them once.
     *
     * @see PendingAsyncTaskGroup
     *
     * @param  array<array-key, Closure>  $work
     *
     * @throws \InvalidArgumentException when a value is no closure
     */
    public static function all(array $work): PendingAsyncTaskGroup
    {
        return new PendingAsyncTaskGroup($work);
    }

    // ── Testing ─────────────────────────────────────

    /**
     * Swap the async lane for an in-process fake that runs tasks inline and
     * records every dispatch. Returns the fake for assertions.
     */
    public static function fake(): FakeAsyncTask
    {
        return static::$fake = new FakeAsyncTask;
    }

    /** The active fake, or null when tasks run for real. */
    public static function fakeInstance(): ?FakeAsyncTask
    {
        return static::$fake;
    }

    public static function isFaked(): bool
    {
        return static::$fake !== null;
    }

    /** Restore real dispatch (test teardown). */
    public static function clearFake(): void
    {
        static::$fake = null;
    }
}
