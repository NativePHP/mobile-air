<?php

namespace Native\Mobile\Edge;

/**
 * Mixing two colours along another way than red, green and blue.
 *
 * @internal See `SharedValue::interpolateColors()`.
 */
final class ColorSpace
{
    /** ARGB. The colour of the more transparent one counts for less, as in `SharedColor`. */
    public static function mix(string $space, int $from, int $to, float $t): int
    {
        $fromAlpha = ($from >> 24 & 0xFF) * (1 - $t);
        $toAlpha = ($to >> 24 & 0xFF) * $t;
        $alpha = $fromAlpha + $toAlpha;

        if ($alpha <= 0) {
            return 0;
        }

        $share = $toAlpha / $alpha;
        $rgb = $space === 'hsv'
            ? self::throughHsv(self::rgb($from), self::rgb($to), $share)
            : self::throughOklab(self::rgb($from), self::rgb($to), $share);

        $mixed = (int) round($alpha) << 24;
        foreach ([16, 8, 0] as $i => $shift) {
            $mixed |= (int) round(max(0, min(1, $rgb[$i])) * 255) << $shift;
        }

        return $mixed;
    }

    /** @return array{float, float, float} from 0 to 1 */
    private static function rgb(int $color): array
    {
        return array_map(fn (int $shift) => ($color >> $shift & 0xFF) / 255, [16, 8, 0]);
    }

    /** The short way round the colour wheel. */
    private static function throughHsv(array $from, array $to, float $t): array
    {
        [$h1, $s1, $v1] = self::toHsv($from);
        [$h2, $s2, $v2] = self::toHsv($to);

        // A grey has no hue of its own.
        if ($s1 == 0) {
            $h1 = $h2;
        }
        if ($s2 == 0) {
            $h2 = $h1;
        }

        $turn = $h2 - $h1;
        $turn -= 6 * round($turn / 6);
        [$h, $s, $v] = [fmod($h1 + $t * $turn + 6, 6), $s1 + $t * ($s2 - $s1), $v1 + $t * ($v2 - $v1)];

        return array_map(function (int $n) use ($h, $s, $v): float {
            $k = fmod($n + $h, 6);

            return $v - $v * $s * max(0, min($k, 4 - $k, 1));
        }, [5, 3, 1]);
    }

    /** @return array{float, float, float} the hue from 0 to 6 */
    private static function toHsv(array $rgb): array
    {
        [$r, $g, $b] = $rgb;
        $max = max($rgb);
        $range = $max - min($rgb);

        $hue = match (true) {
            $range == 0 => 0.0,
            $max === $r => fmod(($g - $b) / $range + 6, 6),
            $max === $g => ($b - $r) / $range + 2,
            default => ($r - $g) / $range + 4,
        };

        return [$hue, $max == 0 ? 0.0 : $range / $max, $max];
    }

    /** By Björn Ottosson, https://bottosson.github.io/posts/oklab. */
    private static function throughOklab(array $from, array $to, float $t): array
    {
        $lab = array_map(fn (float $a, float $b) => $a + $t * ($b - $a), self::toOklab($from), self::toOklab($to));
        $l = ($lab[0] + 0.3963377774 * $lab[1] + 0.2158037573 * $lab[2]) ** 3;
        $m = ($lab[0] - 0.1055613458 * $lab[1] - 0.0638541728 * $lab[2]) ** 3;
        $s = ($lab[0] - 0.0894841775 * $lab[1] - 1.2914855480 * $lab[2]) ** 3;

        return array_map(fn (float $c) => $c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055, [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ]);
    }

    private static function toOklab(array $rgb): array
    {
        [$r, $g, $b] = array_map(fn (float $c) => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $rgb);
        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }
}
