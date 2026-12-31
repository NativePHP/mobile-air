<?php

namespace Native\Mobile\Support;

use Closure;
use ReflectionReference;
use Serializable;
use UnitEnum;

/**
 * A walk through what serialize() writes of a value, looking for what
 * would not arrive in the other PHP. Every object and reference is
 * looked into once, so a value that holds itself ends the walk.
 *
 * @internal
 */
final class SerializedWalk
{
    /**
     * @param  (Closure(Closure, array<int|string, object>): array<array-key, mixed>)|null  $closures  how a closure is read: what it takes along, by name, given the objects looked into so far. Without it a closure is read as any other object.
     * @param  list<class-string>  $wrappers  the classes that wrap a closure and are read as the closure they hold
     */
    public function __construct(
        private readonly ?Closure $closures = null,
        private readonly array $wrappers = [],
    ) {}

    /**
     * The first answer of $visit that is not null, or null once all is walked.
     * $visit is handed each value but a scalar, with what serialize() nests
     * in it, or null when it nests nothing, then its path and its depth.
     *
     * A path is written only when the walk starts with one, the name of
     * a variable, and it goes on by property, by key and by closure.
     *
     * @param  Closure(mixed, array<array-key, mixed>|null, string|null, int): mixed  $visit
     * @param  array<int|string, object>  $seen  each object looked into and each reference followed, kept so that no id is given out twice
     */
    public function first(mixed $value, Closure $visit, array &$seen, ?string $path = null, int $depth = 0): mixed
    {
        foreach ($this->wrappers as $wrapper) {
            if ($value instanceof $wrapper) {
                $value = $value->getClosure();

                break;
            }
        }

        if (is_object($value)) {
            if (isset($seen[spl_object_id($value)])) {
                return null;
            }

            $seen[spl_object_id($value)] = $value;
        }

        $nested = match (true) {
            $value instanceof Closure && $this->closures !== null => ($this->closures)($value, $seen),
            is_object($value) => self::serializedState($value),
            is_array($value) && $value !== [] => $value,
            default => null,
        };

        $found = $visit($value, $nested, $path, $depth);

        if ($found !== null || $nested === null) {
            return $found;
        }

        foreach ($nested as $key => $item) {
            if ($item === null || is_scalar($item) || ! self::firstVisit($nested, $key, $seen)) {
                continue;
            }

            $found = $this->first($item, $visit, $seen, $path === null ? null : $path.self::step($value, $key), $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What serialize() takes of an object: what its __serialize() answers,
     * or the properties that __sleep() names, or all of its properties.
     * It is null for an enum case, and for one that is Serializable.
     * PHP nests no value in either, so neither counts as a level.
     *
     * @return array<array-key, mixed>|null
     */
    private static function serializedState(object $object): ?array
    {
        if (method_exists($object, '__serialize')) {
            return $object->__serialize();
        }

        if ($object instanceof Serializable || $object instanceof UnitEnum) {
            return null;
        }

        $properties = (array) $object;

        if (! method_exists($object, '__sleep')) {
            return $properties;
        }

        $kept = array_flip($object->__sleep());

        return array_filter($properties, fn (string $key) => isset($kept[self::propertyName($key)]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether to look into an item of an array, which is a no for an item
     * reached by a reference that was followed already, since an array
     * can hold itself that way, and the walk would then never stop.
     *
     * @param  array<int|string, object>  $seen  each object looked into and each reference followed
     */
    private static function firstVisit(array $nested, int|string $key, array &$seen): bool
    {
        $reference = ReflectionReference::fromArrayElement($nested, $key);

        if ($reference === null) {
            return true;
        }

        $id = 'reference '.$reference->getId();

        if (isset($seen[$id])) {
            return false;
        }

        $seen[$id] = $reference;

        return true;
    }

    /** How the path goes on from a value to what it holds under a key. */
    private static function step(mixed $value, int|string $key): string
    {
        return match (true) {
            $value instanceof Closure => "'s \${$key}",
            is_object($value) && is_string($key) => '->'.self::propertyName($key),
            default => '['.var_export($key, true).']',
        };
    }

    /** A private or protected property is keyed by its class or a star between NUL bytes, then its name. */
    private static function propertyName(string $key): string
    {
        $at = strrpos($key, "\0");

        return $at === false ? $key : substr($key, $at + 1);
    }
}
