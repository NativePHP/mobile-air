<?php

namespace Native\Mobile\Edge\Elements;

use InvalidArgumentException;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\SharedColor;
use Native\Mobile\Edge\SharedPath;
use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Edge\VectorPath;

/**
 * A line or a shape from SVG path data:
 *
 *     <native:path d="M4 12l5 5L20 6" stroke="emerald-500" stroke-width="3" />
 *
 * What it is drawn with can follow a `SharedValue`: `d` (one from
 * `interpolatePaths()`), `stroke`, `fill`, `stroke-width`, `trim-start`,
 * `trim-end` and `dash-offset`.
 *
 * `d` is in the units of `view-box` and grows with the element. The width of
 * the stroke and its dashes are in points, however big that is.
 */
class Path extends Element
{
    private const CAPS = ['round', 'butt', 'square'];

    private const JOINS = ['round', 'miter', 'bevel'];

    protected string $type = 'path';

    protected array $pathProps = [];

    /** @var array{float, float, float, float}|null left, top, width, height */
    private ?array $viewBox = null;

    public static function make(string|SharedPath $d = ''): static
    {
        $path = new static;

        return $d === '' ? $path : $path->d($d);
    }

    public function applyAttributes(array $attrs): void
    {
        $take = fn (string $name) => $attrs[$name] ?? $attrs[lcfirst(str_replace('-', '', ucwords($name, '-')))] ?? null;

        // Before `d`, which only sets a box when there is none.
        if (($viewBox = $take('view-box')) !== null) {
            $this->viewBox($viewBox);
        }
        if (($d = $take('d')) !== null) {
            $this->d($d);
        }
        if (($stroke = $take('stroke')) !== null) {
            $this->stroke($stroke);
        }
        if (($fill = $take('fill')) !== null && ! is_bool($fill)) {
            $this->fillColor($fill);
        }
        foreach (['stroke-width', 'trim-start', 'trim-end', 'dash-offset'] as $name) {
            if (($value = $take($name)) !== null) {
                $this->number(str_replace('-', '_', $name), $value);
            }
        }
        if (($cap = $take('cap')) !== null) {
            $this->oneOf('cap', $cap, self::CAPS);
        }
        if (($join = $take('join')) !== null) {
            $this->oneOf('join', $join, self::JOINS);
        }
        if (($dash = $take('dash')) !== null) {
            $this->dash(is_array($dash) ? $dash : preg_split('/[\s,]+/', trim((string) $dash)));
        }
        if (($stretch = $take('stretch')) !== null) {
            $this->stretch(! in_array($stretch, [false, 'false', '0', 0], true));
        }
    }

    public function d(string|SharedPath $d): static
    {
        if ($d instanceof SharedPath) {
            $this->pathProps = [...$this->pathProps, ...$d->props(), 'd' => (string) $d->value()];
            $this->measure(...$d->paths());

            return $this;
        }

        $path = VectorPath::parse($d);
        $this->pathProps['d'] = (string) $path;
        $this->measure($path);

        return $this;
    }

    /** Without a box of its own it is as big as what it draws. */
    private function measure(VectorPath ...$paths): void
    {
        if ($this->viewBox !== null) {
            return;
        }

        $bounds = array_map(fn (VectorPath $path) => $path->bounds(), $paths);
        $this->box(0, 0, max(1, ...array_column($bounds, 2)), max(1, ...array_column($bounds, 3)));
        $this->viewBox = null;
    }

    /** @param  string|list<float|int>  $box  `left top width height` */
    public function viewBox(string|array $box): static
    {
        $numbers = is_array($box) ? array_values($box) : preg_split('/[\s,]+/', trim($box));

        if (count($numbers) !== 4 || array_filter($numbers, is_numeric(...)) !== $numbers || $numbers[2] <= 0 || $numbers[3] <= 0) {
            throw new InvalidArgumentException('`view-box` takes four numbers: left, top, width and height.');
        }

        return $this->box(...array_map(floatval(...), $numbers));
    }

    private function box(float $left, float $top, float $width, float $height): static
    {
        $this->viewBox = [$left, $top, $width, $height];
        $this->pathProps = [...$this->pathProps, 'box_x' => $left, 'box_y' => $top, 'box_width' => $width, 'box_height' => $height];

        return $this;
    }

    public function stroke(string|SharedColor $color): static
    {
        return $this->colored('stroke', $color);
    }

    public function fillColor(string|SharedColor $color): static
    {
        return $this->colored('fill_color', $color);
    }

    public function strokeWidth(float|SharedValue $width): static
    {
        return $this->number('stroke_width', $width);
    }

    /** Draw it from `$start` to `$end`, as parts of the whole line from 0 to 1. */
    public function trim(float|SharedValue $start, float|SharedValue $end): static
    {
        return $this->number('trim_start', $start)->number('trim_end', $end);
    }

    /** @param  list<float|int|string>  $lengths  a stroke, a gap and so on, in points */
    public function dash(array $lengths, float|SharedValue|null $offset = null): static
    {
        $lengths = array_values($lengths);

        if ($lengths === [] || array_filter($lengths, fn ($length) => ! is_numeric($length) || $length < 0) !== [] || array_sum($lengths) <= 0) {
            throw new InvalidArgumentException('`dash` takes the lengths of a stroke and a gap, such as `8 4`.');
        }

        // An odd number of them goes round twice, as in SVG.
        $this->pathProps['dash'] = implode(',', array_map(floatval(...), count($lengths) % 2 === 1 ? [...$lengths, ...$lengths] : $lengths));

        return $offset === null ? $this : $this->number('dash_offset', $offset);
    }

    /** Fill the element's own size, whatever that does to its proportions. */
    public function stretch(bool $on = true): static
    {
        $this->pathProps['stretch'] = $on;

        return $this;
    }

    private function colored(string $prop, string|SharedColor $color): static
    {
        unset($this->pathProps[$prop.'_sv']);

        if ($color instanceof SharedColor) {
            $this->pathProps[$prop.'_sv'] = (string) $color;
            $this->pathProps[$prop] = $color->value();

            return $this;
        }

        if ($color === 'none') {
            unset($this->pathProps[$prop]);

            return $this;
        }

        $this->pathProps[$prop] = sprintf('#%08X', SharedColor::parse($color));

        return $this;
    }

    private function number(string $prop, mixed $value): static
    {
        unset($this->pathProps[$prop.'_sv']);

        if ($value instanceof SharedValue) {
            $this->pathProps[$prop.'_sv'] = (string) $value;
            $value = $value->value();
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException('`'.str_replace('_', '-', $prop).'` takes a number or a SharedValue.');
        }

        $this->pathProps[$prop] = (float) $value;

        return $this;
    }

    /** @param  list<string>  $choices */
    private function oneOf(string $prop, mixed $value, array $choices): void
    {
        if (! in_array($value, $choices, true)) {
            throw new InvalidArgumentException("`{$prop}` is one of: ".implode(', ', $choices).'.');
        }

        $this->pathProps[$prop] = $value;
    }

    protected function layoutDefaults(): array
    {
        if (! isset($this->pathProps['box_width'])) {
            return [];
        }

        ['box_width' => $width, 'box_height' => $height] = $this->pathProps;

        // Given one side, the other follows it.
        return match (isset($this->layout['width']) + isset($this->layout['height'])) {
            0 => ['width' => $width, 'height' => $height],
            1 => ['aspect_ratio' => $width / $height],
            2 => [],
        };
    }

    protected function resolveProps(CallbackRegistry $registry): array
    {
        return $this->pathProps;
    }
}
