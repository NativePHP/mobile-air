<?php

namespace Tests\Fixtures\Edge;

use Native\Mobile\Edge\SharedValue;
use Tests\Fixtures\Edge\Maths\{Limits, Side as Direction};

use const Tests\Fixtures\Edge\Maths\STEP;

use function Tests\Fixtures\Edge\Maths\eased as slow;

/** Functions that name things through imports, laid out in many ways. Not a .php file, as Pint would lay it out in one. */
class ImportingFunctions
{
    use ImportingFunctionsTrait;

    /** @return array<string, array{SharedValue, float}> */
    public static function all(SharedValue $x): array
    {
        return [
            'function' => [$x->map(fn (float $v) => slow($v)), 50],
            'constant' => [$x->map(fn (float $v) => $v + STEP + \M_PI * 0), 15],
            'class' => [$x->map(fn (float $v) => Limits::within($v * 100) + Limits::FAR), 600],
            'enum' => [$x->map(fn (float $v) => $v * Direction::Left->value), -10],
            'full name' => [$x->map(fn (float $v) => \abs(-$v) + Maths\PI), 13],
            'php\'s own' => [$x->map(fn (float $v): float|int => min($v, PHP_INT_MAX)), 10],
            'trait' => [$x->map((new self)->fromTrait(...)), 11],
            'ends on the next line' => [
                $x->map(
                    fn (float $v) => $v * 2 // Twice.
                ),
                20,
            ],
            'over lines' => [$x->map(
                static fn (
                    float $v,
                    float $by = 0x10,
                ): float => $v
                    * $by
                    + 1_000
            ), 1160],
            'old closure' => [$x->map(static function (float $v) use ($x): float {
                if ($v > 5) return $v + $x->value(); else if ($v > 3) return 1;
                /* Never here. */
                return 0;
            }), 20],
        ];
    }
}

trait ImportingFunctionsTrait
{
    private float $one = 1;

    public function fromTrait(float $v): float
    {
        return $v + $this->one;
    }
}
