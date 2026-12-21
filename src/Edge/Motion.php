<?php

namespace Native\Mobile\Edge;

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
 * Immutable: `delay()` and `repeat()` return a new Motion, so one can be
 * kept and reused. With Reduce Motion (iOS) or animations removed (Android)
 * the value goes straight to where the motion ends, and one that repeats
 * forever doesn't start.
 */
final class Motion
{
    /** The native side refuses more than this. */
    private const MAX_STEPS = 64;

    /** CSS cubic-bezier control points, the same on both platforms. */
    private const EASINGS = [
        'linear' => [0.0, 0.0, 1.0, 1.0],
        'ease-in' => [0.42, 0.0, 1.0, 1.0],
        'ease-out' => [0.0, 0.0, 0.58, 1.0],
        'ease-in-out' => [0.42, 0.0, 0.58, 1.0],
    ];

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
    ) {}

    /**
     * Move to `$to` in `$ms` milliseconds. 0 jumps there.
     *
     * @param  string|array{0: float, 1: float, 2: float, 3: float}  $easing  linear, ease-in,
     *                                                                        ease-out, ease-in-out, or the four numbers of a CSS cubic-bezier()
     */
    public static function timing(float $to, int $ms = 300, string|array $easing = 'ease-in-out'): self
    {
        return new self([[
            'kind' => 'timing',
            'to' => self::finite($to, 'to'),
            'ms' => self::duration($ms),
            'curve' => self::curve($easing),
        ]]);
    }

    /**
     * Spring to `$to`. Higher stiffness is faster, lower damping bounces
     * more. Without a `$velocity` (units per second) it carries on at the
     * speed the value already has, so interrupting a motion stays smooth.
     */
    public static function spring(float $to, float $stiffness = 200, float $damping = 20, float $mass = 1, ?float $velocity = null): self
    {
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

        return new self([$step]);
    }

    /** Play motions one after the other, each from where the last one ended. */
    public static function sequence(self ...$motions): self
    {
        $steps = [];

        foreach ($motions as $motion) {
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

        return new self($steps);
    }

    /**
     * Wait before starting. Put it after `repeat()` to wait once, or before
     * it to wait on every round.
     */
    public function delay(int $ms): self
    {
        self::duration($ms);

        if ($this->times !== 1) {
            return new self($this->steps, $this->times, $this->reverse, $this->wait + $ms);
        }

        if (count($this->steps) >= self::MAX_STEPS) {
            throw new InvalidArgumentException('A sequence can have at most '.self::MAX_STEPS.' steps, delays included.');
        }

        return new self([['kind' => 'wait', 'ms' => $ms], ...$this->steps]);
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
        $takesTime = array_filter($this->steps, fn (array $step) => $step['kind'] === 'spring' || $step['ms'] > 0);

        if ($times !== 1 && $takesTime === []) {
            throw new InvalidArgumentException('A motion that takes no time cannot repeat.');
        }

        return new self($this->steps, $times, $reverse, $this->wait);
    }

    /**
     * Where a value that starts at `$from` is once this has played. One
     * that repeats forever never gets there, and answers with the value its
     * rounds head for.
     */
    public function endsAt(float $from): float
    {
        if ($this->times !== null && $this->reverse && $this->times % 2 === 0) {
            return $from;
        }

        foreach (array_reverse($this->steps) as $step) {
            if (isset($step['to'])) {
                return $step['to'];
            }
        }

        return $from;
    }

    /**
     * What `SharedValue.Animate` takes. `times` is 0 for forever.
     *
     * @return array{steps: list<array<string, mixed>>, times: int, reverse: bool, wait: int}
     */
    public function toArray(): array
    {
        return [
            'steps' => $this->steps,
            'times' => $this->times ?? 0,
            'reverse' => $this->reverse,
            'wait' => $this->wait,
        ];
    }

    /** @return list<float> */
    private static function curve(string|array $easing): array
    {
        if (is_string($easing)) {
            return self::EASINGS[$easing] ?? throw new InvalidArgumentException(
                "Unknown easing [{$easing}]. Use ".implode(', ', array_keys(self::EASINGS)).', or four cubic-bezier numbers.'
            );
        }

        $points = array_values($easing);

        if (count($points) !== 4 || array_filter($points, fn ($point) => ! is_int($point) && ! is_float($point)) !== []) {
            throw new InvalidArgumentException('A cubic-bezier easing takes four numbers.');
        }

        $points = array_map(fn ($point) => self::finite((float) $point, 'easing'), $points);

        // Outside 0–1 the curve would run backwards in time.
        if ($points[0] < 0 || $points[0] > 1 || $points[2] < 0 || $points[2] > 1) {
            throw new InvalidArgumentException('The first and third cubic-bezier numbers must be between 0 and 1.');
        }

        return $points;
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
