<?php

namespace Native\Mobile\Support;

use Closure;
use Laravel\SerializableClosure\SerializableClosure;
use ReflectionFunction;

/**
 * Looks through what the work of an async task takes along to another PHP
 * for a value that would not arrive there. A resource is such a value:
 * serialize() writes it as the integer 0 and says nothing about it.
 *
 * @internal
 */
class AsyncTaskCaptures
{
    /**
     * Name what holds a resource in a work envelope, as the developer
     * wrote it: a variable the closure captured, or an argument of
     * the task. Null says that nothing in the envelope has one.
     */
    public static function holdingResource(array $work): ?string
    {
        $walk = new SerializedWalk(closures: static::captures(...), wrappers: [SerializableClosure::class]);

        foreach (static::named($work) as $name => $value) {
            $seen = [];

            if ($walk->first($value, static fn (mixed $value) => is_resource($value) || gettype($value) === 'resource (closed)' ? true : null, $seen) !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * What an envelope takes along, each value under the name it has in the code.
     *
     * @return array<string, mixed>
     */
    protected static function named(array $work): array
    {
        if (($work['kind'] ?? null) === 'task') {
            $named = [];

            foreach (array_values((array) ($work['args'] ?? [])) as $position => $argument) {
                $named[sprintf('Argument %d of %s::dispatch()', $position + 1, (string) ($work['task'] ?? 'the task'))] = $argument;
            }

            return $named;
        }

        $named = [];

        foreach (static::captures($work['closure'] ?? null) as $variable => $value) {
            $named["The captured variable \${$variable}"] = $value;
        }

        return $named;
    }

    /**
     * The variables a closure captured, by name. A wrapped closure is
     * asked for the one it wraps so that its source is not written
     * out here a first time, and then once more by serialize().
     *
     * @return array<string, mixed>
     */
    protected static function captures(mixed $closure): array
    {
        if ($closure instanceof SerializableClosure) {
            $closure = $closure->getClosure();
        }

        return $closure instanceof Closure ? (new ReflectionFunction($closure))->getClosureUsedVariables() : [];
    }
}
