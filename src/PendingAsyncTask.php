<?php

namespace Native\Mobile;

use Closure;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Native\Mobile\Concerns\StartsWhenLetGo;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Async\AsyncTaskFailed;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Support\AsyncTaskCaptures;
use Native\Mobile\Support\AsyncTaskRegistry;
use Native\Mobile\Support\AsyncTaskRunner;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\NativeCallbacks;
use ReflectionFunction;
use Throwable;

/**
 * Fluent handle for a dispatched {@see AsyncTask}. Collects the completion
 * callbacks, then starts the task — the task begins when this object is
 * destroyed at the end of the dispatch statement (mirroring the Pending*
 * builders), or when `start()` is called explicitly.
 *
 * ```php
 * AsyncTask::dispatch(static fn () => slow())
 *     ->finished(fn ($result) => $this->value = $result)   // component-scoped
 *     ->failed(fn (\Throwable $e) => $this->error = $e->getMessage());
 *
 * // Or, to react no matter which screen is showing (shared chrome, mini-player):
 * AsyncTask::dispatch(static fn () => slow())->shared('value-ready');
 * // ...handled anywhere via #[On('value-ready')] or ->on('value-ready', ...).
 * ```
 */
class PendingAsyncTask
{
    use StartsWhenLetGo;

    /** Default watchdog window for a dispatched task, in seconds. */
    public const DEFAULT_TIMEOUT = 60;

    protected string $id;

    /** @var array{kind: string, ...} */
    protected array $work;

    protected ?Closure $finishedCallback = null;

    protected ?Closure $failedCallback = null;

    protected ?string $sharedAlias = null;

    protected bool $anyScreen = false;

    /**
     * Seconds the task may run before the background lane is declared hung and
     * `->failed()` fires with a timeout. 0 disables the watchdog.
     */
    protected int $timeout = self::DEFAULT_TIMEOUT;

    /** The work as serializeAhead() wrote it, kept until start() takes it. */
    protected ?string $serialized = null;

    protected function __construct(array $work)
    {
        $this->id = (string) Str::uuid();
        $this->work = $work;
    }

    /**
     * Build a pending task from a user closure. The closure must be static —
     * it runs in a separate interpreter, so a `$this`-bound closure can't cross
     * and is rejected here, in the handler, rather than failing silently later.
     */
    public static function forClosure(Closure $work): self
    {
        static::ensureStatic($work);

        return new self(['kind' => 'closure', 'closure' => new SerializableClosure($work)]);
    }

    /**
     * Refuse a work closure that is bound to an object.
     *
     * @internal
     *
     * @throws \InvalidArgumentException when the closure is bound to an object
     */
    public static function ensureStatic(Closure $work): void
    {
        if ((new ReflectionFunction($work))->getClosureThis() !== null) {
            throw new \InvalidArgumentException(
                'The async work closure must be static (declare it `static function () { ... }`). '
                .'It runs on a separate PHP thread and cannot capture $this or share component state. '
                .'Use ->finished() to update state back on the UI thread.'
            );
        }
    }

    /** @internal The message of a task that passed its deadline. */
    public static function timeoutMessage(int $seconds): string
    {
        return "The async task did not complete within {$seconds} seconds.";
    }

    /**
     * Build a pending task from an {@see AsyncTask} subclass. The subclass is
     * instantiated fresh in the background context and its `handle(...$args)`
     * invoked there; `$args` must be serializable.
     *
     * @param  class-string  $taskClass
     */
    public static function forTask(string $taskClass, array $args): self
    {
        // Same reasoning as the static-closure guard: fail in the handler where
        // the developer can see it, not as a generic ->failed() from a
        // background thread whose only symptom is "Call to undefined method".
        if (! method_exists($taskClass, 'handle')) {
            throw new \InvalidArgumentException(
                "[{$taskClass}] must declare a handle() method to be dispatched as an async task. "
                .'Its arguments are forwarded to handle() in the background context.'
            );
        }

        return new self(['kind' => 'task', 'task' => $taskClass, 'args' => array_values($args)]);
    }

    public function getId(): string
    {
        return $this->id;
    }

    // ── Completion callbacks ────────────────────────

    /**
     * Run `$callback($result)` on the UI thread when the task completes,
     * rebound to the live component. Dropped if the originating screen is no
     * longer topmost — see `shared()` to opt out of that.
     */
    public function finished(Closure $callback): static
    {
        $this->finishedCallback = $callback;

        return $this;
    }

    /**
     * Run `$callback($exception)` on the UI thread if the task throws. The
     * argument is an {@see AsyncTaskException} carrying the original message and
     * class. Same screen-scoping as `finished()`.
     */
    public function failed(Closure $callback): static
    {
        $this->failedCallback = $callback;

        return $this;
    }

    /**
     * Deliver the result as a named global event instead of a component-scoped
     * callback, so it's handled no matter which screen is active (useful for a
     * component whose UI is shared across screens). Handle it anywhere with
     * `#[On($alias)]` or `->on($alias, ...)`. The event payload carries the
     * task `id`, a `status` ('finished'|'failed'), and either `result` or the
     * failure fields.
     */
    public function shared(string $alias): static
    {
        $this->sharedAlias = $alias;

        return $this;
    }

    /**
     * Run `finished()` / `failed()` on whichever screen is showing when the
     * task completes, instead of dropping them once the dispatching screen
     * has gone. For app-wide work that has no screen of its own (a
     * background refresh started at launch, say). The callbacks should not
     * touch `$this`, since it will be whatever screen is on top.
     */
    public function anyScreen(): static
    {
        $this->anyScreen = true;

        return $this;
    }

    /**
     * How long the task may run before it's treated as hung, in seconds
     * (default {@see DEFAULT_TIMEOUT}). When the deadline passes with nothing
     * delivered, `->failed()` fires with a timeout {@see AsyncTaskException} so
     * the UI can stop waiting. Pass 0 for a task that may legitimately run for
     * as long as it likes — nothing will ever un-stick its spinner.
     *
     * The work itself is NOT killed on device (a PHP interpreter mid-task can't
     * be interrupted safely); the timeout unblocks the UI, and a late completion
     * for a task already reported as failed is discarded.
     */
    public function timeout(int $seconds): static
    {
        $this->timeout = max(0, $seconds);

        return $this;
    }

    // ── Lifecycle ───────────────────────────────────

    /**
     * Start the task. Idempotent. Normally called automatically on destruct so
     * chained `finished()`/`failed()` are registered first.
     */
    public function start(): bool
    {
        if ($this->started) {
            return false;
        }

        $this->started = true;

        // The work is serialized first, so work that cannot be
        // sent throws before the task is in the registry or
        // among the callbacks, so nothing needs undoing.
        //
        // The fake takes this step too, so it refuses what the app refuses,
        // in the same words, before the work runs. A group took the step
        // for all of its tasks already, before the first one started.
        $payload = $this->serialized ?? $this->serializedWork();
        $this->serialized = null;

        if (AsyncTask::isFaked()) {
            return $this->startFaked($payload);
        }

        // Scope this task to the component that dispatched it, unless shared.
        $origin = $this->sharedAlias === null && ! $this->anyScreen ? NativeComponent::active() : null;
        AsyncTaskRegistry::register($this->id, $origin, $this->sharedAlias);

        // Register the completion callbacks so they can be resolved when the
        // event arrives. Memory-only (durable: false): the task payload and its
        // scope metadata are RAM/temp-file bound anyway, so a process kill loses
        // the task regardless — a durable cache copy would only buy a SQLite
        // write per dispatch on the UI thread with nothing to survive to.
        if ($this->finishedCallback !== null) {
            NativeCallbacks::register($this->id, AsyncTaskFinished::class, $this->finishedCallback, durable: false);
        }
        if ($this->failedCallback !== null) {
            NativeCallbacks::register($this->id, AsyncTaskFailed::class, $this->failedCallback, durable: false);
        }

        // A refused dispatch (no executor, no free slot, no bridge, no app key
        // to seal the payload with) has to fail HERE — nothing else will ever
        // report on a task that never started.
        try {
            $dispatched = AsyncTaskTransport::dispatch($this->id, $payload, $this->watchdog());
        } catch (Throwable $e) {
            $this->failLocally($e->getMessage(), $e::class);

            return false;
        }

        if (! $dispatched) {
            $this->failLocally(
                'The async task could not be started — the background lane is not available.',
                'RuntimeException',
            );

            return false;
        }

        return true;
    }

    /**
     * Serialize the work now, as start() would, and keep it for start().
     * A group does that for each of its tasks, before any one starts,
     * so work that cannot be sent stops the group before any runs.
     *
     * From here on the task starts only when start() is
     * called, and never as it's let go of, even when
     * this method throws. The fake does the same.
     *
     * @internal
     *
     * @param  int|string  $key  the key of the work in its group, which the message names
     *
     * @throws \InvalidArgumentException when the work cannot be serialized
     */
    public function serializeAhead(int|string $key): static
    {
        $this->startsWhenLetGo = false;

        $this->serialized = $this->serializedWork($key);

        return $this;
    }

    /**
     * The work envelope as it leaves this PHP. A capture that serialize()
     * refuses throws in here, and so does one that it would write with
     * no complaint and then lose on the way, as it does a resource.
     *
     * @param  int|string|null  $key  the key of the work in its group, which the message names
     *
     * @throws \InvalidArgumentException when the work cannot be serialized
     */
    protected function serializedWork(int|string|null $key = null): string
    {
        $work = $key === null ? 'The async work' : "The async work under [{$key}]";

        try {
            $resource = AsyncTaskCaptures::holdingResource($this->work);

            if ($resource === null) {
                return serialize($this->work);
            }
        } catch (Throwable $e) {
            throw new \InvalidArgumentException(
                "{$work} could not be serialized: ".rtrim($e->getMessage(), '.').'. '
                .'What the work takes along must survive serialize(). Pass it plain values, and load the rest inside the work.',
                0,
                $e
            );
        }

        throw new \InvalidArgumentException(
            "{$work} could not be serialized: {$resource} holds a resource, such as an open file or a connection. "
            .'A resource cannot leave this PHP. Open it inside the work instead.'
        );
    }

    /**
     * The timeout contract handed to the background lane's watchdog: the
     * deadline plus the completion to post if it passes. Native holds the
     * payload and posts it, so it never has to know how a failure event is
     * shaped. It posts under the name of AsyncTaskFailed and with this
     * task's id whatever the call says, as a page can make the call too.
     * The name is still sent for native projects installed before that.
     *
     * @return array{timeout: int, timeoutEvent: string, timeoutPayload: array}|array{}
     */
    protected function watchdog(): array
    {
        if ($this->timeout <= 0) {
            return [];
        }

        return [
            'timeout' => $this->timeout,
            'timeoutEvent' => AsyncTaskFailed::class,
            'timeoutPayload' => [
                'id' => $this->id,
                'exceptionClass' => 'RuntimeException',
                'message' => static::timeoutMessage($this->timeout),
                'trace' => null,
                'timedOut' => true,
            ],
        ];
    }

    /**
     * Report a failure that happened on THIS side of the bridge — the task never
     * reached a background context, so no completion event is coming. Fires the
     * `failed()` callback directly (we're still on the UI thread, inside the
     * dispatching handler, so a state change here still paints).
     */
    protected function failLocally(string $message, string $exceptionClass): void
    {
        AsyncTaskRegistry::forget($this->id);
        NativeCallbacks::forget($this->id);

        $callback = $this->failedCallback;

        if ($callback === null) {
            // Nothing to tell; at least make it visible in the log rather than
            // letting the dispatch evaporate.
            error_log('[nativephp] async task '.$this->id.': '.$message);

            return;
        }

        $callback(new AsyncTaskException($message, $exceptionClass));
    }

    /**
     * Test path: run the work inline and invoke the callbacks directly, so
     * tests exercise the finished/failed flow without any threads or bridge.
     */
    protected function startFaked(string $serialized): bool
    {
        $fake = AsyncTask::fakeInstance();
        $fake?->record($this->id, $this->work, $this->sharedAlias);

        try {
            // Round-trip the task ARGUMENTS the way the transport does, not just
            // the result: on a device the envelope crosses via a temp file, so
            // the task gets a deep copy of what it was handed. Running the
            // original array here would share those objects by identity and let
            // a test pass on mutations a device would never see.
            //
            // The closure is deliberately NOT round-tripped. Unserializing one
            // re-evaluates its source in the namespace ReflectionClosure reports
            // — which for a closure written in a Pest test file is Pest's
            // compiled namespace, not the global one it was written in, so an
            // unqualified `new RuntimeException` resolves somewhere that doesn't
            // exist. That's an artifact of re-evaluating a test-file closure in
            // this process, not something a device does, and reproducing it here
            // would fail tests over a problem real dispatches don't have.
            $work = $this->work['kind'] === 'task' ? unserialize($serialized) : $this->work;

            // Then round-trip the result exactly as the completion event would,
            // so a test can't pass on a value that wouldn't survive the hop.
            $result = AsyncTaskRunner::normalizeResult(AsyncTaskRunner::invoke($work));
        } catch (Throwable $e) {
            $this->settled = true;

            if ($this->failedCallback !== null) {
                ($this->failedCallback)(new AsyncTaskException($e->getMessage(), $e::class, $e->getTraceAsString()));
            }

            return true;
        }

        $this->settled = true;

        // The callback runs outside the try, so what
        // finished() throws leaves start(), to be
        // seen, and is not handed to failed().
        if ($this->finishedCallback !== null) {
            ($this->finishedCallback)($result);
        }

        return true;
    }

    /**
     * The work envelope — exposed for the test fake and assertions.
     *
     * @return array{kind: string, ...}
     */
    public function work(): array
    {
        return $this->work;
    }

    public function sharedAlias(): ?string
    {
        return $this->sharedAlias;
    }
}
