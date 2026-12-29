<?php

namespace Native\Mobile\Edge\Functions;

use InvalidArgumentException;
use Native\Mobile\Edge\SharedValue;

/**
 * An expression as the list of steps native goes through on every frame.
 *
 * Each value and number goes on a stack, and a step takes what it works on
 * from the top. There is nothing to jump to and nothing that repeats, so a
 * program takes as long as it is. Written down, `$x * 2 + $y` is
 * `__sv:1:0|mul:2|__sv:2:5|add`, for the values 1 and 2 at 0 and 5.
 *
 * Keep the steps in step with `SharedValueFormula` in Swift and Kotlin.
 *
 * @internal
 */
final class Program
{
    /** More than any function needs, and few enough to work out every frame. */
    public const MAX_STEPS = 1000;

    /** Steps on the number on top. */
    private const ONE = [
        'not', 'abs', 'sqrt', 'exp', 'log', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan',
        'floor', 'ceil', 'round', 'trunc', 'finite',
    ];

    /** @var list<array{string, mixed}> */
    private array $steps = [];

    /** @var array<int, SharedValue> Every value it reads, by id. */
    private array $values = [];

    /** @var array<string, int> How often each expression is used. Empty when none can be used twice. */
    private array $uses = [];

    /** @var array<string, int> The slot of each one that is kept for later. */
    private array $slots = [];

    public function __construct(Expression $expression)
    {
        if ($expression->joins) {
            $this->count($expression);
        }

        $this->write($expression);

        if (count($this->steps) > self::MAX_STEPS) {
            throw new InvalidArgumentException('This is too much to work out on every frame: '.count($this->steps).' steps, where '.self::MAX_STEPS.' is the most.');
        }
    }

    private function count(Expression $expression): void
    {
        $key = $expression->key();
        $this->uses[$key] = ($this->uses[$key] ?? 0) + 1;

        if ($this->uses[$key] === 1) {
            array_map($this->count(...), $expression->args);
        }
    }

    private function write(Expression $expression): void
    {
        $key = $this->uses === [] ? null : $expression->key();

        if ($key !== null && isset($this->slots[$key])) {
            $this->steps[] = ['get', $this->slots[$key]];

            return;
        }

        $args = $expression->args;
        $number = null;

        // A number on the right goes along with the step.
        if (count($args) === 2 && $args[1]->op === 'number') {
            $number = $args[1]->data;
            array_pop($args);
        }

        // One on the left goes under the other, so that a program starts with
        // a value, which is what native knows it by.
        if (count($args) === 2 && $args[0]->op === 'number') {
            $this->write($args[1]);
            $this->steps[] = ['under', $args[0]->data];
        } else {
            array_map($this->write(...), $args);
        }

        if ($expression->op === 'value') {
            $this->values[$expression->data->id] ??= $expression->data;
        }

        $this->steps[] = [$expression->op, $number ?? $expression->data];

        if ($key !== null && $this->uses[$key] > 1 && $expression->op !== 'number') {
            $this->steps[] = ['let', $this->slots[$key] = count($this->slots)];
        }
    }

    /** @return list<SharedValue> */
    public function values(): array
    {
        return array_values($this->values);
    }

    /** The result for the numbers PHP has. */
    public function result(): float
    {
        $stack = [];
        $kept = [];

        foreach ($this->steps as [$op, $data]) {
            if ($op === 'value' || $op === 'number' || $op === 'get') {
                $stack[] = match ($op) {
                    'value' => $data->value(),
                    'number' => $data,
                    'get' => $kept[$data],
                };

                continue;
            }

            $top = array_pop($stack);

            if ($op === 'let') {
                $kept[$data] = $top;
            } elseif ($op === 'under') {
                $stack[] = $data;
            }

            $stack[] = match (true) {
                $op === 'let', $op === 'under' => $top,
                $op === 'interp' => self::interpolate($top, ...$data),
                $op === 'clamp' => max($data[0], min($data[1], $top)),
                $op === 'if' => self::choose($top, array_pop($stack), array_pop($stack)),
                in_array($op, self::ONE, true) => self::one($op, $top),
                $data !== null => self::two($op, $top, $data),
                default => self::two($op, array_pop($stack), $top),
            };
        }

        return $stack[0];
    }

    /**
     * Wire format: `__sv:{id}` and the steps, with a `|` between each two. In
     * a formula over several values each id carries where the value starts,
     * for one native has no number for yet.
     */
    public function __toString(): string
    {
        $several = count($this->values) > 1;

        return implode('|', array_map(fn (array $step) => match ($step[0]) {
            'value' => '__sv:'.$step[1]->id.($several ? ':'.self::written($step[1]->value()) : ''),
            'interp' => 'interp:'.implode(',', array_map(self::written(...), $step[1][0])).':'.implode(',', array_map(self::written(...), $step[1][1])).($step[1][2] === null ? '' : ':'.$step[1][2]),
            'clamp' => 'clamp:'.implode(',', array_map(self::written(...), $step[1])),
            default => $step[0].($step[1] === null ? '' : ':'.self::written($step[1])),
        }, $this->steps));
    }

    /** As short as it goes without losing any of it. */
    private static function written(float $number): string
    {
        return is_finite($number) ? json_encode($number, JSON_THROW_ON_ERROR) : '0';
    }

    /** One step on numbers that don't move. */
    public static function step(string $op, float ...$numbers): float
    {
        return self::one('finite', count($numbers) === 1 ? self::one($op, $numbers[0]) : self::two($op, ...$numbers));
    }

    private static function choose(float $else, float $then, float $condition): float
    {
        return $condition != 0 ? $then : $else;
    }

    private static function one(string $op, float $a): float
    {
        return match ($op) {
            'not' => $a == 0 ? 1.0 : 0.0,
            'round' => ($a < 0 ? -1 : 1) * floor(abs($a) + 0.5),
            // `(int)`, which makes 0 of what isn't a number.
            'trunc' => is_finite($a) ? ($a < 0 ? ceil($a) : floor($a)) : 0.0,
            'finite' => is_finite($a) ? $a : 0.0,
            default => $op($a),
        };
    }

    private static function two(string $op, float $a, float $b): float
    {
        return (float) match ($op) {
            'add' => $a + $b,
            'sub' => $a - $b,
            'mul' => $a * $b,
            'div' => $b == 0 ? 0 : $a / $b,
            'mod' => $b == 0 ? 0 : fmod($a, $b),
            // PHP warns about this one, for what is an infinity elsewhere.
            'pow' => $a == 0 && $b < 0 ? INF : pow($a, $b),
            // Adding 0 takes the minus off -0, which would turn an angle at rest around.
            'atan2' => atan2($a + 0.0, $b + 0.0),
            'min' => min($a, $b),
            'max' => max($a, $b),
            'lt' => $a < $b,
            'lte' => $a <= $b,
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'eq' => $a == $b,
            'ne' => $a != $b,
            'and' => $a != 0 && $b != 0,
            'or' => $a != 0 || $b != 0,
        };
    }

    private static function interpolate(float $v, array $input, array $output, ?string $extend): float
    {
        $last = count($input) - 1;

        // The two stops it lies between, or that it carries on the line of.
        if ($v <= $input[0]) {
            $i = $extend === 'below' || $extend === 'both' ? 1 : 0;
        } elseif ($v > $input[$last]) {
            $i = $extend === 'above' || $extend === 'both' ? $last : $last + 1;
        } else {
            for ($i = 1; $v > $input[$i]; $i++);
        }

        if ($i === 0 || $i > $last || $input[$i] === $input[$i - 1]) {
            return $output[$i === 0 || ($i === 1 && $v <= $input[0]) ? 0 : min($i, $last)];
        }

        return $output[$i - 1] + ($v - $input[$i - 1]) / ($input[$i] - $input[$i - 1]) * ($output[$i] - $output[$i - 1]);
    }
}
