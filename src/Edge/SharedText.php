<?php

namespace Native\Mobile\Edge;

use InvalidArgumentException;

/**
 * A number written out as text that follows a `SharedValue`. Made by
 * `SharedValue::text()` and `SharedValue::time()`, for the `:text` of a
 * `<native:text>`.
 */
final class SharedText
{
    private const MAX_DECIMALS = 6;

    /** Whole numbers are exact in a float up to here. */
    private const LARGEST = 9.0e15;

    /** @internal */
    public function __construct(
        private readonly SharedValue $value,
        private readonly int $decimals = 0,
        private readonly string $prefix = '',
        private readonly string $suffix = '',
        private readonly string $separator = '',
        private readonly string $point = '.',
        private readonly bool $time = false,
    ) {
        if ($decimals < 0 || $decimals > self::MAX_DECIMALS) {
            throw new InvalidArgumentException('A text can show from 0 to '.self::MAX_DECIMALS.' decimals.');
        }
    }

    /** What it says for the number PHP has. */
    public function value(): string
    {
        $number = $this->value->value();
        $scale = 10 ** $this->decimals;
        $size = min(self::LARGEST, abs($number) * $scale);
        // A clock says 0:59 until the minute is up.
        $units = (int) floor($this->time ? $size + 1e-6 : $size + 0.5);
        $whole = intdiv($units, $scale);
        $decimals = $this->decimals === 0 ? '' : $this->point.str_pad((string) ($units % $scale), $this->decimals, '0', STR_PAD_LEFT);
        $written = $this->time ? self::clock($whole) : self::grouped((string) $whole, $this->separator);

        return ($number < 0 && $units > 0 ? '-' : '').$this->prefix.$written.$decimals.$this->suffix;
    }

    private static function clock(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);

        return $minutes < 60
            ? sprintf('%d:%02d', $minutes, $seconds % 60)
            : sprintf('%d:%02d:%02d', intdiv($minutes, 60), $minutes % 60, $seconds % 60);
    }

    private static function grouped(string $digits, string $separator): string
    {
        return $separator === '' ? $digits : strrev(implode(strrev($separator), str_split(strrev($digits), 3)));
    }

    public function __toString(): string
    {
        return $this->value();
    }

    /**
     * What goes along with the text. Keep the way it is written in step with
     * `SharedValueText` in Swift and Kotlin.
     *
     * @internal
     *
     * @return array<string, string|int>
     */
    public function props(): array
    {
        return [
            'text_sv' => (string) $this->value,
            'text_decimals' => $this->decimals,
            ...array_filter([
                'text_prefix' => $this->prefix,
                'text_suffix' => $this->suffix,
                'text_separator' => $this->separator,
                'text_point' => $this->point === '.' ? '' : $this->point,
                'text_style' => $this->time ? 'time' : '',
            ], fn (string $part) => $part !== ''),
        ];
    }
}
