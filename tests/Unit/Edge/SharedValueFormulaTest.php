<?php

use Native\Mobile\Edge\SharedValue;

/**
 * A reference with its ids replaced by a, b, c … in the order of the values.
 *
 * @param  list<SharedValue>  $values
 */
function refTo(string|Stringable $formula, SharedValue ...$values): string
{
    $names = array_map(fn (int $i) => '__sv:'.chr(97 + $i), array_keys($values));

    return str_replace(array_map(fn (SharedValue $value) => "__sv:{$value->id}", $values), $names, (string) $formula);
}

it('sends a chain of steps, and works it out itself', function () {
    $x = SharedValue::make(5);
    $formula = $x->multiply(2)->subtract(3)->divide(4);

    expect(refTo($formula, $x))->toBe('__sv:a|mul:2|sub:3|div:4')
        ->and($formula->value())->toBe(1.75)
        ->and(SharedValue::make(50)->min(10)->max(4)->value())->toBe(10.0);
});

it('combines values, each with the number it starts at', function () {
    $x = SharedValue::make(10);
    $y = SharedValue::make(5);
    $z = SharedValue::make(4);

    expect(refTo($x->add($y->multiply(2)), $x, $y))->toBe('__sv:a:10|__sv:b:5|mul:2|add')
        ->and($x->add($y->multiply(2))->value())->toBe(20.0)
        ->and(refTo($x->subtract($y)->multiply($z), $x, $y, $z))->toBe('__sv:a:10|__sv:b:5|sub|__sv:c:4|mul')
        ->and($x->subtract($y)->multiply($z)->value())->toBe(20.0)
        ->and($x->min($y)->value())->toBe(5.0)
        ->and($x->max($y)->value())->toBe(10.0);
});

it('is 0 while the other value is 0 in a division', function () {
    expect(SharedValue::make(10)->divide(SharedValue::make())->value())->toBe(0.0);
});

it('leaves the values it combines alone', function () {
    $x = SharedValue::make(10);
    $x->add(SharedValue::make(5));

    expect((string) $x)->toBe("__sv:{$x->id}")->and($x->value())->toBe(10.0);
});

it('maps to a colour', function (float $at, string $color) {
    $x = SharedValue::make($at);
    $formula = $x->interpolateColors([0, 100, 200], ['transparent', '#FF0000', '#00F']);

    expect($formula->value())->toBe($color)
        ->and(refTo($formula, $x))->toBe('__sv:a|color:0,100,200:00000000,FFFF0000,FF0000FF');
})->with([
    'before the first' => [-5, '#00000000'],
    'no black on the way from transparent' => [50, '#80FF0000'],
    'between two' => [150, '#FF800080'],
    'past the last' => [900, '#FF0000FF'],
]);

it('takes the colours the attributes take', function () {
    expect(SharedValue::make()->interpolateColors([0, 1], ['black/50', 'white'])->value())->toBe('#80000000');
});

it('rejects colours it cannot mix', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'unknown colour' => [fn () => SharedValue::make()->interpolateColors([0, 1], ['reddish', 'white'])],
    'one stop' => [fn () => SharedValue::make()->interpolateColors([0], ['white'])],
    'too few colours' => [fn () => SharedValue::make()->interpolateColors([0, 1], ['white'])],
    'stops back and forth' => [fn () => SharedValue::make()->interpolateColors([0, 2, 1], ['white', 'black', 'white'])],
]);

it('follows the device through fixed ids', function () {
    expect((string) SharedValue::keyboard())->toBe('__sv:-1')
        ->and((string) SharedValue::tiltX())->toBe('__sv:-2')
        ->and((string) SharedValue::tiltY()->add(5))->toBe('__sv:-3|add:5')
        ->and(SharedValue::keyboard()->interpolate([0, 300], [1, 0])->value())->toBe(1.0);
});

it('leaves what the device drives alone', function (Closure $act) {
    expect($act)->toThrow(LogicException::class, 'The device drives this SharedValue');
})->with([
    'set' => [fn () => SharedValue::keyboard()->setValue(1)],
    'animate' => [fn () => SharedValue::tiltX()->spring(to: 1)],
]);
