<?php

namespace Native\Mobile\Edge;

use InvalidArgumentException;
use Native\Mobile\Icon\Svg\PathData;

/**
 * SVG path data brought down to four commands with absolute numbers: `M`,
 * `L`, `C` and `Z`. The native side only ever sees those.
 *
 * @internal
 */
final class VectorPath
{
    /** Pieces a curve is measured in. */
    private const PIECES = 24;

    /** @param  list<array{string, list<float>}>  $segments */
    private function __construct(private readonly array $segments) {}

    public static function parse(string $data): self
    {
        try {
            $raw = PathData::parse($data);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('This is not SVG path data: '.$e->getMessage().'.', previous: $e);
        }

        $segments = [];
        $x = $y = $startX = $startY = 0.0;
        // The last control point, which S and T reflect.
        $control = null;

        foreach ($raw as [$command, $args]) {
            $kind = strtoupper($command);

            if ($command !== $kind) {
                $args = self::absolute($kind, $args, $x, $y);
            }

            // After a Z the next one starts where the last one did.
            if ($kind !== 'M' && ($segments === [] || $segments[count($segments) - 1][0] === 'Z') && $kind !== 'Z') {
                $segments[] = ['M', [$x, $y]];
            }

            $next = null;

            switch ($kind) {
                case 'M':
                    [$startX, $startY] = $args;
                    $segments[] = ['M', $args];
                    break;
                case 'L':
                    $segments[] = ['L', $args];
                    break;
                case 'H':
                    $segments[] = ['L', $args = [$args[0], $y]];
                    break;
                case 'V':
                    $segments[] = ['L', $args = [$x, $args[0]]];
                    break;
                case 'C':
                    $segments[] = ['C', $args];
                    $next = ['C', $args[2], $args[3]];
                    break;
                case 'S':
                    [$cx, $cy] = ($control[0] ?? '') === 'C' ? [2 * $x - $control[1], 2 * $y - $control[2]] : [$x, $y];
                    $segments[] = ['C', $args = [$cx, $cy, ...$args]];
                    $next = ['C', $args[2], $args[3]];
                    break;
                case 'Q':
                case 'T':
                    if ($kind === 'T') {
                        $args = [...(($control[0] ?? '') === 'Q' ? [2 * $x - $control[1], 2 * $y - $control[2]] : [$x, $y]), ...$args];
                    }
                    [$qx, $qy, $toX, $toY] = $args;
                    $segments[] = ['C', [
                        $x + 2 / 3 * ($qx - $x), $y + 2 / 3 * ($qy - $y),
                        $toX + 2 / 3 * ($qx - $toX), $toY + 2 / 3 * ($qy - $toY),
                        $toX, $toY,
                    ]];
                    $next = ['Q', $qx, $qy];
                    break;
                case 'A':
                    array_push($segments, ...self::arc($x, $y, ...$args));
                    break;
                case 'Z':
                    if ($segments !== [] && $segments[count($segments) - 1][0] !== 'Z') {
                        $segments[] = ['Z', []];
                    }
                    [$x, $y] = [$startX, $startY];
                    break;
            }

            if ($kind !== 'Z') {
                [$x, $y] = array_slice($args, -2);
            }
            $control = $next;
        }

        if (array_filter($segments, fn (array $segment) => $segment[0] !== 'M' && $segment[0] !== 'Z') === []) {
            throw new InvalidArgumentException('This path draws nothing.');
        }

        return new self($segments);
    }

    /** @return list<float> */
    private static function absolute(string $kind, array $args, float $x, float $y): array
    {
        return match ($kind) {
            'H' => [$args[0] + $x],
            'V' => [$args[0] + $y],
            'A' => [...array_slice($args, 0, 5), $args[5] + $x, $args[6] + $y],
            default => array_map(fn (float $n, int $i) => $n + ($i % 2 === 0 ? $x : $y), $args, array_keys($args)),
        };
    }

    /**
     * An arc as curves of at most a quarter turn each, by the SVG
     * specification's own conversion (appendix B.2.4).
     *
     * @return list<array{string, list<float>}>
     */
    private static function arc(float $x, float $y, float $rx, float $ry, float $turn, float $large, float $sweep, float $toX, float $toY): array
    {
        if ($x === $toX && $y === $toY) {
            return [];
        }
        if ($rx === 0.0 || $ry === 0.0) {
            return [['L', [$toX, $toY]]];
        }

        $phi = deg2rad($turn);
        [$cos, $sin] = [cos($phi), sin($phi)];
        $px = $cos * ($x - $toX) / 2 + $sin * ($y - $toY) / 2;
        $py = -$sin * ($x - $toX) / 2 + $cos * ($y - $toY) / 2;

        $grow = ($px / $rx) ** 2 + ($py / $ry) ** 2;
        if ($grow > 1) {
            $rx *= sqrt($grow);
            $ry *= sqrt($grow);
        }

        $below = ($rx * $py) ** 2 + ($ry * $px) ** 2;
        $root = sqrt(max(0, (($rx * $ry) ** 2 - $below) / $below)) * ($large === $sweep ? -1 : 1);
        [$cx, $cy] = [$root * $rx * $py / $ry, -$root * $ry * $px / $rx];
        $from = atan2(($py - $cy) / $ry, ($px - $cx) / $rx);
        $through = atan2((-$py - $cy) / $ry, (-$px - $cx) / $rx) - $from;

        if ($sweep === 1.0 && $through < 0) {
            $through += 2 * M_PI;
        } elseif ($sweep === 0.0 && $through > 0) {
            $through -= 2 * M_PI;
        }

        $count = max(1, (int) ceil(abs($through) / (M_PI / 2) - 1e-9));
        $step = $through / $count;
        $pull = 4 / 3 * tan($step / 4);
        $place = fn (float $u, float $v): array => [
            $cos * $rx * $u - $sin * $ry * $v + $cos * $cx - $sin * $cy + ($x + $toX) / 2,
            $sin * $rx * $u + $cos * $ry * $v + $sin * $cx + $cos * $cy + ($y + $toY) / 2,
        ];

        $curves = [];
        for ($i = 0; $i < $count; $i++) {
            $a = $from + $i * $step;
            $b = $a + $step;
            $curves[] = ['C', [
                ...$place(cos($a) - $pull * sin($a), sin($a) + $pull * cos($a)),
                ...$place(cos($b) + $pull * sin($b), sin($b) - $pull * cos($b)),
                ...($i === $count - 1 ? [$toX, $toY] : $place(cos($b), sin($b))),
            ]];
        }

        return $curves;
    }

    /** @return array{float, float, float, float} left, top, right, bottom, control points included */
    public function bounds(): array
    {
        $x = $y = [];

        foreach ($this->segments as [, $numbers]) {
            foreach ($numbers as $i => $number) {
                $i % 2 === 0 ? $x[] = $number : $y[] = $number;
            }
        }

        return [min($x), min($y), max($x), max($y)];
    }

    public function __toString(): string
    {
        return implode('', array_map(
            fn (array $segment) => $segment[0].implode(' ', array_map(self::number(...), $segment[1])),
            $this->segments,
        ));
    }

    private static function number(float $number): string
    {
        return (string) (round($number, 3) + 0.0);
    }

    /** The commands, for paths whose numbers line up. */
    public function commands(): string
    {
        return implode('', array_column($this->segments, 0));
    }

    /** @return list<float> */
    public function numbers(): array
    {
        return array_merge(...array_column($this->segments, 1));
    }

    /** @param  list<float>  $numbers */
    public function with(array $numbers): self
    {
        $segments = [];
        $at = 0;

        foreach ($this->segments as [$command, $own]) {
            $segments[] = [$command, array_slice($numbers, $at, count($own))];
            $at += count($own);
        }

        return new self($segments);
    }

    /**
     * The same shapes with as many curves in each, so that one can turn into
     * another number by number. The one with fewer has its longest curves cut
     * in two until it has as many.
     *
     * @param  list<self>  $paths
     * @return list<self>
     */
    public static function alike(array $paths): array
    {
        $shapes = array_map(fn (self $path) => $path->shapes(), $paths);

        if (count(array_unique(array_map(count(...), $shapes))) > 1) {
            throw new InvalidArgumentException('Paths that turn into one another need as many separate shapes in each: one `M` for every `M` of the other.');
        }

        foreach (array_keys($shapes[0]) as $i) {
            if (count(array_unique(array_map(fn (array $path) => $path[$i]['closed'], $shapes))) > 1) {
                throw new InvalidArgumentException('An open path cannot turn into a closed one. End both with a `Z`, or neither.');
            }

            $most = max(array_map(fn (array $path) => count($path[$i]['curves']), $shapes));

            foreach ($shapes as &$path) {
                $path[$i]['curves'] = self::cut($path[$i]['start'], $path[$i]['curves'], $most);
            }
            unset($path);
        }

        return array_map(function (array $path): self {
            $segments = [];

            foreach ($path as $shape) {
                $segments[] = ['M', $shape['start']];
                foreach ($shape['curves'] as $curve) {
                    $segments[] = ['C', $curve];
                }
                if ($shape['closed']) {
                    $segments[] = ['Z', []];
                }
            }

            return new self($segments);
        }, $shapes);
    }

    /** @return list<array{start: list<float>, curves: list<list<float>>, closed: bool}> */
    private function shapes(): array
    {
        $shapes = [];
        $at = [0.0, 0.0];

        foreach ($this->segments as [$command, $numbers]) {
            $last = count($shapes) - 1;

            if ($command === 'M') {
                $shapes[] = ['start' => $numbers, 'curves' => [], 'closed' => false];
            } elseif ($command === 'L') {
                $shapes[$last]['curves'][] = self::straight($at, $numbers);
            } elseif ($command === 'C') {
                $shapes[$last]['curves'][] = $numbers;
            } else {
                $shapes[$last]['closed'] = true;
                // The way back is an edge like the others.
                if (abs($at[0] - $shapes[$last]['start'][0]) + abs($at[1] - $shapes[$last]['start'][1]) > 1e-6) {
                    $shapes[$last]['curves'][] = self::straight($at, $shapes[$last]['start']);
                }
            }

            $at = $numbers === [] ? $shapes[$last]['start'] : array_slice($numbers, -2);
        }

        return array_values(array_filter($shapes, fn (array $shape) => $shape['curves'] !== []));
    }

    /** @return list<float> */
    private static function straight(array $from, array $to): array
    {
        return [
            $from[0] + ($to[0] - $from[0]) / 3, $from[1] + ($to[1] - $from[1]) / 3,
            $from[0] + ($to[0] - $from[0]) * 2 / 3, $from[1] + ($to[1] - $from[1]) * 2 / 3,
            ...$to,
        ];
    }

    /**
     * @param  list<list<float>>  $curves
     * @return list<list<float>>
     */
    private static function cut(array $from, array $curves, int $count): array
    {
        while (count($curves) < $count) {
            $longest = 0;
            $length = -1.0;
            $at = $from;

            foreach ($curves as $i => $curve) {
                $size = hypot($curve[4] - $at[0], $curve[5] - $at[1]);
                if ($size > $length + 1e-9) {
                    [$longest, $length, $start] = [$i, $size, $at];
                }
                $at = [$curve[4], $curve[5]];
            }

            array_splice($curves, $longest, 1, self::halves($start, $curves[$longest]));
        }

        return $curves;
    }

    /** @return array{list<float>, list<float>} */
    private static function halves(array $from, array $curve): array
    {
        $middle = fn (array $a, array $b): array => [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2];
        [$a, $b, $to] = array_chunk($curve, 2);
        [$ab, $bc, $cd] = [$middle($from, $a), $middle($a, $b), $middle($b, $to)];
        [$abc, $bcd] = [$middle($ab, $bc), $middle($bc, $cd)];
        $at = $middle($abc, $bcd);

        return [[...$ab, ...$abc, ...$at], [...$bcd, ...$cd, ...$to]];
    }

    /**
     * Places along the line, as far apart as each other, and which way it
     * goes there, in degrees. The angle runs on past 180, so that it never
     * jumps.
     *
     * @return array{x: list<float>, y: list<float>, angle: list<float>}
     */
    public function places(int $count): array
    {
        $points = [];

        foreach ($this->shapes() as $shape) {
            $from = $shape['start'];
            $points[] = [...$from, false];

            foreach ($shape['curves'] as $curve) {
                for ($i = 1; $i <= self::PIECES; $i++) {
                    $t = $i / self::PIECES;
                    $u = 1 - $t;
                    $points[] = [
                        $u ** 3 * $from[0] + 3 * $u ** 2 * $t * $curve[0] + 3 * $u * $t ** 2 * $curve[2] + $t ** 3 * $curve[4],
                        $u ** 3 * $from[1] + 3 * $u ** 2 * $t * $curve[1] + 3 * $u * $t ** 2 * $curve[3] + $t ** 3 * $curve[5],
                        true,
                    ];
                }
                $from = [$curve[4], $curve[5]];
            }
        }

        $lengths = [0.0];
        for ($i = 1; $i < count($points); $i++) {
            $lengths[$i] = $lengths[$i - 1] + ($points[$i][2] ? hypot($points[$i][0] - $points[$i - 1][0], $points[$i][1] - $points[$i - 1][1]) : 0);
        }

        $whole = $lengths[count($lengths) - 1];
        $places = ['x' => [], 'y' => [], 'angle' => []];
        $next = 1;

        for ($i = 0; $i < $count; $i++) {
            $far = $whole * $i / ($count - 1);
            while ($next < count($points) - 1 && ($lengths[$next] < $far || ! $points[$next][2])) {
                $next++;
            }

            [$ax, $ay] = $points[$next - 1];
            [$bx, $by] = $points[$next];
            $piece = $lengths[$next] - $lengths[$next - 1];
            $t = $piece > 0 ? ($far - $lengths[$next - 1]) / $piece : 0;
            $angle = $piece > 0 ? rad2deg(atan2($by - $ay, $bx - $ax)) : ($places['angle'][$i - 1] ?? 0.0);

            if ($i > 0) {
                $angle -= 360 * round(($angle - $places['angle'][$i - 1]) / 360);
            }

            $places['x'][] = round($ax + $t * ($bx - $ax), 3);
            $places['y'][] = round($ay + $t * ($by - $ay), 3);
            $places['angle'][] = round($angle, 2);
        }

        return $places;
    }
}
