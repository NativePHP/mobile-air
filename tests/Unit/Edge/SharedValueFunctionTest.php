<?php

use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Edge\SharedValue as Shared;
use Tests\Fixtures\Edge\ImportingFunctions;

/**
 * Functions of the app's own, translated to steps for the UI thread. The
 * references and results of the first test are what SharedValueFormulaTests
 * in Swift and Kotlin work out for themselves.
 */
function steps(SharedValue $result, SharedValue ...$values): string
{
    $names = array_map(fn (int $i) => '__sv:'.($i + 1), array_keys($values));

    return str_replace(array_map(fn (SharedValue $value) => "__sv:{$value->id}", $values), $names, (string) $result);
}

function doubled(float $v): float
{
    return $v * 2;
}

class FunctionScreen
{
    private const LIMIT = 100;

    private static float $gap = 8;

    public SharedValue $x;

    private int $width = 300;

    public array $stops = ['start' => 10, 'end' => 20];

    public ?object $theme = null;

    public function __construct()
    {
        $this->x = SharedValue::make(150);
    }

    private function past(float $v): float
    {
        return max(0, $v - self::LIMIT);
    }

    protected static function halved(float $v): float
    {
        return $v / 2;
    }

    public function rubber(): SharedValue
    {
        return $this->x->map(fn (float $v) => min($v, static::LIMIT) + self::halved($this->past($v)));
    }

    public function surroundings(): SharedValue
    {
        return SharedValue::derive(function () {
            return $this->x->value() / $this->width + $this->stops['end'] + self::$gap + ($this->theme?->size ?? 1);
        });
    }

    public function named(): SharedValue
    {
        return $this->x->map($this->past(...));
    }

    public function forever(float $v): float
    {
        return $this->forever($v - 1);
    }
}

it('sends a function as steps, and works it out itself', function (Closure $make, string $steps, float $result) {
    $x = SharedValue::make(-7.5);
    $y = SharedValue::make(2);
    $made = $make($x, $y);

    expect(steps($made, $x, $y))->toBe($steps)
        ->and($made->value())->toEqualWithDelta($result, 1e-12);
})->with([
    'choice' => [
        fn (Shared $x, Shared $y) => $x->map(fn (float $v) => $v > 0 ? $v : $v / 4),
        '__sv:1|let:0|gt:0|get:0|get:0|div:4|if|finite', -1.875,
    ],
    'logic' => [
        fn (Shared $x, Shared $y) => SharedValue::derive(fn () => ($x->value() < 0 && ! ($y->value() >= 3)) || $y->value() == 9),
        '__sv:1:-7.5|lt:0|__sv:2:2|let:0|gte:3|not|and|get:0|eq:9|or|finite', 1,
    ],
    'comparisons' => [
        fn (Shared $x, Shared $y) => SharedValue::derive(fn () => ($x->value() <= $y->value()) + ($x->value() != $y->value()) * 2),
        '__sv:1:-7.5|let:0|__sv:2:2|let:1|lte|get:0|get:1|ne|mul:2|add|finite', 3,
    ],
    'rounding' => [
        fn (Shared $x, Shared $y) => $x->map(fn (float $v) => round($v) * 1000 + floor($v) * 100 + ceil($v) * 10 + (int) $v),
        '__sv:1|let:0|round|mul:1000|get:0|floor|mul:100|add|get:0|ceil|mul:10|add|get:0|trunc|add|finite', -8877,
    ],
    'remainder and power' => [
        fn (Shared $x, Shared $y) => SharedValue::derive(fn () => fmod($x->value(), $y->value()) + $y->value() ** 3 + 2 ** $y->value()),
        '__sv:1:-7.5|__sv:2:2|let:0|mod|get:0|pow:3|add|get:0|under:2|pow|add|finite', 10.5,
    ],
    'waves' => [
        fn (Shared $x, Shared $y) => SharedValue::derive(fn () => sin($x->value()) + cos($x->value()) + tan($y->value()) + atan2($x->value(), $y->value()) + atan($y->value())),
        '__sv:1:-7.5|let:0|sin|get:0|cos|add|__sv:2:2|let:1|tan|add|get:0|get:1|atan2|add|get:1|atan|add|finite', -2.9794497394546973,
    ],
    'roots and logs' => [
        fn (Shared $x, Shared $y) => $y->map(fn (float $v) => sqrt($v) + exp($v) + log($v) + abs(-$v) + asin($v / 4) + acos($v / 4)),
        '__sv:2|let:0|sqrt|get:0|exp|add|get:0|log|add|get:0|mul:-1|abs|add|get:0|div:4|let:1|asin|add|get:1|acos|add|finite', 13.067213168658627,
    ],
    'not a number' => [
        fn (Shared $x, Shared $y) => $x->map(fn (float $v) => sqrt($v)),
        '__sv:1|sqrt|finite', 0,
    ],
    'whole part of what is not a number' => [
        fn (Shared $x, Shared $y) => $x->map(fn (float $v) => (int) sqrt($v) > -1),
        '__sv:1|sqrt|trunc|gt:-1|finite', 1,
    ],
    'divided by 0' => [
        fn (Shared $x, Shared $y) => $y->map(fn (float $v) => 5 / ($v - 2) + $v % 0),
        '__sv:2|let:0|sub:2|under:5|div|get:0|trunc|mod:0|add|finite', 0,
    ],
]);

it('does not turn an angle around for a value that rests at -0', function () {
    $x = SharedValue::make(-0.0);

    expect(SharedValue::derive(fn () => atan2($x->value(), $x->value()))->value())->toBe(0.0);
});

it('reads variables, ifs and returns', function () {
    $x = SharedValue::make(30);

    $eased = $x->map(function (float $v): float {
        if ($v < 0) {
            return 0;
        } elseif ($v > 1000) {
            return 1000;
        }

        $step = 1;

        if ($v > 20) {
            $step = 2;
            $unused = 3;
        } else {
            $step += 4;
        }

        $v -= 10;

        return $v * $step;
    });

    expect($eased->value())->toBe(40.0);
    $x->setValue(15);
    expect($eased->value())->toBe(25.0);
    $x->setValue(-5);
    expect($eased->value())->toBe(0.0);
    $x->setValue(5000);
    expect($eased->value())->toBe(1000.0);
});

it('picks the arm of a match', function (float $at, float $result) {
    $x = SharedValue::make($at);

    $snapped = $x->map(fn (float $v) => match (true) {
        default => 300,
        $v < 50 => 0,
        $v < 150, $v == 200 => 100,
    });
    $named = $x->map(fn (float $v) => match ((int) $v) {
        10, 20 => 1,
        120 => 2,
        default => 3,
    });

    expect($snapped->value())->toBe($result)
        ->and($named->value())->toBe(match ($at) {
            10.0 => 1.0, 120.0 => 2.0, default => 3.0
        });
})->with([[10.0, 0.0], [120.0, 100.0], [200.0, 100.0], [160.0, 300.0]]);

it('takes along what the function can see', function () {
    $screen = new FunctionScreen;

    expect($screen->rubber()->value())->toBe(125.0)
        ->and($screen->surroundings()->value())->toBe(29.5)
        ->and($screen->named()->value())->toBe(50.0);
});

it('calls other functions', function () {
    $x = SharedValue::make(9);
    $twice = fn (float $v, float $by = 2) => $v * $by;

    expect($x->map(fn (float $v) => $twice($twice($v), by: 3))->value())->toBe(54.0)
        ->and($x->map(fn (float $v) => doubled($v))->value())->toBe(18.0)
        ->and($x->map(sqrt(...))->value())->toBe(3.0)
        ->and($x->map(doubled(...))->value())->toBe(18.0);
});

it('finds what a function names, however it is laid out', function () {
    require_once __DIR__.'/../../Fixtures/Edge/MathFunctions.php';
    require_once __DIR__.'/../../Fixtures/Edge/ImportingFunctions.inc';

    foreach (ImportingFunctions::all(SharedValue::make(10)) as $which => [$made, $result]) {
        expect($made->value())->toBe((float) $result, $which);
    }
});

it('holds operators as tight as PHP does', function () {
    $x = SharedValue::make(3);
    $function = fn (float $v) => -$v ** 2 + 2 ** 3 ** 2 / 4 - 7 % 4 * $v.'' === '' || ! $v > 2 ? 1 : 2;

    expect(fn () => $x->map($function))->toThrow(InvalidArgumentException::class, '`.`')
        ->and($x->map(fn (float $v) => -$v ** 2 + 2 ** 3 ** 2 / 4 - 7 % 4 * $v)->value())->toBe(110.0)
        ->and($x->map(fn (float $v) => $v > 1 && $v < 2 || $v > 2 && ! ($v == 4) ? $v - 1 - 1 : 9)->value())->toBe(1.0)
        ->and($x->map(fn (float $v) => 1 + $w = $v * 2 + 1)->value())->toBe(8.0)
        ->and($x->map(fn (float $v) => (int) $v / 2)->value())->toBe(1.5);
});

it('works out what does not move with PHP\'s own rules', function () {
    $x = SharedValue::make(1);
    $side = 'left';
    $points = [10, 20, 30];

    expect(steps($x->map(fn (float $v) => $side === 'left' ? -$v : $v), $x))->toBe('__sv:1|mul:-1|finite')
        ->and(steps($x->map(fn (float $v) => $v * count($points) + $points[1] + intdiv(7, 2) + M_PI * 0), $x))->toBe('__sv:1|mul:3|add:20|add:3|add:0|finite');
});

it('stands still while nothing in the function moves', function () {
    $x = SharedValue::make(30);
    $open = false;

    foreach ([$x->map(fn (float $v) => $open ? $v : hypot(3, 4)), SharedValue::derive(fn () => $open ? $x->value() : 5)] as $still) {
        expect($still->value())->toBe(5.0)
            ->and((string) $still)->toBe("__sv:{$still->id}")
            ->and($still->id)->not->toBe($x->id);
    }
});

it('starts with a value, which is what native knows a reference by', function () {
    $x = SharedValue::make(2);
    $all = [
        $x->map(fn (float $v) => 5 - $v),
        $x->map(fn (float $v) => 1 / (1 + $v)),
        $x->map(fn (float $v) => $v > 3 ? 1 : 2),
        $x->map(fn (float $v) => true xor $v > 1),
        $x->map(fn (float $v) => hypot(3, $v) + 2 ** $v - atan2(1, $v)),
    ];

    foreach ($all as $made) {
        expect((string) $made)->toStartWith('__sv:');
    }

    expect($all[0]->value())->toBe(3.0)->and($all[2]->value())->toBe(2.0)->and($all[3]->value())->toBe(0.0);
});

it('goes on from a formula, and a formula from it', function () {
    $x = SharedValue::make(100);
    $half = $x->interpolate([0, 200], [0, 1]);
    $mapped = $half->map(fn (float $v) => $v * $v)->multiply(10);

    expect(steps($mapped, $x))->toBe('__sv:1|interp:0,200:0,1|let:0|get:0|mul|finite|mul:10')
        ->and($mapped->value())->toBe(2.5)
        ->and($mapped->interpolateColors([0, 5], ['black', 'white'])->value())->toBe('#FF808080')
        ->and(SharedValue::derive(fn () => $half->value() + $x->clamp(0, 50)->value())->value())->toBe(50.5);
});

it('nests functions of several values without mixing them up', function () {
    $x = SharedValue::make(3);
    $y = SharedValue::make(4);
    $length = SharedValue::derive(fn () => hypot($x->value(), $y->value()));
    $sum = SharedValue::derive(fn () => $x->value() * $length->value() + $x->value() + $length->value());

    expect($sum->value())->toBe(23.0);
    $x->setValue(0);
    expect($sum->value())->toBe(4.0);
});

it('tells functions on one line apart', function () {
    $x = SharedValue::make(10);
    $y = SharedValue::make(20);
    [$a, $b, $c] = [$x->map(fn ($v) => $v * 2), $x->map(fn ($v) => $v * 3), $x->map(fn ($v) => $v > 1000 ? 0 : $v * 3)];
    [$d, $e] = [SharedValue::derive(fn () => $x->value() - $y->value()), SharedValue::derive(fn () => $y->value() - $x->value())];

    expect([$a->value(), $b->value(), $c->value(), $d->value(), $e->value()])->toBe([20.0, 30.0, 30.0, -10.0, 10.0])
        ->and((string) $c)->toContain('gt:1000')
        ->and([$x->value(), $y->value()])->toBe([10.0, 20.0]);

    $make = fn (SharedValue $x) => SharedValue::derive(fn () => ($twice = $x->value() * 2) + $twice);
    expect($make($x)->value())->toBe(40.0);
});

it('does not guess when it cannot tell them apart', function () {
    $x = SharedValue::make(10);

    expect(fn () => [$x->map(fn ($v) => $v == 0.123 ? 5 : $v), $x->map(fn ($v) => $v == 0.456 ? 5 : $v)])
        ->toThrow(InvalidArgumentException::class, 'Put each on a line of its own');
});

it('refuses what only PHP can do', function (Closure $make, string $why) {
    expect(fn () => $make(SharedValue::make(1)))->toThrow(InvalidArgumentException::class, $why);
})->with([
    'the value itself' => [fn (Shared $x) => SharedValue::derive(fn () => $x * 2), 'read it with `->value()`'],
    'the clock' => [fn (Shared $x) => $x->map(fn (float $v) => $v + time()), "it can't do time()"],
    'chance' => [fn (Shared $x) => $x->map(fn (float $v) => $v + rand(1, 5)), "it can't do rand()"],
    'a string' => [fn (Shared $x) => $x->map(fn (float $v) => $v > 1 ? 'red' : 'blue'), 'a value of type string'],
    'a property' => [fn (Shared $x) => $x->map(fn (float $v) => $x->seen = $v), 'changing anything but a variable'],
    'moving a motion' => [fn (Shared $x) => $x->map(fn (float $v) => $x->spring(to: 5)), 'spring() of a SharedValue'],
    'too few arguments' => [fn (Shared $x) => $x->map(fn (float $v, float $w) => $v + $w), 'the parameter $w'],
    'itself' => [fn (Shared $x) => $x->map((new FunctionScreen)->forever(...)), 'forever() calls itself'],
    'no default' => [fn (Shared $x) => $x->map(fn (float $v) => match (true) {
        $v > 1 => 2,
    }), 'a match without a default'],
    'a loop' => [fn (Shared $x) => $x->map(function (float $v) {
        foreach ([1, 2] as $i) {
            $v += $i;
        }

        return $v;
    }), "it can't do a loop"],
    'no result' => [fn (Shared $x) => $x->map(function (float $v) {
        if ($v > 1) {
            return 1;
        }
    }), 'can end without returning a number'],
    'set on one side' => [fn (Shared $x) => $x->map(function (float $v) {
        if ($v > 1) {
            $w = 1;
        }

        return $w;
    }), "\$w, which isn't set on every way here"],
]);

it('says which line it is on', function () {
    $line = __LINE__ + 1;
    $make = fn () => SharedValue::make()->map(fn (float $v) => new stdClass);

    expect($make)->toThrow(InvalidArgumentException::class, "making an object (line {$line} of ".__FILE__.')');
});

it('refuses more than a frame has time for', function () {
    $grow = function (SharedValue $x): void {
        for ($i = 0; $i < 600; $i++) {
            $x = $x->map(fn (float $v) => sin($v) + $i);
        }

        $x->value();
    };

    expect(fn () => $grow(SharedValue::make(1)))->toThrow(InvalidArgumentException::class, 'too much to work out on every frame');
});

it('can only be moved through the values it follows', function (Closure $act) {
    $x = SharedValue::make(1);
    $y = SharedValue::make(2);

    expect(fn () => $act(SharedValue::derive(fn () => $x->value() + $y->value())))->toThrow(LogicException::class);
})->with([
    'animated' => [fn (Shared $sum) => $sum->spring(to: 5)],
    'set' => [fn (Shared $sum) => $sum->setValue(5)],
    'driven' => [fn (Shared $sum) => $sum->drivenId('pan-x', formula: true)],
]);

it('sets the value under a formula, as a drag bound to it does', function () {
    $x = SharedValue::make(1);
    $doubled = $x->multiply(2);
    $doubled->setValue(5);

    expect([$x->value(), $doubled->value(), $doubled->assignedValue()])->toBe([5.0, 10.0, 5.0]);
});

// ── As PHP would work it out ────────────────────────

abstract class SharedCurveBase
{
    public const SHARE = 2;

    public static function late(float $v): float
    {
        return $v * static::SHARE;
    }

    public function own(): Closure
    {
        return fn (float $v) => $this->curve($v);
    }

    public static function lateClosure(): Closure
    {
        return static fn (float $v) => $v * static::SHARE;
    }

    private function curve(float $v): float
    {
        return $v * 2;
    }
}

final class SharedCurveChild extends SharedCurveBase
{
    public const SHARE = 5;

    private function curve(float $v): float
    {
        return $v * 5;
    }
}

function sharedHalf(int $n): float
{
    return $n / 2;
}

it('gives what PHP gives', function (Closure $function) {
    foreach ([0.0, 0.37, -0.61, 1.0, 7.3, -11.9, 391.6] as $at) {
        $real = @$function($at);

        expect(SharedValue::make($at)->map($function)->value())->toEqualWithDelta((float) $real, 1e-9);
    }
})->with([
    'an assignment after and' => [function (float $x) {
        $x > 100 and $x = 100;

        return $x;
    }],
    'an assignment after ||' => [function (float $x) {
        $x < 1 || ($x = $x * 3);

        return $x;
    }],
    'an int parameter' => [fn (int $x) => $x * 2],
    'an int result' => [fn (float $x): int => $x * 1.5],
    'a bool result' => [fn (float $x): bool => $x],
    'an int parameter of a helper' => [fn (float $x) => sharedHalf($x)],
    'late static binding' => [fn (float $x) => SharedCurveChild::late($x)],
    'late static binding in a closure' => [SharedCurveChild::lateClosure()],
    'a private method that a child has too' => [(new SharedCurveChild)->own()],
    'match (true) on a number' => [fn (float $x) => match (true) {
        $x => 5, default => 6
    }],
]);

it('tells functions on one line apart by the values of the device', function () {
    $x = SharedValue::make(10);
    [$sum, $difference] = [SharedValue::derive(fn () => $x->value() + SharedValue::keyboard()->value()), SharedValue::derive(fn () => $x->value() - SharedValue::keyboard()->value())];

    expect((string) $sum)->toEndWith('|add|finite')->and((string) $difference)->toEndWith('|sub|finite');
});

it('refuses a result or a number that is something else', function (Closure $function, string $why) {
    expect(fn () => SharedValue::make(1)->map($function))->toThrow(InvalidArgumentException::class, $why);
})->with([
    'an array' => [fn (float $x) => [$x], 'a value of type array'],
    'nothing' => [fn (float $x) => null, 'a value of type null'],
    'text' => [fn (float $x) => 'abc', 'a value of type string'],
]);

it('refuses a SharedValue where its number is meant', function (Closure $make) {
    expect(fn () => $make(SharedValue::make(2)))->toThrow(InvalidArgumentException::class, 'read it with `->value()`');
})->with([
    'compared' => [fn (Shared $y) => SharedValue::derive(fn () => $y > 3 ? 1 : 0)],
    'as the result' => [fn (Shared $y) => SharedValue::derive(fn () => $y)],
    'as a condition' => [fn (Shared $y) => SharedValue::derive(fn () => $y ? 1 : 0)],
    'in max()' => [fn (Shared $y) => SharedValue::derive(fn () => max($y, 3))],
]);

it('can ask whether there is a SharedValue', function () {
    $y = SharedValue::make(2);

    expect(SharedValue::derive(fn () => $y === null ? 0 : $y->value() * 2)->value())->toBe(4.0);
});

it('makes 0 of a constant that is not finite', function () {
    expect(SharedValue::make(1)->map(fn (float $x) => log(0))->value())->toBe(0.0)
        ->and(SharedValue::make(1)->map(fn (float $x) => sqrt(-4) + 1)->value())->toBe(0.0);
});

it('refuses ifs that would take forever to go through', function () {
    $source = '<?php return function (float $v) {'.str_repeat('if ($v > 1) { if ($v > 2) { return $v; } $v += 1; }', 24).' return $v; };';
    $file = tempnam(sys_get_temp_dir(), 'sv').'.php';
    file_put_contents($file, $source);

    try {
        expect(fn () => SharedValue::make(1)->map(require $file))->toThrow(InvalidArgumentException::class, 'this many `if`s');
    } finally {
        unlink($file);
    }
});
