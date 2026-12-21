<?php

namespace Native\Mobile\Edge;

use InvalidArgumentException;
use LogicException;

/**
 * Reanimated-style shared value.
 *
 * Represents a numeric value that lives on the **native side** and is
 * mutated on the UI thread (by gestures, animations, or platform
 * callbacks). PHP only holds an opaque handle (`id`) — per-frame values
 * never cross the PHP/native boundary.
 *
 * Created in PHP via `SharedValue::make($initial)`. Bound to a UI
 * gesture via `<native:gesture-area :pan-y="$value">`. Read from any
 * other element's animatable prop, optionally through a formula:
 *
 *     $drag = SharedValue::make();
 *
 *     <native:gesture-area :pan-y="$drag">
 *         <native:column
 *             :translate-y="$drag"
 *             :opacity="$drag->interpolate([0, 200], [1, 0])"
 *             :scale="$drag->interpolate([0, 200], [1, 0.7])">
 *             Pull me down
 *         </native:column>
 *     </native:gesture-area>
 *
 * PHP can also set it moving. The call returns at once and the native side
 * plays the motion on the UI thread (see `Motion` for delays, sequences and
 * repeats). Make the value once and keep it on the component: one made in
 * `render()` is a new value on every render, and starts over:
 *
 *     public function mount(): void
 *     {
 *         $this->x = SharedValue::make();
 *     }
 *
 *     public function open(): void
 *     {
 *         $this->x->spring(to: 200);
 *     }
 *
 * A new motion takes over from the one that is running, from where the
 * value is, and so does a finger on a gesture area bound to it.
 *
 * The wire format: every SharedValue serializes (via `__toString`) to
 * a compact string with the `__sv:` prefix. `NativeElementCollector`
 * detects this in animation-prop attributes and writes a companion
 * `{prop}_sv` key alongside the literal initial value so the native
 * renderer can subscribe.
 */
class SharedValue
{
    private static int $nextId = 1;

    public readonly int $id;

    /** PHP-side snapshot — updated via `setValue()` when PHP gets a
     *  callback (e.g. drag-end). Per-frame values during gestures DO
     *  NOT round-trip through PHP. */
    private float $value;

    /** Formula chain: list of operations applied to the base shared
     *  value. Empty array == raw binding. */
    private array $formula;

    /** The last value given to `make()` or `setValue()`. */
    private float $assigned;

    /** Whether PHP has animated this value. From then on the native side
     *  holds the current one, and only a bridge call reaches it. */
    private bool $animated = false;

    private function __construct(float $initial, array $formula = [])
    {
        $this->id = self::$nextId++;
        $this->value = $initial;
        $this->assigned = $initial;
        $this->formula = $formula;
    }

    public static function make(float $initial = 0.0): self
    {
        return new self($initial);
    }

    /**
     * Linearly map this value from `$input` range to `$output` range,
     * through as many stops as you give it. Outside the range it stays at
     * the first or last output.
     *
     *     $drag->interpolate([0, 200], [1, 0])           // fade out as drag rises
     *     $drag->interpolate([0, 100, 200], [0, 1, 0])   // in, then out again
     *
     * The input stops run in one direction, up or down.
     */
    public function interpolate(array $input, array $output): self
    {
        $input = array_map(floatval(...), array_values($input));
        $output = array_map(floatval(...), array_values($output));

        if (count($input) < 2 || count($input) !== count($output)) {
            throw new InvalidArgumentException('interpolate() needs at least two input stops, and as many output stops.');
        }

        // The evaluators walk the stops upwards.
        if ($input[0] > $input[count($input) - 1]) {
            $input = array_reverse($input);
            $output = array_reverse($output);
        }

        for ($i = 1; $i < count($input); $i++) {
            if ($input[$i] < $input[$i - 1]) {
                throw new InvalidArgumentException('The input stops of interpolate() must run in one direction.');
            }
        }

        $derived = clone $this;
        $derived->formula = [
            ...$this->formula,
            ['op' => 'interp', 'in' => $input, 'out' => $output],
        ];

        return $derived;
    }

    /** Clamp the value into `[min, max]`. */
    public function clamp(float $min, float $max): self
    {
        $derived = clone $this;
        $derived->formula = [
            ...$this->formula,
            ['op' => 'clamp', 'min' => $min, 'max' => $max],
        ];

        return $derived;
    }

    /** Multiply the value by a constant. */
    public function multiply(float $by): self
    {
        $derived = clone $this;
        $derived->formula = [
            ...$this->formula,
            ['op' => 'mul', 'by' => $by],
        ];

        return $derived;
    }

    /** Add a constant. */
    public function add(float $offset): self
    {
        $derived = clone $this;
        $derived->formula = [
            ...$this->formula,
            ['op' => 'add', 'by' => $offset],
        ];

        return $derived;
    }

    public function value(): float
    {
        // Evaluate the formula chain on the PHP-side value: the initial
        // value, or whatever PHP last passed to setValue(). Gestures move
        // the value natively and never write it back here; a `@drag-end`
        // handler gets the released position as its own arguments.
        $v = $this->value;
        foreach ($this->formula as $step) {
            $v = match ($step['op']) {
                'interp' => self::evalInterp($v, $step['in'], $step['out']),
                'clamp' => max($step['min'], min($step['max'], $v)),
                'mul' => $v * $step['by'],
                'add' => $v + $step['by'],
                default => $v,
            };
        }

        return $v;
    }

    /**
     * Set the value from PHP, e.g. in a `@drag-end` handler to keep where
     * the user let go, or to reset a gesture. The framework never calls
     * this: gesture positions are not written back automatically.
     *
     * It stops a running motion and jumps there. To move there instead, use
     * `timing()` or `spring()`.
     */
    public function setValue(float $value): void
    {
        $this->value = $value;
        $this->assigned = $value;

        // Once animated, the native side has its own number for this value
        // and no longer reads the one published with the elements.
        if ($this->animated) {
            $this->send(Motion::timing($value, ms: 0), $value);
        }
    }

    /**
     * The value a gesture area publishes. The area takes a change of it as
     * a write from PHP and moves the value there itself, which would cut a
     * motion short, so it leaves out where motions are heading.
     *
     * @internal
     */
    public function assignedValue(): float
    {
        return $this->assigned;
    }

    /**
     * Move to `$to` in `$ms` milliseconds. Give `$from` to start somewhere
     * else than where the value is.
     *
     * @param  string|array{0: float, 1: float, 2: float, 3: float}  $easing  see `Motion::timing()`
     */
    public function timing(float $to, int $ms = 300, string|array $easing = 'ease-in-out', ?float $from = null): static
    {
        return $this->animate(Motion::timing($to, $ms, $easing), $from);
    }

    /** Spring to `$to`. See `Motion::spring()`. */
    public function spring(float $to, float $stiffness = 200, float $damping = 20, float $mass = 1, ?float $velocity = null, ?float $from = null): static
    {
        return $this->animate(Motion::spring($to, $stiffness, $damping, $mass, $velocity), $from);
    }

    /**
     * Play motions one after the other:
     *
     *     $x->sequence(Motion::timing(-10, ms: 50), Motion::timing(10, ms: 50), Motion::spring(0));
     */
    public function sequence(Motion ...$motions): static
    {
        return $this->animate(Motion::sequence(...$motions));
    }

    /**
     * Play a motion on the native side, from where the value is now or from
     * `$from`. PHP doesn't wait for it: `value()` is where it ends from here
     * on.
     */
    public function animate(Motion $motion, ?float $from = null): static
    {
        if ($this->formula !== []) {
            throw new LogicException('Animate the SharedValue itself. One returned by interpolate(), clamp(), multiply() or add() follows it.');
        }

        if ($from !== null && ! is_finite($from)) {
            throw new InvalidArgumentException('A motion must start from a finite number.');
        }

        $this->send($motion, $from);
        $this->value = $motion->endsAt($from ?? $this->value);

        return $this;
    }

    /**
     * Stop a running motion where it is. PHP isn't told where that was, so
     * `value()` stays where the motion was heading.
     */
    public function stop(): static
    {
        if ($this->animated && function_exists('nativephp_call')) {
            nativephp_call('SharedValue.Stop', json_encode(['id' => $this->id]));
        }

        return $this;
    }

    /**
     * Without a native side there is nothing to play it, and the next render
     * shows where the motion ends. `initial` is for a value native hasn't
     * seen: it has only been published with its elements so far.
     */
    private function send(Motion $motion, ?float $from): void
    {
        if (! function_exists('nativephp_call')) {
            return;
        }

        nativephp_call('SharedValue.Animate', json_encode(array_filter([
            'id' => $this->id,
            'initial' => $this->value,
            'from' => $from,
            ...$motion->toArray(),
        ], fn ($param) => $param !== null), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        $this->animated = true;
    }

    /**
     * Wire format: `__sv:{id}` for a raw binding, or
     * `__sv:{id}|{op}:{args}|{op}:{args}…` for a formula chain.
     * Designed to fit in a plain string prop slot — no schema changes.
     */
    public function __toString(): string
    {
        $parts = ['__sv:'.$this->id];
        foreach ($this->formula as $step) {
            $parts[] = match ($step['op']) {
                'interp' => 'interp:'.implode(',', $step['in']).':'.implode(',', $step['out']),
                'clamp' => 'clamp:'.$step['min'].','.$step['max'],
                'mul' => 'mul:'.$step['by'],
                'add' => 'add:'.$step['by'],
                default => '',
            };
        }

        return implode('|', $parts);
    }

    /** Keep in step with `SharedValueStore` in Swift and Kotlin. */
    private static function evalInterp(float $v, array $input, array $output): float
    {
        if ($v <= $input[0]) {
            return $output[0];
        }

        for ($i = 1; $i < count($input); $i++) {
            if ($v <= $input[$i]) {
                $t = ($v - $input[$i - 1]) / ($input[$i] - $input[$i - 1]);

                return $output[$i - 1] + $t * ($output[$i] - $output[$i - 1]);
            }
        }

        return $output[count($output) - 1];
    }
}
