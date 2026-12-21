<?php

namespace Native\Mobile\Edge;

use Closure;
use InvalidArgumentException;
use LogicException;
use Native\Mobile\Edge\Functions\Expression;
use Native\Mobile\Edge\Functions\FunctionCompiler;
use Native\Mobile\Edge\Functions\Program;
use WeakReference;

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
 * A formula can take a second value, and a colour can follow one:
 *
 *     :translate-y="$scroll->add($drag)"
 *     :bg="$scroll->interpolateColors([0, 200], ['transparent', 'slate-900'])"
 *
 * Or a function of your own, which runs on the UI thread too (see `map()`
 * and `derive()` for what it can hold):
 *
 *     :translate-x="$drag->map(fn (float $x) => $x < 100 ? $x : 100 + sqrt($x - 100) * 4)"
 *
 * These props take one: `translate-x`, `translate-y`, `scale`, `scale-x`,
 * `scale-y`, `rotate`, `rotate-x`, `rotate-y`, `opacity`, `width`, `height`
 * and `border-radius`; and `bg`, `color` and `border-color` take a colour.
 *
 * Scrolling can drive one too, in points from the start of the content, and
 * so can the device (see `keyboard()`, `tiltX()` and `tiltY()`):
 *
 *     <native:scroll-view :scroll-y="$scroll">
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
 * `finished` runs once the motion has reached its end:
 *
 *     $this->x->timing(to: 400, finished: fn () => $this->remove($id));
 *
 * One that is taken over or stopped never gets there, so it doesn't run.
 * Nor does it when the screen, or the child component it was written in, is
 * no longer showing by then.
 *
 * The wire format: every SharedValue serializes (via `__toString`) to
 * a compact string with the `__sv:` prefix. `NativeElementCollector`
 * detects this in animation-prop attributes and writes a companion
 * `{prop}_sv` key alongside the literal initial value so the native
 * renderer can subscribe.
 */
class SharedValue
{
    /**
     * What native posts when a motion that asked for it has ended. The `__`
     * keeps it out of web views.
     *
     * @internal
     */
    public const FINISHED_EVENT = '__sharedValueFinished';

    /** Ids of the values the device drives. Keep in step with `SharedValueSources` in Swift and Kotlin. */
    private const KEYBOARD = -1;

    private const TILT_X = -2;

    private const TILT_Y = -3;

    private static int $nextId = 1;

    /** @var array<string, WeakReference<self>> The value each motion with a `finished` callback plays on, by its token. */
    private static array $awaiting = [];

    public readonly int $id;

    /** PHP-side snapshot — updated via `setValue()` when PHP gets a
     *  callback (e.g. drag-end). Per-frame values during gestures DO
     *  NOT round-trip through PHP. */
    private float $value;

    /** The formula, for a value that follows others. Null for one that is
     *  a value itself. */
    private ?Expression $expression = null;

    /** The formula as steps, once something has asked for them. */
    private ?Program $program = null;

    /** The last value given to `make()` or `setValue()`. */
    private float $assigned;

    /** Whether PHP has animated this value. From then on the native side
     *  holds the current one, and only a bridge call reaches it. */
    private bool $animated = false;

    private ?Closure $finished = null;

    /** Names the motion `$finished` waits for. Random, as script in a web
     *  view can start motions too and must not be able to end this one. */
    private ?string $token = null;

    /** @var WeakReference<NativeComponent>|null The screen that was showing when the motion started. */
    private ?WeakReference $origin = null;

    private function __construct(float $initial, ?int $id = null)
    {
        $this->id = $id ?? self::$nextId++;
        $this->value = $initial;
        $this->assigned = $initial;
    }

    public static function make(float $initial = 0.0): self
    {
        return new self($initial);
    }

    /**
     * How far the keyboard reaches up from the bottom of the screen, in
     * points, on every frame it moves. 0 while it's hidden.
     *
     * Screens already make room for the keyboard. This is for what should
     * change along with it:
     *
     *     :opacity="SharedValue::keyboard()->interpolate([0, 300], [1, 0])"
     */
    public static function keyboard(): self
    {
        return new self(0.0, id: self::KEYBOARD);
    }

    /**
     * How far the device leans to its right (above 0) or left (below 0), in
     * degrees from -90 to 90, as the reader sees the screen. The sensor only
     * runs while something on screen follows it. With Reduce Motion on, or
     * animations removed, the value stays at the first reading.
     *
     *     :translate-x="SharedValue::tiltX()->interpolate([-30, 30], [-20, 20])"
     */
    public static function tiltX(): self
    {
        return new self(0.0, id: self::TILT_X);
    }

    /**
     * How upright the device is held, in degrees: 0 lying flat, 90 upright,
     * and below 0 upside down. Most people hold a phone at 30 to 60. See
     * `tiltX()` for when it moves.
     */
    public static function tiltY(): self
    {
        return new self(0.0, id: self::TILT_Y);
    }

    /**
     * The id for native to write to, when it is bound to something that
     * drives it. Gesture areas have always taken one with a `$formula`, and
     * write to the value under it.
     *
     * @internal
     */
    public function drivenId(string $by, bool $formula = false): int
    {
        $this->assertOwn("`{$by}` can't drive it");

        if ($this->expression !== null && (! $formula || count($this->program()->values()) > 1)) {
            throw new LogicException("Bind the SharedValue itself to `{$by}`. One returned by interpolate(), add() or another formula follows it.");
        }

        return $this->id;
    }

    private function assertOwn(string $consequence): void
    {
        if ($this->id < 0) {
            throw new LogicException("The device drives this SharedValue, so {$consequence}. Combine it with one from make() instead.");
        }
    }

    /** A derived value doesn't wait for the motion of the one it follows. */
    public function __clone(): void
    {
        $this->finished = $this->token = $this->origin = null;
    }

    public function __destruct()
    {
        $this->forgetFinished();
    }

    /**
     * Without the callback, which can't be serialized, and what is worked out
     * from the rest. A `#[Memo]` component compares its state this way.
     */
    public function __serialize(): array
    {
        return array_diff_key(get_object_vars($this), ['program' => 1, 'finished' => 1, 'token' => 1, 'origin' => 1]);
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
        [$input, $output] = self::stops('interpolate', $input, array_map(floatval(...), $output));

        return $this->following($this->expression()->interpolate($input, $output));
    }

    /**
     * Map this value to a colour, through as many stops as you give it. The
     * colours are the ones the colour attributes take: `red-500`,
     * `black/50`, `transparent`, `#1E293B`.
     *
     *     :bg="$scroll->interpolateColors([0, 120], ['transparent', 'slate-900'])"
     */
    public function interpolateColors(array $input, array $colors): SharedColor
    {
        [$input, $colors] = self::stops('interpolateColors', $input, array_map(SharedColor::parse(...), $colors));

        return new SharedColor($this, $input, $colors);
    }

    /**
     * The stops in rising order, which is how the evaluators walk them.
     *
     * @return array{list<float>, list<mixed>}
     */
    private static function stops(string $method, array $input, array $output): array
    {
        $input = array_map(floatval(...), array_values($input));
        $output = array_values($output);

        if (count($input) < 2 || count($input) !== count($output)) {
            throw new InvalidArgumentException("{$method}() needs at least two input stops, and as many output stops.");
        }

        if ($input[0] > $input[count($input) - 1]) {
            $input = array_reverse($input);
            $output = array_reverse($output);
        }

        for ($i = 1; $i < count($input); $i++) {
            if ($input[$i] < $input[$i - 1]) {
                throw new InvalidArgumentException("The input stops of {$method}() must run in one direction.");
            }
        }

        return [$input, $output];
    }

    /**
     * Run a function of your own on this value, on every frame it moves:
     *
     *     // Follow the finger, but give way less and less past 100.
     *     $drag->map(fn (float $x) => $x < 100 ? $x : 100 + sqrt($x - 100) * 4)
     *
     * PHP never runs while a frame is drawn. The function is translated once,
     * from its source, to steps that the UI thread goes through, so it can
     * hold what those can do: numbers, `+ - * / % **`, comparisons, `&& || !`,
     * `?:`, `match`, `if` and `return`, variables, the maths functions of PHP
     * (`abs`, `min`, `max`, `round`, `floor`, `sqrt`, `sin`, …) and other
     * functions and methods made of the same. Anything else throws here,
     * with the line it's on.
     *
     * What it takes from around it, such as `$this->width`, is read once, now.
     * A SharedValue keeps moving: read one with `->value()`.
     *
     * All numbers are floats, dividing by 0 gives 0, and so does a result
     * that isn't a number.
     *
     * @param  Closure(float): (float|int|bool)  $function
     */
    public function map(Closure $function): self
    {
        return self::worked($function, [$this]);
    }

    /**
     * A value worked out from any number of others by a function of your own,
     * on every frame one of them moves:
     *
     *     SharedValue::derive(fn () => hypot($this->x->value(), $this->y->value()))
     *
     * See `map()` for what the function can hold.
     *
     * @param  Closure(): (float|int|bool)  $function
     */
    public static function derive(Closure $function): self
    {
        return self::worked($function);
    }

    /** @param list<self> $values */
    private static function worked(Closure $function, array $values = []): self
    {
        $expression = FunctionCompiler::compile($function, $values);

        // Nothing in it moves right now, as in `$this->open ? $x->value() : 0`.
        if ($expression->op === 'number') {
            return self::make($expression->data);
        }

        return (new Program($expression))->values()[0]->following($expression);
    }

    /**
     * What `$function` gives, and what each of `$programs` does, for other
     * numbers than the values have now. Tells functions apart that are
     * written on one line.
     *
     * @internal
     *
     * @param  list<self>  $values
     * @param  array<string, Program>  $programs
     * @return array{mixed, array<string, float>}
     */
    public static function probe(array $values, float $at, Closure $function, array $programs): array
    {
        $now = array_map(fn (self $value) => $value->value, $values);

        try {
            foreach ($values as $i => $value) {
                $value->value = $at * ($i + 1);
            }

            return [$function(), array_map(fn (Program $program) => $program->result(), $programs)];
        } finally {
            foreach ($values as $i => $value) {
                $value->value = $now[$i];
            }
        }
    }

    /** Clamp the value into `[min, max]`. */
    public function clamp(float $min, float $max): self
    {
        return $this->following($this->expression()->clamp($min, $max));
    }

    /** Multiply by a number, or by another value. */
    public function multiply(float|self $by): self
    {
        return $this->step('mul', $by);
    }

    /** Add a number, or another value. */
    public function add(float|self $offset): self
    {
        return $this->step('add', $offset);
    }

    /** Subtract a number, or another value. */
    public function subtract(float|self $offset): self
    {
        return $this->step('sub', $offset);
    }

    /** Divide by a number, or by another value. While that one is 0, so is the result. */
    public function divide(float|self $by): self
    {
        return $this->step('div', $by);
    }

    /** The lower of the two. */
    public function min(float|self $other): self
    {
        return $this->step('min', $other);
    }

    /** The higher of the two. */
    public function max(float|self $other): self
    {
        return $this->step('max', $other);
    }

    private function step(string $op, float|self $by): self
    {
        return $this->following(Expression::step($op, $this->expression(), $by instanceof self ? $by->expression() : $by));
    }

    private function following(Expression $expression): self
    {
        $derived = clone $this;
        $derived->expression = $expression;
        $derived->program = null;

        return $derived;
    }

    /** @internal */
    public function expression(): Expression
    {
        return $this->expression ?? Expression::value($this);
    }

    private function program(): Program
    {
        return $this->program ??= new Program($this->expression());
    }

    /**
     * The value as far as PHP knows it: the initial one, or whatever PHP last
     * passed to `setValue()` or animated to, with the formula applied.
     * Gestures move the value natively and never write it back here; a
     * `@drag-end` handler gets the released position as its own arguments.
     */
    public function value(): float
    {
        return $this->expression === null ? $this->value : $this->program()->result();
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
        $this->assertOwn("PHP can't set it");
        $this->forgetFinished();
        $this->value = $value;
        $this->assigned = $value;

        // A formula on one value sets that one, as a gesture bound to it does.
        if ($this->expression !== null) {
            $values = $this->program()->values();

            if (count($values) > 1) {
                throw new LogicException('Set the SharedValues this one is worked out from. It follows them.');
            }

            $values[0]->setValue($value);

            return;
        }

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
     * @param  string|array{0: float, 1: float, 2: float, 3: float}|Closure(float): (float|int)  $easing  see `Motion::timing()`
     * @param  Closure(): mixed|null  $finished  see `animate()`
     */
    public function timing(float $to, int $ms = 300, string|array|Closure $easing = 'ease-in-out', ?float $from = null, ?Closure $finished = null): static
    {
        return $this->animate(Motion::timing($to, $ms, $easing), $from, $finished);
    }

    /**
     * Spring to `$to`. See `Motion::spring()`.
     *
     * @param  Closure(): mixed|null  $finished  see `animate()`
     */
    public function spring(float $to, float $stiffness = 200, float $damping = 20, float $mass = 1, ?float $velocity = null, ?float $from = null, ?Closure $finished = null): static
    {
        return $this->animate(Motion::spring($to, $stiffness, $damping, $mass, $velocity), $from, $finished);
    }

    /**
     * Let go of it: it slows down from `$velocity`, or from the speed it has,
     * until it stops. See `Motion::decay()`.
     *
     * @param  Closure(): mixed|null  $finished  see `animate()`
     */
    public function decay(?float $velocity = null, float $deceleration = 0.998, ?float $min = null, ?float $max = null, ?Closure $finished = null): static
    {
        return $this->animate(Motion::decay($velocity, $deceleration, $min, $max), finished: $finished);
    }

    /**
     * Play motions one after the other:
     *
     *     $x->sequence(Motion::timing(-10, ms: 50), Motion::timing(10, ms: 50), Motion::spring(0));
     *
     * For a `finished` callback, give `animate()` a `Motion::sequence()`.
     */
    public function sequence(Motion ...$motions): static
    {
        return $this->animate(Motion::sequence(...$motions));
    }

    /**
     * Play a motion on the native side, from where the value is now or from
     * `$from`. PHP doesn't wait for it: `value()` is where it ends from here
     * on.
     *
     * @param  Closure(): mixed|null  $finished  Runs once the motion has reached its end. Not when another
     *                                           motion, a finger, `setValue()` or `stop()` cut it short.
     */
    public function animate(Motion $motion, ?float $from = null, ?Closure $finished = null): static
    {
        $this->assertOwn("PHP can't animate it");

        if ($this->expression !== null) {
            throw new LogicException('Animate the SharedValue itself. One returned by interpolate(), add() or another formula follows it.');
        }

        if ($from !== null && ! is_finite($from)) {
            throw new InvalidArgumentException('A motion must start from a finite number.');
        }

        if ($finished !== null && $motion->isEndless()) {
            throw new InvalidArgumentException('A motion that repeats forever never finishes. Give repeat() a count, or leave out `finished`.');
        }

        $this->forgetFinished();

        if ($finished !== null && function_exists('nativephp_call')) {
            $this->awaitFinished($finished);
        }

        $this->send($motion, $from);
        $this->value = $motion->endsAt($from ?? $this->value);

        if ($finished !== null && $this->token === null) {
            $finished();
        }

        return $this;
    }

    /**
     * Stop a running motion where it is. PHP isn't told where that was, so
     * `value()` stays where the motion was heading.
     */
    public function stop(): static
    {
        $this->forgetFinished();

        if ($this->animated && function_exists('nativephp_call')) {
            nativephp_call('SharedValue.Stop', json_encode(['id' => $this->id]));
        }

        return $this;
    }

    /**
     * Take the callback of the motion native says has ended, and the screen
     * it was started on. Null for a motion that isn't waited for anymore.
     *
     * @internal
     *
     * @return array{Closure, NativeComponent|null}|null
     */
    public static function takeFinished(string $token): ?array
    {
        $value = (self::$awaiting[$token] ?? null)?->get();

        if ($value?->finished === null) {
            return null;
        }

        $taken = [$value->finished, $value->origin?->get()];
        $value->forgetFinished();

        return $taken;
    }

    /**
     * The tokens of the motions a callback waits for. For tests.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function awaitingFinished(): array
    {
        return array_keys(self::$awaiting);
    }

    /** @internal Forget every motion that is waited for. For tests. */
    public static function flushFinished(): void
    {
        self::$awaiting = [];
    }

    private function awaitFinished(Closure $finished): void
    {
        $origin = NativeComponent::active();

        $this->finished = $finished;
        $this->origin = $origin === null ? null : WeakReference::create($origin);
        $this->token = bin2hex(random_bytes(16));
        self::$awaiting[$this->token] = WeakReference::create($this);
    }

    private function forgetFinished(): void
    {
        if ($this->token !== null) {
            unset(self::$awaiting[$this->token]);
        }

        $this->finished = $this->token = $this->origin = null;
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
            'token' => $this->token,
            ...$motion->toArray(),
        ], fn ($param) => $param !== null), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        $this->animated = true;
    }

    /**
     * Wire format: `__sv:{id}` for a value itself, with the steps of the
     * formula behind it (see `Program`). Designed to fit in a plain string
     * prop slot — no schema changes.
     */
    public function __toString(): string
    {
        return (string) $this->program();
    }
}
