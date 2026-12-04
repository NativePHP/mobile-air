<?php

namespace Native\Mobile\Concurrency;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Support\Arr;
use Illuminate\Support\Defer\DeferredCallback;
use InvalidArgumentException;
use Native\Mobile\AsyncTask;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\ThisCopy;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Laravel's Concurrency on async tasks, as a phone has no other process
 * that could run a closure. run() hands its closures to the group of
 * AsyncTask::all() and waits. defer() lets each run on by itself.
 *
 * @internal
 */
class AsyncTaskDriver implements Driver
{
    /** The name of this driver in Concurrency, also where it is not the default. */
    public const NAME = 'async-task';

    /** Where a wait is refused in a PHP that has no screens of its own. */
    protected const NOT_MAIN = "Concurrency::run() was called in a job, an async task or a web view inside a screen, and none of those can wait for async tasks. Call Concurrency::driver('sync')->run() there, and the closures run one after another.";

    /** Where a wait is refused while this PHP runs no screen. */
    protected const NO_SCREEN = "Concurrency::run() waits for async tasks, and only a native screen can do that. No screen is running here. Call Concurrency::driver('sync')->run(), and the closures run one after another.";

    protected const IN_A_TEST = 'Concurrency::run() runs each closure as an async task, and nothing runs async tasks in a test. Call AsyncTask::fake() first, and the closures run one after another in the test.';

    protected const REFUSED = 'Concurrency::defer() could not start its closures as async tasks: %s';

    protected const NOT_A_CLOSURE = 'Concurrency::%s() expects closures, and [%s] is %s.';

    protected const UNREADABLE = 'Concurrency::run() got back a result that it could not read.';

    /**
     * Run the closures side by side, each as a task, and give back what
     * each returned, under its key. The first one that threw, in the
     * order of the keys, is thrown here, in its class, if it can.
     *
     * @param  Closure|array<array-key, mixed>  $tasks
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException where nothing can wait for a task, or when a task ended without an outcome
     * @throws InvalidArgumentException when a value is no closure, or takes along what cannot go
     */
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        $this->refuseWhereNothingWaits();

        $secrets = [];
        $work = [];

        foreach ($this->closures('run', $tasks) as $key => $closure) {
            $work[$key] = TaskClosure::envelope($closure, $secrets[$key] = random_bytes(32));
        }

        $group = AsyncTask::all($work);

        // The group lets go of the work of a task once that has started.
        unset($work, $closure);

        if ($timeout !== null) {
            $group->timeout($timeout instanceof CarbonInterval ? (int) ceil($timeout->totalSeconds) : $timeout);
        }

        $envelopes = $group->wait();

        // The group keeps what it waited for, so it goes first. Then each
        // envelope goes once it is opened, so only one payload is held
        // beside the results, however many closures this run() has.
        unset($group);

        $results = [];

        foreach (array_keys($envelopes) as $key) {
            $results[$key] = static::open($envelopes[$key], $secrets[$key]);

            unset($envelopes[$key]);
        }

        return $results;
    }

    /**
     * Dispatch each closure as a task with no deadline, and return at
     * once. Nothing waits for it and nobody hears its result. What
     * it throws is reported in the PHP that the closure ran in.
     *
     * Every closure is serialized before the first task starts, so
     * one that cannot be sent means that no task starts at all.
     *
     * The callback that comes back does nothing, since the tasks
     * have started already, and no list of deferred callbacks
     * has it. It is there for the contract, and the chain.
     *
     * @param  Closure|array<array-key, mixed>  $tasks
     *
     * @throws RuntimeException when the dispatch of a task is refused
     * @throws InvalidArgumentException when a value is no closure, or takes along what cannot go
     */
    public function defer(Closure|array $tasks): DeferredCallback
    {
        foreach ($this->closures('defer', $tasks) as $closure) {
            $task = AsyncTask::dispatch(TaskClosure::reported($closure))->timeout(0);

            if (! $task->start()) {
                throw new RuntimeException(sprintf(self::REFUSED, $task->refusal));
            }
        }

        return new DeferredCallback(static fn () => null);
    }

    /**
     * Each closure, by its key, as one that gives it where its task runs.
     *
     * @param  Closure|array<array-key, mixed>  $tasks
     * @return array<array-key, Closure(): Closure>
     *
     * @throws InvalidArgumentException when a value is no closure, or takes along what cannot go
     */
    protected function closures(string $method, Closure|array $tasks): array
    {
        $closures = [];

        foreach (Arr::wrap($tasks) as $key => $task) {
            if (! $task instanceof Closure) {
                throw new InvalidArgumentException(sprintf(self::NOT_A_CLOSURE, $method, $key, get_debug_type($task)));
            }

            $closures[$key] = ThisCopy::sendable($task, "Concurrency::{$method}() cannot send [{$key}] to an async task: ");
        }

        return $closures;
    }

    /**
     * Throw, with what to do instead, where this PHP cannot wait for tasks.
     * The transport decides that, as it does for a wait(), and the words
     * are the ones that fit a developer who calls Concurrency::run().
     *
     * @throws RuntimeException
     */
    protected function refuseWhereNothingWaits(): void
    {
        $refusal = AsyncTask::isFaked() ? null : AsyncTaskTransport::waitRefusal();

        if ($refusal === null) {
            return;
        }

        throw new RuntimeException(match (true) {
            $refusal === AsyncTaskTransport::WAIT_NOT_MAIN => self::NOT_MAIN,
            app()->runningUnitTests() => self::IN_A_TEST,
            default => self::NO_SCREEN,
        });
    }

    /**
     * The work of one closure of run(), in the PHP of its task: what
     * the closure returned or threw, serialized, as it is also by
     * the process which Laravel's driver starts for a closure.
     *
     * @internal
     *
     * @param  Closure(): Closure  $closure
     * @return array{payload: string, check: string}
     */
    public static function envelope(Closure $closure, string $secret): array
    {
        $payload = base64_encode(rescue(
            static fn () => serialize(['successful' => true, 'result' => app()->call($closure())]),
            static fn (Throwable $e) => static::failure($e),
        ));

        return ['payload' => $payload, 'check' => hash_hmac('sha256', $payload, $secret)];
    }

    /**
     * The work of one closure of defer(), where the task runs. What
     * it returns is lost, and anything it throws is reported, as
     * the process Laravel's driver starts reports it as well.
     *
     * @internal
     *
     * @param  Closure(): Closure  $closure
     */
    public static function reported(Closure $closure): void
    {
        rescue(static fn () => app()->call($closure()));
    }

    /**
     * What a closure threw, as Laravel's own driver writes it: the class,
     * the message, and the arguments of a constructor that it declares
     * itself. They go along when serialize() can carry them at all.
     *
     * The trace goes along as well, as text, for the AsyncTaskException
     * that stands in for a class that is not built again, as the one
     * task gives failed() holds the trace of what its work threw.
     */
    protected static function failure(Throwable $e): string
    {
        $failure = ['successful' => false, 'exception' => $e::class, 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString()];
        $parameters = [];

        $reflection = new ReflectionClass($e);
        $constructor = $reflection->getConstructor();

        if ($constructor !== null && $constructor->getDeclaringClass()->getName() === $reflection->getName()) {
            foreach ($constructor->getParameters() as $parameter) {
                $parameters[$parameter->name] = $e->{$parameter->name} ?? null;
            }
        }

        try {
            return serialize($failure + ['parameters' => $parameters]);
        } catch (Throwable) {
            return serialize($failure + ['parameters' => []]);
        }
    }

    /**
     * What one closure gave, read back in the PHP that called run().
     *
     * @throws Throwable what the closure threw, built again
     */
    protected static function open(mixed $envelope, string $secret): mixed
    {
        $payload = is_array($envelope) ? ($envelope['payload'] ?? null) : null;
        $check = is_array($envelope) ? ($envelope['check'] ?? null) : null;

        if (! is_string($payload) || ! is_string($check) || ! hash_equals(hash_hmac('sha256', $payload, $secret), $check)) {
            throw new RuntimeException(self::UNREADABLE);
        }

        $result = unserialize((string) base64_decode($payload, true));

        if (! is_array($result) || ! is_bool($result['successful'] ?? null)) {
            throw new RuntimeException(self::UNREADABLE);
        }

        if ($result['successful']) {
            return $result['result'] ?? null;
        }

        throw static::rebuilt($result);
    }

    /**
     * The exception a closure threw, built again as Laravel's own driver does
     * that. A class that will not be built out of what came back is thrown
     * as AsyncTaskException, which has its name, its message and trace.
     *
     * @param  array<array-key, mixed>  $failure
     */
    protected static function rebuilt(array $failure): Throwable
    {
        ['exception' => $class, 'message' => $message, 'trace' => $trace, 'parameters' => $parameters] = $failure;

        try {
            return new $class(...(array_filter($parameters, fn (mixed $parameter) => $parameter !== null) !== [] ? $parameters : [$message]));
        } catch (Throwable) {
            // Its constructor wants other arguments, so the class
            // name and the message move to AsyncTaskException,
            // the way the failure of a task holds them too.
        }

        return new AsyncTaskException($message, $class, $trace);
    }
}
