<?php

namespace Native\Mobile\Support;

use Illuminate\Contracts\Container\Container;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\UnsignedSerializableClosure;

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
     * Why the work may not leave this PHP, or null if it may. This looks at all that
     * the work takes along: the `$this` its code uses, the variables it captured,
     * those of each closure nested in these, or the arguments of a task class.
     *
     * One walk looks for a resource and for Laravel's container. The application
     * itself holds a resource of its own, so one is noted while the walk goes
     * on, and the container is what is refused there, with its whole path.
     */
    public static function refusal(array $work, ThisCopy $copies): ?string
    {
        $walk = new SerializedWalk(
            closures: $copies->takenAlong(...),
            wrappers: [SerializableClosure::class, UnsignedSerializableClosure::class],
        );
        $holder = null;

        foreach (static::named($work, $copies) as $name => $value) {
            $seen = [];

            $path = $walk->first($value, static function (mixed $value, ?array $nested, ?string $path) use (&$holder, $name): ?string {
                if (is_resource($value) || gettype($value) === 'resource (closed)') {
                    $holder ??= $name;
                }

                return $value instanceof Container ? $path : null;
            }, $seen, $name);

            if ($path !== null) {
                return "{$path} is Laravel's container, so the copy would take the whole application along. Copy what it needs into variables first, and resolve a service inside the work instead.";
            }
        }

        return $holder === null ? null : static::resourceRefusal($holder);
    }

    /** Why the work is refused for a resource, in what is named so in the code. */
    protected static function resourceRefusal(string $holder): string
    {
        if ($holder === '$this') {
            return '$this holds a resource, such as an open file or a connection. Work that uses $this takes the whole object along. Copy what it needs into variables first.';
        }

        $named = str_starts_with($holder, '$') ? "The captured variable {$holder}" : $holder;

        return "{$named} holds a resource, such as an open file or a connection. A resource cannot leave this PHP. Open it inside the work instead.";
    }

    /**
     * What an envelope takes along, each value under the name it has in the code.
     *
     * @return array<string, mixed>
     */
    protected static function named(array $work, ThisCopy $copies): array
    {
        $named = [];

        if (isset($work['closure'])) {
            foreach ($copies->takenAlong(AsyncTaskRunner::closure($work)) as $name => $value) {
                $named["\${$name}"] = $value;
            }
        }

        foreach (array_values((array) ($work['args'] ?? [])) as $position => $argument) {
            $named[sprintf('Argument %d of %s::dispatch()', $position + 1, (string) ($work['task'] ?? 'the task'))] = $argument;
        }

        return $named;
    }
}
