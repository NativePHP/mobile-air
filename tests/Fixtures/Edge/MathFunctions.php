<?php

namespace Tests\Fixtures\Edge\Maths;

const STEP = 5;
const PI = 3;

function eased(float $v): float
{
    return $v * STEP;
}

enum Side: int
{
    case Left = -1;
    case Right = 1;
}

class Limits
{
    public const FAR = 300;

    public static function within(float $v): float
    {
        return min($v, self::FAR);
    }
}
