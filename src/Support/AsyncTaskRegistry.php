<?php

namespace Native\Mobile\Support;

use Closure;
use Native\Mobile\Edge\NativeComponent;
use ReflectionFunction;

/**
 * Per-task scope metadata for async tasks, held in the persistent runtime's
 * static memory (survives between dispatches, like {@see NativeCallbacks}).
 *
 * Records, keyed by task id:
 *   - `origin`  — a WEAK reference to the component that dispatched the task,
 *                 used to DROP a `finished()`/`failed()` callback when the user
 *                 has navigated away and that screen is no longer topmost. Weak
 *                 rather than an object id, because ids are recycled: a popped
 *                 screen's id can be handed to the next component allocated, and
 *                 an id comparison would then deliver the callback to a
 *                 completely unrelated screen. A weak reference to a freed
 *                 component reads back as null, which is never `=== $this`.
 *   - `shared`  — a named-event alias (from `->shared('alias')`); when set the
 *                 result is delivered as that named event to whatever component
 *                 is active, bypassing the origin-screen check entirely.
 *
 * This is intentionally RAM-only: the native side holds the task payload in a
 * temp file for the life of the task, so a process kill loses the whole task
 * anyway — there is nothing for durable scope metadata to survive to.
 */
class AsyncTaskRegistry
{
    /** @var array<string, array{origin: \WeakReference<object>|null, shared: string|null}> */
    protected static array $scopes = [];

    /** @var array<string, true> the tasks of a group whose outcome has not come in, by id */
    protected static array $groupTasks = [];

    public static function register(string $id, ?object $origin, ?string $shared = null): void
    {
        static::$scopes[$id] = [
            'origin' => $origin !== null ? \WeakReference::create($origin) : null,
            'shared' => $shared,
        ];
    }

    /**
     * @return array{origin: \WeakReference<object>|null, shared: string|null}|null
     */
    public static function scope(string $id): ?array
    {
        return static::$scopes[$id] ?? null;
    }

    /**
     * The component that dispatched a task, or null when it was dispatched
     * outside a component, is unknown, or has since been freed.
     */
    public static function origin(string $id): ?object
    {
        return (static::$scopes[$id]['origin'] ?? null)?->get();
    }

    public static function forget(string $id): void
    {
        unset(static::$scopes[$id]);
    }

    /**
     * Remember that a task belongs to a group, until it has
     * its outcome. The outcome of such a task renders no
     * frame unless a callback of the app runs for it.
     */
    public static function rememberGroupTask(string $id): void
    {
        static::$groupTasks[$id] = true;
    }

    /**
     * Whether a task is one of a group, asked as an outcome of it comes in.
     * This forgets the task, but not when the outcome is its timeout, as
     * the work then goes on, and one more outcome comes once it ends.
     */
    public static function takeGroupTask(string $id, bool $timedOut = false): bool
    {
        $known = isset(static::$groupTasks[$id]);

        if (! $timedOut) {
            unset(static::$groupTasks[$id]);
        }

        return $known;
    }

    /**
     * An async task's finished() or failed() as it runs for $screen, or null
     * when it was written in a component that is no longer mounted there.
     *
     * One written in the screen or in a child that is
     * mounted on it keeps its $this, and any other
     * one is bound to the screen. A static one,
     * and one with no screen run as written.
     *
     * @internal
     */
    public static function bound(Closure $callback, ?NativeComponent $screen): ?Closure
    {
        if ($screen === null) {
            return $callback;
        }

        $reflection = new ReflectionFunction($callback);

        if ($reflection->isStatic()) {
            return $callback;
        }

        $owner = $reflection->getClosureThis();

        if (! $owner instanceof NativeComponent) {
            return Closure::bind($callback, $screen, $screen::class);
        }

        return in_array($owner, iterator_to_array($screen->componentTree(), false), true) ? $callback : null;
    }

    /** Drop all scope metadata (test isolation). */
    public static function flush(): void
    {
        static::$scopes = [];
        static::$groupTasks = [];
    }
}
