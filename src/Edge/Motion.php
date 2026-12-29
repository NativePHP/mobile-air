<?php

namespace Native\Mobile\Edge;

use Closure;
use InvalidArgumentException;

/**
 * How a `SharedValue` moves over time.
 *
 * PHP describes the whole animation once and the native side plays it on
 * the UI thread, so no frame ever waits for PHP:
 *
 *     $this->x->animate(Motion::spring(200)->delay(100));
 *
 *     $this->x->animate(Motion::sequence(
 *         Motion::timing(-10, ms: 50),
 *         Motion::timing(10, ms: 50),
 *         Motion::spring(0),
 *     ));
 *
 *     $this->scale->animate(Motion::timing(1.1, ms: 600)->repeat(reverse: true));
 *
 *     $this->y->animate(Motion::decay(velocity: 1200, max: 400));
 *
 * Immutable: `delay()` and `repeat()` return a new Motion, so one can be
 * kept and reused. With Reduce Motion (iOS) or animations removed (Android)
 * the value goes straight to where the motion ends, and one that repeats
 * forever doesn't start, unless the motion is `essential()`.
 */
final class Motion
{
    /** The native side refuses more than this. */
    private const MAX_STEPS = 64;

    /**
     * @param  list<array<string, mixed>>  $steps  played in order
     * @param  int|null  $times  null repeats forever
     * @param  int  $wait  ms before the first round only
     */
    private function __construct(
        private readonly array $steps,
        private readonly ?int $times = 1,
        private readonly bool $reverse = false,
        private readonly int $wait = 0,
        private readonly bool $essential = false,
    ) {}

    /**
     * Move to `$to` in `$ms` milliseconds. 0 jumps there.
     *
     * The easing is `linear`, `ease-in`, `ease-out` or `ease-in-out`; one of
     * the last three with `-back`, `-bounce` or `-elastic` behind it, such as
     * `ease-out-bounce`; `spring`, or `spring(0.5)` for one that bounces more;
     * `steps(4)` to jump there in four; the four numbers of a CSS
     * cubic-bezier(); or a closure of your own that maps time (0 to 1)
     * to progress. PHP calls the closure here, not on every frame:
     *
     *     Motion::timing(200, easing: fn (float $t) => $t ** 3);
     *
     * @param  string|array{0: float, 1: float, 2: float, 3: float}|Closure(float): (float|int)  $easing
     */
    public static function timing(float $to, int $ms = 300, string|array|Closure $easing = 'ease-in-out'): self
    {
        return new self([[
            'kind' => 'timing',
            'to' => self::finite($to, 'to'),
            'ms' => self::duration($ms),
            ...Easing::resolve($easing),
        ]]);
    }

    /**
     * Spring to `$to`. Higher stiffness is faster, lower damping bounces
     * more. Without a `$velocity` (units per second) it carries on at the
     * speed the value already has, so interrupting a motion stays smooth.
     *
     * Or say how it should feel, in place of stiffness and damping: about how
     * many `$ms` it takes, and how much it bounces, from 0 (not at all) to 1
     * (without end):
     *
     *     Motion::spring(200, ms: 500, bounce: 0.3);
     *
     * Without `$overshoot` it stops the moment it gets there.
     */
    public static function spring(float $to, float $stiffness = 200, float $damping = 20, float $mass = 1, ?float $velocity = null, ?int $ms = null, ?float $bounce = null, bool $overshoot = true): self
    {
        if ($ms !== null || $bounce !== null) {
            $ms ??= 500;
            $bounce ??= 0.0;

            if ($ms <= 0 || ! ($bounce >= 0 && $bounce < 1)) {
                throw new InvalidArgumentException("A spring's ms must be above 0, and its bounce from 0 up to 1.");
            }

            $speed = 2 * M_PI / ($ms / 1000);
            $stiffness = $mass * $speed ** 2;
            $damping = $mass * $speed * 2 * (1 - $bounce);
        }

        foreach (['stiffness' => $stiffness, 'damping' => $damping, 'mass' => $mass] as $name => $value) {
            if (! is_finite($value) || $value <= 0) {
                throw new InvalidArgumentException("A spring's {$name} must be above 0.");
            }
        }

        $step = [
            'kind' => 'spring',
            'to' => self::finite($to, 'to'),
            'stiffness' => $stiffness,
            'damping' => $damping,
            'mass' => $mass,
        ];

        if ($velocity !== null) {
            $step['velocity'] = self::finite($velocity, 'velocity');
        }

        if (! $overshoot) {
            $step['overshoot'] = false;
        }

        return new self([$step]);
    }

    /**
     * Slow down from a speed until it stops, as a flicked list does. Without
     * a `$velocity` (units per second) it carries on at the speed the value
     * has, a finger's included, so a `@drag-end` handler can let it glide:
     *
     *     $this->x->animate(Motion::decay(min: 0, max: 300));
     *
     * It stops dead at `$min` and `$max`, or with `$rubberBand` runs past them
     * a little and springs back, as a list does at its end. `$deceleration` is the share of the
     * speed left after each millisecond; 0.998 is what iOS lists use, and
     * 0.99 stops sooner.
     */
    public static function decay(?float $velocity = null, float $deceleration = 0.998, ?float $min = null, ?float $max = null, bool $rubberBand = false): self
    {
        if (! ($deceleration > 0 && $deceleration < 1)) {
            throw new InvalidArgumentException('A deceleration must be between 0 and 1.');
        }

        $limits = array_filter(['velocity' => $velocity, 'min' => $min, 'max' => $max], fn ($value) => $value !== null);

        foreach ($limits as $name => $value) {
            self::finite($value, $name);
        }

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException("A decay's min cannot be above its max.");
        }

        return new self([['kind' => 'decay', 'deceleration' => $deceleration, ...$limits, ...($rubberBand ? ['rubberBand' => true] : [])]]);
    }

    /** Play motions one after the other, each from where the last one ended. */
    public static function sequence(self ...$motions): self
    {
        $steps = [];
        $essential = false;

        foreach ($motions as $motion) {
            $essential = $essential || $motion->essential;

            if ($motion->times !== 1) {
                throw new InvalidArgumentException('A repeating motion cannot be part of a sequence. Repeat the whole sequence instead.');
            }

            array_push($steps, ...$motion->steps);
        }

        if ($steps === []) {
            throw new InvalidArgumentException('A sequence needs at least one motion.');
        }

        if (count($steps) > self::MAX_STEPS) {
            throw new InvalidArgumentException('A sequence can have at most '.self::MAX_STEPS.' steps, delays included.');
        }

        return new self($steps, essential: $essential);
    }

    /**
     * Wait before starting. Put it after `repeat()` to wait once, or before
     * it to wait on every round.
     */
    public function delay(int $ms): self
    {
        self::duration($ms);

        if ($this->times !== 1) {
            return new self($this->steps, $this->times, $this->reverse, $this->wait + $ms, $this->essential);
        }

        if (count($this->steps) >= self::MAX_STEPS) {
            throw new InvalidArgumentException('A sequence can have at most '.self::MAX_STEPS.' steps, delays included.');
        }

        return new self([['kind' => 'wait', 'ms' => $ms], ...$this->steps], essential: $this->essential);
    }

    /**
     * Play the motion `$times` times, or forever when null. Each round
     * starts over from the first value; with `$reverse` every other round
     * plays back to it instead.
     */
    public function repeat(?int $times = null, bool $reverse = false): self
    {
        if ($times !== null && $times < 1) {
            throw new InvalidArgumentException('A motion repeats at least once. Leave the count out to repeat forever.');
        }

        // A round that takes no time would never let the frame end.
        $takesTime = array_filter($this->steps, fn (array $step) => ! isset($step['ms']) || $step['ms'] > 0);

        if ($times !== 1 && $takesTime === []) {
            throw new InvalidArgumentException('A motion that takes no time cannot repeat.');
        }

        if ($reverse && in_array('decay', array_column($this->steps, 'kind'), true)) {
            throw new InvalidArgumentException('A decay cannot play backwards.');
        }

        return new self($this->steps, $times, $reverse, $this->wait, $this->essential);
    }

    /**
     * Play it with Reduce Motion on (iOS) or animations removed (Android)
     * too. Only for one that says something by moving, such as a countdown:
     * people turn those settings on because movement makes them unwell.
     */
    public function essential(): self
    {
        return new self($this->steps, $this->times, $this->reverse, $this->wait, true);
    }

    /** Whether it repeats forever. */
    public function isEndless(): bool
    {
        return $this->times === null;
    }

    /**
     * Where a value that starts at `$from` is once this has played. One
     * that repeats forever never gets there, and answers with the value its
     * rounds head for. A decay without a velocity only native knows the end
     * of, so it counts as staying where it is.
     */
    public function endsAt(float $from): float
    {
        if ($this->times !== null && $this->reverse && $this->times % 2 === 0) {
            return $from;
        }

        foreach ($this->steps as $step) {
            $from = match ($step['kind']) {
                'wait' => $from,
                'decay' => self::decaysTo($from, $step),
                default => $step['to'],
            };
        }

        return $from;
    }

    /**
     * What `SharedValue.Animate` takes. `times` is 0 for forever.
     *
     * @return array{steps: list<array<string, mixed>>, times: int, reverse: bool, wait: int, essential?: true}
     */
    public function toArray(): array
    {
        return [
            'steps' => $this->steps,
            'times' => $this->times ?? 0,
            'reverse' => $this->reverse,
            'wait' => $this->wait,
            ...($this->essential ? ['essential' => true] : []),
        ];
    }

    /** @param  array<string, mixed>  $step */
    private static function decaysTo(float $from, array $step): float
    {
        $end = $from + ($step['velocity'] ?? 0) / (-1000 * log($step['deceleration']));

        return max($step['min'] ?? -INF, min($step['max'] ?? INF, $end));
    }

    private static function duration(int $ms): int
    {
        if ($ms < 0) {
            throw new InvalidArgumentException('A duration cannot be negative.');
        }

        return $ms;
    }

    private static function finite(float $value, string $name): float
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException("A motion's {$name} must be a finite number.");
        }

        return $value;
    }
}
