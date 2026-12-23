<?php

namespace Native\Mobile\Edge;

use InvalidArgumentException;

/**
 * A colour that follows a `SharedValue`. Made by
 * `SharedValue::interpolateColors()`, for `:bg`, `:color` and `:border-color`.
 */
final class SharedColor
{
    /**
     * @param  list<float>  $input  rising
     * @param  list<int>  $colors  ARGB, one for each input stop
     *
     * @internal
     */
    public function __construct(
        private readonly SharedValue $value,
        private readonly array $input,
        private readonly array $colors,
    ) {}

    /** Stops a mix that isn't of red, green and blue is drawn with between two of its own. */
    private const STEPS = 16;

    /**
     * Stops that lie close enough together for a mix of red, green and blue
     * to follow the one through `$space`.
     *
     * @internal
     *
     * @param  list<float>  $input  rising
     * @param  list<int>  $colors  ARGB, one for each input stop
     */
    public static function through(string $space, SharedValue $value, array $input, array $colors): self
    {
        if ($space === 'rgb') {
            return new self($value, $input, $colors);
        }

        $steps = [$input[0]];
        $mixed = [$colors[0]];

        for ($i = 1; $i < count($input); $i++) {
            if ($input[$i] > $input[$i - 1]) {
                for ($step = 1; $step < self::STEPS; $step++) {
                    $t = $step / self::STEPS;
                    $steps[] = $input[$i - 1] + $t * ($input[$i] - $input[$i - 1]);
                    $mixed[] = ColorSpace::mix($space, $colors[$i - 1], $colors[$i], $t);
                }
            }

            $steps[] = $input[$i];
            $mixed[] = $colors[$i];
        }

        return new self($value, $steps, $mixed);
    }

    /** ARGB for anything the colour attributes take. */
    public static function parse(string $color): int
    {
        $hex = TailwindParser::resolveColorValue($color)
            ?? throw new InvalidArgumentException("Unknown colour [{$color}]. Use a palette name such as red-500, or a hex value.");
        $digits = substr($hex, 1);

        return hexdec(strlen($digits) === 6 ? 'FF'.$digits : $digits);
    }

    /** `#AARRGGBB`, for PHP's own idea of where the value is. */
    public function value(): string
    {
        return sprintf('#%08X', $this->argb($this->value->value()));
    }

    /**
     * The wire format: the value's own, with `|color:{inputs}:{AARRGGBB,…}`
     * behind it. Keep the maths in step with `SharedValueFormula` in Swift
     * and Kotlin.
     */
    public function __toString(): string
    {
        return $this->value.'|color:'.implode(',', $this->input).':'
            .implode(',', array_map(fn (int $color) => sprintf('%08X', $color), $this->colors));
    }

    private function argb(float $v): int
    {
        $last = count($this->input) - 1;

        if ($v <= $this->input[0]) {
            return $this->colors[0];
        }

        for ($i = 1; $i <= $last; $i++) {
            if ($v <= $this->input[$i]) {
                $t = ($v - $this->input[$i - 1]) / ($this->input[$i] - $this->input[$i - 1]);

                return self::mix($this->colors[$i - 1], $this->colors[$i], $t);
            }
        }

        return $this->colors[$last];
    }

    /** Weighted by opacity, so a fade from transparent has no black in it. */
    private static function mix(int $from, int $to, float $t): int
    {
        $fromAlpha = ($from >> 24 & 0xFF) * (1 - $t);
        $toAlpha = ($to >> 24 & 0xFF) * $t;
        $alpha = $fromAlpha + $toAlpha;

        if ($alpha <= 0) {
            return 0;
        }

        $mixed = (int) round($alpha) << 24;

        foreach ([16, 8, 0] as $shift) {
            $channel = (($from >> $shift & 0xFF) * $fromAlpha + ($to >> $shift & 0xFF) * $toAlpha) / $alpha;
            $mixed |= (int) round($channel) << $shift;
        }

        return $mixed;
    }
}
