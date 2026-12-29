<?php

namespace Native\Mobile\Edge;

use Closure;
use InvalidArgumentException;

/**
 * How a timing gets from start to end, as the native side takes it: the four
 * numbers of a CSS cubic-bezier, or a table of the curve's values.
 *
 * A table lets any function be an easing, one of your own included. PHP
 * calls it when the motion is described and native plays the result, so no
 * frame waits for PHP.
 *
 * @internal Give the easing to `Motion::timing()` or `SharedValue::timing()`.
 */
final class Easing
{
    /** CSS cubic-bezier control points, the same on both platforms. */
    private const BEZIERS = [
        'linear' => [0.0, 0.0, 1.0, 1.0],
        'ease-in' => [0.42, 0.0, 1.0, 1.0],
        'ease-out' => [0.0, 0.0, 0.58, 1.0],
        'ease-in-out' => [0.42, 0.0, 0.58, 1.0],
        'ease-in-back' => [0.36, 0.0, 0.66, -0.56],
        'ease-out-back' => [0.34, 1.56, 0.64, 1.0],
        'ease-in-out-back' => [0.68, -0.6, 0.32, 1.6],
    ];

    /** Each in three directions, like the beziers. */
    private const FUNCTIONS = ['bounce', 'elastic'];

    /** Pieces a function is cut into. A bounce keeps its corners at this. */
    private const SAMPLES = 120;

    /** The native side refuses more entries than this. */
    private const MAX_STEPS = 500;

    /**
     * What a timing step carries for the easing.
     *
     * @param  string|array<array-key, mixed>|Closure(float): (float|int)  $easing
     * @return array{curve: list<float>}|array{table: list<float>, hold: bool}
     */
    public static function resolve(string|array|Closure $easing): array
    {
        if ($easing instanceof Closure) {
            return self::sample($easing);
        }

        if (is_array($easing)) {
            return ['curve' => self::bezier($easing)];
        }

        if (isset(self::BEZIERS[$easing])) {
            return ['curve' => self::BEZIERS[$easing]];
        }

        if (preg_match('/^steps\((\d+)\)$/', $easing, $match) === 1) {
            return self::steps((int) $match[1]);
        }

        if (preg_match('/^spring(?:\((0?\.\d+|0)\))?$/', $easing, $match) === 1) {
            return self::sample(self::spring((float) ($match[1] ?? 0.3)));
        }

        if (preg_match('/^ease-(in|out|in-out)-(\w+)$/', $easing, $match) === 1 && in_array($match[2], self::FUNCTIONS, true)) {
            $out = $match[2] === 'bounce' ? self::bounce(...) : self::elastic(...);

            return self::sample(match ($match[1]) {
                'out' => $out,
                'in' => fn (float $t) => 1 - $out(1 - $t),
                'in-out' => fn (float $t) => $t < 0.5 ? (1 - $out(1 - 2 * $t)) / 2 : (1 + $out(2 * $t - 1)) / 2,
            });
        }

        throw new InvalidArgumentException("Unknown easing [{$easing}]. Use ".implode(', ', self::names()).', spring, spring(bounce), steps(n), four cubic-bezier numbers, or a closure.');
    }

    /** @return list<string> */
    private static function names(): array
    {
        $names = array_keys(self::BEZIERS);

        foreach (self::FUNCTIONS as $function) {
            array_push($names, "ease-in-{$function}", "ease-out-{$function}", "ease-in-out-{$function}");
        }

        return $names;
    }

    /** @return array{table: list<float>, hold: bool} */
    private static function sample(Closure $easing): array
    {
        $table = [];

        for ($i = 0; $i <= self::SAMPLES; $i++) {
            $value = $easing($i / self::SAMPLES);

            if ((! is_int($value) && ! is_float($value)) || ! is_finite($value)) {
                throw new InvalidArgumentException('An easing closure takes a number from 0 to 1 and returns a number.');
            }

            $table[] = round((float) $value, 5);
        }

        return ['table' => $table, 'hold' => false];
    }

    /**
     * Jumps, like CSS `steps(n)`: it holds each value and only reaches the
     * end once the time is up.
     *
     * @return array{table: list<float>, hold: bool}
     */
    private static function steps(int $count): array
    {
        if ($count < 1 || $count > self::MAX_STEPS) {
            throw new InvalidArgumentException('steps() takes a number from 1 to '.self::MAX_STEPS.'.');
        }

        return ['table' => array_map(fn (int $i) => round($i / $count, 5), range(0, $count - 1)), 'hold' => true];
    }

    /** @return list<float> */
    private static function bezier(array $points): array
    {
        $points = array_values($points);

        if (count($points) !== 4 || array_filter($points, fn ($point) => ! is_int($point) && ! is_float($point)) !== []) {
            throw new InvalidArgumentException('A cubic-bezier easing takes four numbers.');
        }

        $points = array_map(floatval(...), $points);

        if (array_filter($points, fn (float $point) => ! is_finite($point)) !== []) {
            throw new InvalidArgumentException("A motion's easing must be finite numbers.");
        }

        // Outside 0–1 the curve would run backwards in time.
        if ($points[0] < 0 || $points[0] > 1 || $points[2] < 0 || $points[2] > 1) {
            throw new InvalidArgumentException('The first and third cubic-bezier numbers must be between 0 and 1.');
        }

        return $points;
    }

    /**
     * A spring that has come to rest when the time is up. How much it bounces
     * goes from 0 to just under 1, as for `Motion::spring()`.
     */
    private static function spring(float $bounce): Closure
    {
        $ratio = max(0.05, 1 - $bounce);

        if ($ratio >= 1) {
            // 9.2 is where a critically damped one is a thousandth away.
            return fn (float $t) => $t >= 1 ? 1.0 : 1 - (1 + 9.2 * $t) * exp(-9.2 * $t);
        }

        $speed = -log(0.001) / $ratio;
        $swing = $speed * sqrt(1 - $ratio ** 2);

        return fn (float $t) => $t >= 1 ? 1.0 : 1 - exp(-$ratio * $speed * $t) * (cos($swing * $t) + $ratio * $speed / $swing * sin($swing * $t));
    }

    /** Lands, then hops three times, each lower than the last. */
    private static function bounce(float $t): float
    {
        $n = 7.5625;
        $d = 2.75;

        return match (true) {
            $t < 1 / $d => $n * $t ** 2,
            $t < 2 / $d => $n * ($t - 1.5 / $d) ** 2 + 0.75,
            $t < 2.5 / $d => $n * ($t - 2.25 / $d) ** 2 + 0.9375,
            default => $n * ($t - 2.625 / $d) ** 2 + 0.984375,
        };
    }

    /** Shoots past the end and swings to rest. */
    private static function elastic(float $t): float
    {
        return $t <= 0 || $t >= 1 ? $t : 2 ** (-10 * $t) * sin(($t * 10 - 0.75) * 2 * M_PI / 3) + 1;
    }
}
