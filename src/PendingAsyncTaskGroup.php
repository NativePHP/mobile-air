<?php

namespace Native\Mobile;

use Closure;
use InvalidArgumentException;
use Native\Mobile\Concerns\StartsWhenLetGo;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Support\AsyncTaskRegistry;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\NativeCallbacks;
use Throwable;
use WeakReference;

/**
 * The handle of {@see AsyncTask::all()}: closures that run side by side,
 * each as a task of its own. One `finished()` gets all their results,
 * under their keys, and the one `failed()` gets the first failure.
 *
 * ```php
 * AsyncTask::all([
 *     'users' => static fn () => User::count(),
 *     'orders' => static fn () => Order::count(),
 * ])
 *     ->finished(fn (array $counts) => $this->counts = $counts)
 *     ->failed(fn (AsyncTaskException $e) => $this->error = $e->getMessage());
 *
 * // Or block the handler until the results are in:
 * $this->counts = AsyncTask::all([...])->wait();
 * ```
 *
 * It starts by itself as the chain ends, or in `wait()`. The
 * first failure settles the group, and each outcome after
 * it is dropped, and so are the tasks not started yet.
 *
 * A task that started by then runs on to
 * its end, as no task can be stopped,
 * but the group drops its outcome.
 *
 * The callbacks run for the screen that started the group. The
 * loop drops them once another screen is on top, as it does
 * those of a single task. A wait() runs them either way.
 *
 * Each task has its own deadline, counted from its own
 * dispatch. The `nativephp.async.max_slots` setting
 * says how many run at once, and the others wait
 * each in turn for a free background context.
 */
class PendingAsyncTaskGroup
{
    use StartsWhenLetGo;

    /** @var array<array-key, Closure> the work of each task, by the key it was given, until the group starts */
    protected array $work = [];

    /** @var list<array-key> the keys all() was given, in its order */
    protected array $keys = [];

    /** @var array<array-key, string> the id of the task of each key, once the group has started */
    protected array $ids = [];

    protected ?Closure $finishedCallback = null;

    protected ?Closure $failedCallback = null;

    protected int $timeout = PendingAsyncTask::DEFAULT_TIMEOUT;

    /** @var array<array-key, mixed> the result of each task that finished, by its key */
    protected array $results = [];

    /** @var WeakReference<NativeComponent>|null the screen the group was started on, which its callbacks run for */
    protected ?WeakReference $origin = null;

    /** What was delivered: the results, or the AsyncTaskException of the failure. */
    protected mixed $outcome = null;

    /** What start() or a wait() threw. A later wait() throws it again at once. */
    protected ?Throwable $thrown = null;

    /** Whether failed() was given the failure. It was not if it was dropped. */
    protected bool $failureTaken = false;

    /** Whether a wait() took over from the loop. The callbacks then run inside it. */
    protected bool $waiting = false;

    /**
     * Every value must be a closure, and a static one. Both are checked here,
     * in the handler, before any task starts, so a group that fails on its
     * third closure leaves no tasks running, with no one to hear of it.
     *
     * @param  array<array-key, mixed>  $work
     *
     * @throws InvalidArgumentException
     */
    public function __construct(array $work)
    {
        foreach ($work as $key => $closure) {
            if (! $closure instanceof Closure) {
                throw new InvalidArgumentException(sprintf(
                    'AsyncTask::all() expects an array of closures, and [%s] is %s. To run a task class, dispatch it on its own.',
                    $key, get_debug_type($closure)
                ));
            }

            PendingAsyncTask::ensureStatic($closure);

            $this->work[$key] = $closure;
        }

        $this->keys = array_keys($this->work);
    }

    /**
     * Run `$callback($results)` once every task has finished, with
     * the results under the keys given to all(), in that order.
     */
    public function finished(Closure $callback): static
    {
        $this->finishedCallback = $callback;

        return $this;
    }

    /**
     * Run `$callback($exception)` at the first task that fails, with the
     * AsyncTaskException that the task's own failed() would be given.
     */
    public function failed(Closure $callback): static
    {
        $this->failedCallback = $callback;

        return $this;
    }

    /**
     * How long each task may take, in seconds, 60 by default. Pass
     * 0 for no deadline. A task that passes it fails the group.
     */
    public function timeout(int $seconds): static
    {
        $this->timeout = max(0, $seconds);

        return $this;
    }

    /**
     * The id of the task for each key, once the group has started.
     *
     * @return array<array-key, string>
     */
    public function ids(): array
    {
        return $this->ids;
    }

    /**
     * Start every task once, in the order of the keys. It starts by itself as
     * the chain ends. A task that is refused fails the group, and the ones
     * after it never start. Answers whether each task was taken to run.
     *
     * The work of every task is serialized before the first one starts,
     * so work that cannot be sent throws here, with no task running.
     * Its message names the key of the closure it could not send.
     *
     * @throws InvalidArgumentException when the work of a task cannot be serialized
     */
    public function start(): bool
    {
        if ($this->started) {
            return false;
        }

        $this->started = true;

        try {
            return $this->startTasks();
        } catch (Throwable $e) {
            // The tasks that did start run on, and nobody hears
            // of them now. A later wait() throws the same at
            // once, as the group has nothing to wait for.
            $this->forgetTasks();
            $this->thrown = $this->settled ? null : $e;

            throw $e;
        }
    }

    /** Start every task, for start(). Answers whether each of them was taken. */
    protected function startTasks(): bool
    {
        // From here on the group keeps the keys and the ids of its tasks. It
        // lets go of the work and of each pending task once it starts, so
        // what the closures captured is then freed once start is over.
        $work = $this->work;
        $this->work = [];

        if ($work === []) {
            $this->settleIfComplete();

            return true;
        }

        $origin = NativeComponent::active();
        $this->origin = $origin === null ? null : WeakReference::create($origin);

        $group = $this;
        $tasks = [];

        foreach ($work as $key => $closure) {
            // Static, so they run as written wherever the outcome lands.
            // The group gets it whichever screen is up, and keeps the
            // callbacks of the app for the screen that started it.
            $tasks[$key] = PendingAsyncTask::forClosure($closure)
                ->anyScreen()
                ->timeout($this->timeout)
                ->finished(static fn (mixed $result) => $group->taskFinished($key, $result))
                ->failed(static fn (AsyncTaskException $e) => $group->taskFailed($e))
                ->serializeAhead($key);
        }

        unset($work);

        foreach (array_keys($tasks) as $key) {
            $this->ids[$key] = $tasks[$key]->getId();

            if ($tasks[$key]->start() && ! AsyncTask::isFaked()) {
                AsyncTaskRegistry::rememberGroupTask($this->ids[$key]);
            }

            unset($tasks[$key]);

            if ($this->outcome instanceof AsyncTaskException && ! AsyncTask::isFaked()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Start the group if it has not started, and block until every task has
     * finished or one has failed. The callback runs inside the wait, and
     * then it gives the results back, or null if `failed()` took one.
     *
     * Without `failed()`, the first failure is thrown. A group that may
     * not be waited for here fails with the reason. A group with its
     * outcome gives that outcome again, as when the loop gave it.
     *
     * @return array<array-key, mixed>|null
     *
     * @throws AsyncTaskException when a task failed and the group has no `failed()`, or a hot reload or a shutdown ended the wait
     * @throws InvalidArgumentException when the work of a task cannot be serialized
     */
    public function wait(): ?array
    {
        if ($this->thrown !== null) {
            throw $this->thrown;
        }

        $refusal = $this->settled || AsyncTask::isFaked() ? null : AsyncTaskTransport::waitRefusal();

        if ($refusal === null) {
            $this->start();
        } else {
            $this->started = true;

            $this->failLocally($refusal);
        }

        if (! $this->settled) {
            $this->await();
        }

        if (! $this->outcome instanceof AsyncTaskException) {
            return $this->outcome;
        }

        return $this->failureTaken ? null : throw $this->outcome;
    }

    /**
     * Wait through the screens for the tasks with no result yet, and hand the
     * group what came, in that order. Each task leaves the registry first,
     * so no outcome of one that runs on reaches the group from then on.
     */
    protected function await(): void
    {
        $this->waiting = true;

        $waiting = array_diff_key($this->ids, $this->results);

        try {
            $outcomes = AsyncTaskTransport::wait(array_values($waiting), $this->timeout);
        } catch (Throwable $e) {
            $this->forgetTasks();
            $this->settled = true;
            $this->thrown = $e;

            throw $e;
        }

        $this->forgetTasks();

        $keys = array_flip($waiting);

        foreach ($outcomes as $id => $outcome) {
            $outcome instanceof AsyncTaskException
                ? $this->taskFailed($outcome)
                : $this->taskFinished($keys[$id], $outcome);
        }
    }

    /**
     * One task finished, and its result is kept under its key, unless
     * the group has an outcome already. Answers whether that ran a
     * callback of the app, since the screen is drawn only then.
     *
     * @internal
     */
    public function taskFinished(int|string $key, mixed $result): bool
    {
        if ($this->settled) {
            return false;
        }

        $this->results[$key] = $result;

        return $this->settleIfComplete();
    }

    /**
     * One task failed. The first failure is the group's outcome, and each one
     * after it is dropped. Answers whether that ran a callback of the app.
     *
     * @internal
     */
    public function taskFailed(AsyncTaskException $exception): bool
    {
        if ($this->settled) {
            return false;
        }

        $this->settled = true;
        $this->outcome = $exception;

        // Nothing from the other tasks reaches the group now. The tasks
        // leave the registry, and with them the callbacks there that
        // hold the group, so it is freed, once nothing else does.
        $this->forgetTasks();

        // A task that has not started yet is dropped.
        foreach (array_diff_key($this->ids, $this->results) as $id) {
            AsyncTaskTransport::forgetPayload($id);
        }

        if ($this->failedCallback === null) {
            NativeRouter::debugLog(sprintf(
                'async task group: a task failed and the group has no failed() to tell. %s: %s',
                $exception->originalClass(), strtok($exception->getMessage(), "\n")
            ));

            return false;
        }

        $failed = $this->forScreen($this->failedCallback);

        if ($failed === null) {
            return false;
        }

        $this->failureTaken = true;

        $failed($exception);

        return true;
    }

    /** Hand finished() every result, once each task has one. Answers whether it ran. */
    protected function settleIfComplete(): bool
    {
        if (count($this->results) < count($this->keys)) {
            return false;
        }

        $this->settled = true;
        $this->outcome = $this->ordered();

        $finished = $this->finishedCallback === null ? null : $this->forScreen($this->finishedCallback);

        if ($finished === null) {
            return false;
        }

        $finished($this->outcome);

        return true;
    }

    /**
     * The callback of the app, as it runs for the screen that
     * started the group, or null if it is dropped instead.
     */
    protected function forScreen(Closure $callback): ?Closure
    {
        if (AsyncTask::isFaked()) {
            return $callback;
        }

        $live = NativeComponent::active();
        $screen = $this->origin === null ? $live : $this->origin->get();

        if ($this->origin !== null && ($screen === null || ($screen !== $live && ! $this->waiting))) {
            NativeRouter::debugLog('async task group: dropped its callback, its screen is no longer topmost');

            return null;
        }

        return AsyncTaskRegistry::bound($callback, $screen);
    }

    /**
     * The results in the order of the keys all() was given,
     * whatever order the tasks finished in. It runs once
     * every task has its result, so each key has one.
     *
     * @return array<array-key, mixed>
     */
    protected function ordered(): array
    {
        return array_replace(array_flip($this->keys), $this->results);
    }

    /**
     * Fail the group that never left this PHP, or may
     * not wait here. Its failed() runs right here,
     * and without one the debug log has a line.
     */
    protected function failLocally(string $message, string $exceptionClass = 'RuntimeException'): void
    {
        $this->taskFailed(new AsyncTaskException($message, $exceptionClass));
    }

    /** Take every task of the group off the screens, so that no outcome of theirs reaches it. */
    protected function forgetTasks(): void
    {
        foreach ($this->ids as $id) {
            AsyncTaskRegistry::forget($id);
            NativeCallbacks::forget($id);
        }
    }
}
