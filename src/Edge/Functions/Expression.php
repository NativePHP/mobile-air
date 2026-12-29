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

    private ?string $key = null;

    /** Whether two things that move come together somewhere in it. Only then can a part of it be in there twice. */
    public readonly bool $joins;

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
        $moving = 0;
        $joins = false;

        foreach ($args as $arg) {
            $moving += $arg->op === 'number' ? 0 : 1;
            $joins = $joins || $arg->joins;
        }

        $this->joins = $joins || $moving > 1;
    }

    /** The same for every expression that is the same sum. */
    public function key(): string
    {
        return $this->key ??= md5(json_encode([
            $this->op,
            $this->data instanceof SharedValue ? $this->data->id : $this->data,
            array_map(fn (self $arg) => $arg->key(), $this->args),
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

    /** @param 'below'|'above'|'both'|null $extend on which side of the stops it goes on */
    public function interpolate(array $input, array $output, ?string $extend = null): self
    {
        return new self('interp', [$this], [$input, $output, $extend]);
    }

    public function clamp(float $min, float $max): self
    {
        return new self('clamp', [$this], [$min, $max]);
    }
}
