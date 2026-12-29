<?php

namespace Native\Mobile\Edge;

use Closure;
use InvalidArgumentException;

/**
 * How an element looks while it isn't quite there: what `enter` and `exit`
 * take, as the native side plays it.
 *
 * An effect is a few looks along the way. `enter` ends, and `exit` begins,
 * with the element as it is. On the wire they are rows of numbers behind the
 * names they go by, `opacity,translate-y;0,0,24;1,1,0`: at the start 0 and
 * 24, at the end 1 and 0. Keep it in step with `NodePresence` in Swift and
 * Kotlin.
 *
 * @internal See `NativeElementCollector::buildPresenceProps()`.
 */
final class Presence
{
    /** What a look can say, with the number of an element in its place. `shift-*` is in parts of its own size. */
    private const LOOKS = [
        'opacity' => 1.0,
        'translate-x' => 0.0, 'translate-y' => 0.0, 'shift-x' => 0.0, 'shift-y' => 0.0,
        'scale' => 1.0, 'scale-x' => 1.0, 'scale-y' => 1.0,
        'rotate' => 0.0, 'rotate-x' => 0.0, 'rotate-y' => 0.0,
        'skew-x' => 0.0, 'skew-y' => 0.0,
    ];

    /**
     * How an element looks before it comes in with each effect. One that
     * moves is turned around to go out, so that it goes on the way it's named.
     */
    private const EFFECTS = [
        'fade' => ['opacity' => 0],
        'fade-up' => ['opacity' => 0, 'translate-y' => 24],
        'fade-down' => ['opacity' => 0, 'translate-y' => -24],
        'fade-left' => ['opacity' => 0, 'translate-x' => 24],
        'fade-right' => ['opacity' => 0, 'translate-x' => -24],
        'slide-up' => ['shift-y' => 1],
        'slide-down' => ['shift-y' => -1],
        'slide-left' => ['shift-x' => 1],
        'slide-right' => ['shift-x' => -1],
        'zoom' => ['opacity' => 0, 'scale' => 0.5],
        'drop' => ['opacity' => 0, 'scale' => 1.5],
        'bounce' => ['opacity' => 0, 'scale' => 0.3],
        'bounce-up' => ['shift-y' => 1],
        'bounce-down' => ['shift-y' => -1],
        'bounce-left' => ['shift-x' => 1],
        'bounce-right' => ['shift-x' => -1],
        'flip-x' => ['opacity' => 0, 'rotate-x' => 90],
        'flip-y' => ['opacity' => 0, 'rotate-y' => 90],
        'stretch-x' => ['scale-x' => 0],
        'stretch-y' => ['scale-y' => 0],
        'rotate-left' => ['opacity' => 0, 'rotate' => 90, 'shift-x' => 0.5],
        'rotate-right' => ['opacity' => 0, 'rotate' => -90, 'shift-x' => -0.5],
        'roll-left' => ['shift-x' => 1.2, 'rotate' => 180],
        'roll-right' => ['shift-x' => -1.2, 'rotate' => -180],
        'pinwheel' => ['opacity' => 0, 'scale' => 0, 'rotate' => -360],
        'light-speed-left' => [
            0 => ['opacity' => 0, 'shift-x' => 1, 'skew-x' => 40],
            60 => ['opacity' => 1, 'shift-x' => 0, 'skew-x' => -14],
            80 => ['skew-x' => 6],
        ],
        'light-speed-right' => [
            0 => ['opacity' => 0, 'shift-x' => -1, 'skew-x' => -40],
            60 => ['opacity' => 1, 'shift-x' => 0, 'skew-x' => 14],
            80 => ['skew-x' => -6],
        ],
    ];

    /** The ones that don't take 300 ms with a curve that starts fast. */
    private const ENTERS = [
        'bounce' => [900, 'spring(0.5)'],
        'bounce-up' => [700, 'ease-out-bounce'],
        'bounce-down' => [700, 'ease-out-bounce'],
        'bounce-left' => [700, 'ease-out-bounce'],
        'bounce-right' => [700, 'ease-out-bounce'],
        'flip-x' => [500, 'ease-out-back'],
        'flip-y' => [500, 'ease-out-back'],
        'rotate-left' => [450, null],
        'rotate-right' => [450, null],
        'roll-left' => [600, null],
        'roll-right' => [600, null],
        'pinwheel' => [600, null],
        'light-speed-left' => [600, null],
        'light-speed-right' => [600, null],
    ];

    /** The numbers that say which way, which turn around on the way out. */
    private const DIRECTIONS = ['translate-x', 'translate-y', 'shift-x', 'shift-y', 'rotate', 'skew-x'];

    /** @return list<string> */
    public static function effects(): array
    {
        return array_keys(self::EFFECTS);
    }

    public static function knows(mixed $effect): bool
    {
        return is_array($effect) || (is_string($effect) && isset(self::EFFECTS[$effect]));
    }

    /**
     * @param  'enter'|'exit'  $key
     * @param  string|array<string|int, mixed>  $effect  the name of one, a look, or looks by the percentage of the time
     * @param  string|array<array-key, mixed>|Closure|null  $easing
     * @return array<string, string|float>
     */
    public static function props(string $key, string|array $effect, mixed $ms, string|array|Closure|null $easing): array
    {
        $enters = $key === 'enter';
        $looks = is_array($effect) ? $effect : self::EFFECTS[$effect];

        if (is_string($effect) && ! $enters) {
            $looks = self::outwards($looks);
        }

        $keyframes = $looks !== [] && array_filter(array_keys($looks), is_string(...)) === []
            ? $looks
            : [$enters ? 0 : 100 => $looks];

        [$usual, $curve] = is_string($effect) && $enters ? (self::ENTERS[$effect] ?? [300, null]) : [$enters ? 300 : 200, null];
        $curve ??= match (true) {
            $enters => [0.22, 1, 0.36, 1],
            $effect === 'bounce' => 'ease-in-back',
            default => 'ease-in',
        };

        return [
            $key => self::written($key, $keyframes),
            "{$key}_duration" => max(0.0, (float) ($ms ?? $usual)),
            "{$key}_easing" => json_encode(Easing::resolve($easing ?? $curve), JSON_THROW_ON_ERROR),
        ];
    }

    /** The same effect played backwards, going on the way it came in. */
    private static function outwards(array $looks): array
    {
        if (isset($looks[0])) {
            $looks = $looks[0];
        }

        foreach ($looks as $name => $number) {
            if (in_array($name, self::DIRECTIONS, true)) {
                $looks[$name] = -$number;
            }
        }

        return $looks;
    }

    /** @param  array<int, mixed>  $keyframes */
    private static function written(string $key, array $keyframes): string
    {
        $tracks = [];

        foreach ($keyframes as $percent => $look) {
            if (! is_array($look) || $percent < 0 || $percent > 100) {
                throw new InvalidArgumentException("The looks of `{$key}` go by the percentage of the time, from 0 to 100: [0 => ['opacity' => 0], 60 => ['scale' => 1.1]].");
            }

            foreach ($look as $name => $number) {
                [$name, $number] = self::number($key, $name, $number);
                // As text: an array rounds a key that is a float.
                $tracks[$name][(string) ($percent / 100)] = $number;
            }
        }

        // `['translate-x' => 20]` next to `['translate-x' => '50%']` are two tracks, which add up.
        foreach ($tracks as $name => &$track) {
            $track += $key === 'enter' ? ['1' => self::LOOKS[$name]] : ['0' => self::LOOKS[$name]];
            uksort($track, fn ($a, $b) => (float) $a <=> (float) $b);
        }
        unset($track);

        $times = array_unique(['0', '1', ...array_map(strval(...), array_merge(...array_map(array_keys(...), array_values($tracks))))]);
        sort($times, SORT_NUMERIC);

        $rows = array_map(
            fn (string $time) => implode(',', [$time, ...array_map(fn (array $track) => self::at((float) $time, $track), $tracks)]),
            $times,
        );

        return implode(';', [implode(',', array_keys($tracks)), ...$rows]);
    }

    /** @return array{string, float} */
    private static function number(string $key, string|int $name, mixed $number): array
    {
        // Parts of the element's own size, as in CSS.
        if (is_string($number) && preg_match('/^translate-([xy])$/', (string) $name, $axis) === 1 && preg_match('/^(-?[\d.]+)%$/', trim($number), $match) === 1) {
            [$name, $number] = ["shift-{$axis[1]}", (float) $match[1] / 100];
        }

        if (! is_string($name) || ! isset(self::LOOKS[$name])) {
            throw new InvalidArgumentException("`{$key}` can't use [{$name}]. A look has: ".implode(', ', array_filter(array_keys(self::LOOKS), fn (string $look) => ! str_starts_with($look, 'shift'))).'.');
        }

        if (! is_numeric($number) || ! is_finite((float) $number)) {
            throw new InvalidArgumentException("The `{$name}` of `{$key}` must be a number.");
        }

        return [$name, (float) $number];
    }

    /** @param  array<string, float>  $track  by time, rising */
    private static function at(float $time, array $track): float
    {
        $before = null;

        foreach ($track as $at => $number) {
            if ((float) $at >= $time) {
                if ($before === null || (float) $at === $time) {
                    return $number;
                }

                $part = ($time - $before[0]) / ((float) $at - $before[0]);

                return round($before[1] + $part * ($number - $before[1]), 5);
            }

            $before = [(float) $at, $number];
        }

        return $before[1];
    }
}
