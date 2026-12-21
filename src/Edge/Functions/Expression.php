<?php

namespace Native\Mobile\Edge\Functions;

use Native\Mobile\Edge\SharedValue;

/**
 * A sum over shared values, as a tree: what `interpolate()`, `add()` and the
 * others build up, and what a function given to `map()` or `derive()` is
 * compiled to. `Program` works it out and writes it down for native.
 *
 * @internal
 */
final class Expression
{
    /** Steps that mean the same as another with its two numbers swapped. */
    private const MIRRORED = [
        'add' => 'add', 'mul' => 'mul', 'min' => 'min', 'max' => 'max', 'eq' => 'eq', 'ne' => 'ne', 'and' => 'and', 'or' => 'or',
        'lt' => 'gt', 'gt' => 'lt', 'lte' => 'gte', 'gte' => 'lte',
    ];

    /** The same for every expression that is the same sum. */
    public readonly string $key;

    /**
     * @param  string  $op  `value` for a shared value, `number`, or a step of `Program`
     * @param  list<self>  $args
     * @param  mixed  $data  the shared value, the number, or what else the step takes
     */
    private function __construct(
        public readonly string $op,
        public readonly array $args = [],
        public readonly mixed $data = null,
    ) {
        $this->key = md5(json_encode([
            $op,
            $data instanceof SharedValue ? $data->id : $data,
            array_map(fn (self $arg) => $arg->key, $args),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function value(SharedValue $value): self
    {
        return new self('value', data: $value);
    }

    public static function number(float $number): self
    {
        return new self('number', data: $number);
    }

    public static function step(string $op, self|float ...$args): self
    {
        $args = array_map(fn (self|float $arg) => $arg instanceof self ? $arg : self::number($arg), array_values($args));

        if (array_filter($args, fn (self $arg) => $arg->op !== 'number') === []) {
            return self::number(Program::step($op, ...array_map(fn (self $arg) => $arg->data, $args)));
        }

        // A number on the right costs native no step of its own.
        if ($args[0]->op === 'number' && isset(self::MIRRORED[$op])) {
            return new self(self::MIRRORED[$op], array_reverse($args));
        }

        return new self($op, $args);
    }

    public function interpolate(array $input, array $output): self
    {
        return new self('interp', [$this], [$input, $output]);
    }

    public function clamp(float $min, float $max): self
    {
        return new self('clamp', [$this], [$min, $max]);
    }
}
