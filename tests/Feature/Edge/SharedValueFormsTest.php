<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\Path;
use Native\Mobile\Edge\Motion;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\SharedColor;
use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Edge\VectorPath;

/** What a SharedValue can turn into besides a number: text, a path, a place along one, a mixed colour. */
function propsOf(string $type, array $attributes): array
{
    $element = (new ReflectionMethod(NativeElementCollector::class, 'createElement'))->invoke(null, $type, $attributes);

    return $element->getResolvedProps(new CallbackRegistry);
}

// ── Text ────────────────────────────────────────────

it('writes a number out', function (float $value, array $how, string $text) {
    expect((string) SharedValue::make($value)->text(...$how))->toBe($text);
})->with([
    [41.6, [], '42'],
    [2.5, [], '3'],
    [-2.5, [], '-3'],
    [-0.2, [], '0'],
    [1234567.891, ['decimals' => 2, 'prefix' => '$', 'separator' => ','], '$1,234,567.89'],
    [-1234.5, ['decimals' => 1, 'prefix' => '$', 'separator' => ','], '-$1,234.5'],
    [999.0, ['separator' => ','], '999'],
    [1000.0, ['separator' => '.', 'decimals' => 2, 'point' => ',', 'suffix' => ' €'], '1.000,00 €'],
    [0.05, ['decimals' => 1], '0.1'],
    [3.0, ['decimals' => 3], '3.000'],
]);

it('writes seconds as a clock', function (float $seconds, int $decimals, string $text) {
    expect((string) SharedValue::make($seconds)->time($decimals))->toBe($text);
})->with([
    [0.0, 0, '0:00'],
    [59.99, 0, '0:59'],
    [245.0, 0, '4:05'],
    [3845.0, 0, '1:04:05'],
    [65.255, 2, '1:05.25'],
    [-65.0, 0, '-1:05'],
]);

it('refuses more decimals than native writes', function () {
    SharedValue::make()->text(decimals: 7);
})->throws(InvalidArgumentException::class, 'from 0 to 6');

it('sends the text along with how to write it', function () {
    $value = SharedValue::make(1500);
    $props = propsOf('text', ['text' => $value->text(prefix: '$', separator: ','), 'class' => 'text-lg']);

    expect($props)->toMatchArray([
        'text' => '$1,500', 'text_sv' => (string) $value, 'text_decimals' => 0, 'text_prefix' => '$', 'text_separator' => ',',
    ])->not->toHaveKeys(['text_suffix', 'text_style', 'text_point']);

    expect(propsOf('text', ['text' => $value]))->toMatchArray(['text' => '1500', 'text_sv' => (string) $value])
        ->and(propsOf('text', ['text' => $value->time()])['text_style'])->toBe('time');
});

// ── Paths ───────────────────────────────────────────

it('brings a path down to lines and curves', function (string $path, string $expected) {
    expect((string) VectorPath::parse($path))->toBe($expected);
})->with([
    'relative' => ['m10 10 l5 0 v5 h-5 z', 'M10 10L15 10L15 15L10 15Z'],
    'after a close' => ['M10 10h5v5z l-5 0', 'M10 10L15 10L15 15ZM10 10L5 10'],
    'quadratic' => ['M0 0Q30 60 60 0', 'M0 0C20 40 40 40 60 0'],
    'smooth quadratic' => ['M0 0Q30 60 60 0T120 0', 'M0 0C20 40 40 40 60 0C80 -40 100 -40 120 0'],
    'smooth cubic' => ['M0 0C0 10 10 10 10 0s10-10 10 0', 'M0 0C0 10 10 10 10 0C10 -10 20 -10 20 0'],
    'smooth from a line' => ['M0 0L10 0S20 10 20 0', 'M0 0L10 0C10 0 20 10 20 0'],
    'a flat arc' => ['M0 0A0 5 0 0 1 10 0', 'M0 0L10 0'],
]);

it('draws an arc through the places it should', function () {
    // Half a circle around (10, 10).
    $half = VectorPath::parse('M0 10A10 10 0 0 1 20 10');

    expect($half->commands())->toBe('MCC')
        ->and($half->places(3)['x'])->toBe([0.0, 10.0, 20.0])
        ->and($half->places(3)['y'])->toBe([10.0, 0.0, 10.0]);

    foreach ([-90, 0, 90] as $i => $angle) {
        expect($half->places(3)['angle'][$i])->toEqualWithDelta($angle, 2);
    }

    // The long way round, and one too small for the gap grows.
    expect(VectorPath::parse('M0 10A10 10 0 1 1 10 20')->commands())->toBe('MCCC')
        ->and(VectorPath::parse('M0 0A1 1 0 0 1 20 0')->places(3)['y'][1])->toBe(-10.0);
});

it('says what is wrong with a path', function (string $path, string $message) {
    expect(fn () => VectorPath::parse($path))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['10 10', 'This is not SVG path data'],
    ['M10 10', 'draws nothing'],
    ['', 'draws nothing'],
]);

it('turns one path into another', function () {
    $open = SharedValue::make(0.5);
    $path = $open->interpolatePaths([0, 1], ['M0 0L10 0', 'M0 10L10 10L20 10']);

    // As many curves in each: the shorter one is cut in two.
    expect(array_map(fn (VectorPath $p) => $p->commands(), $path->paths()))->toBe(['MCC', 'MCC'])
        ->and($path->value()->numbers()[1])->toBe(5.0)
        ->and(array_slice($path->value()->numbers(), -2))->toBe([15.0, 5.0]);

    $open->setValue(1);
    expect((string) $path->value())->toBe((string) $path->paths()[1]);

    $props = propsOf('path', ['d' => $path]);
    expect($props['d_sv'])->toBe((string) $open)
        ->and($props['d_stops'])->toBe('0,1')
        ->and(explode('|', $props['d_paths']))->toHaveCount(2)
        ->and([$props['box_width'], $props['box_height']])->toBe([20.0, 10.0]);
});

it('says which paths cannot turn into each other', function (string $to, string $message) {
    expect(fn () => SharedValue::make()->interpolatePaths([0, 1], ['M0 0L10 0L10 10', $to]))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['M0 0L10 0L10 10Z', 'An open path cannot turn into a closed one'],
    ['M0 0L10 0M5 5L6 6', 'as many separate shapes'],
]);

it('goes along a path at one speed', function () {
    $progress = SharedValue::make(0.5);
    // 30 long: 10 to the right, then 20 down.
    $dot = $progress->along('M0 0H10V20');

    expect($dot->x->value())->toBe(10.0)
        ->and(round($dot->y->value(), 1))->toBe(5.0)
        ->and($dot->angle->value())->toBe(90.0);

    $progress->setValue(0);
    expect([$dot->x->value(), $dot->y->value(), $dot->angle->value()])->toBe([0.0, 0.0, 0.0]);
});

it('never turns the long way round on a path', function () {
    $angles = VectorPath::parse('M20 10A10 10 0 1 1 20 9.99')->places(100)['angle'];

    for ($i = 1; $i < 100; $i++) {
        expect(abs($angles[$i] - $angles[$i - 1]))->toBeLessThan(20);
    }
    expect(abs($angles[99] - $angles[0]))->toBeGreaterThan(340);
});

it('draws with values', function () {
    $drawn = SharedValue::make(0.25);
    $props = propsOf('path', [
        'd' => 'M0 0L24 24', 'view-box' => '0 0 24 24', 'stroke' => '#22d3ee', 'stroke-width' => $drawn->interpolate([0, 1], [0, 8]),
        'trim-end' => $drawn, 'fill' => $drawn->interpolateColors([0, 1], ['#000000', '#ffffff']), 'dash' => '4 2 1', 'cap' => 'butt',
    ]);

    expect($props)->toMatchArray([
        'd' => 'M0 0L24 24', 'stroke' => '#FF22D3EE', 'stroke_width' => 2.0, 'trim_end' => 0.25, 'trim_end_sv' => (string) $drawn,
        'fill_color' => '#FF404040', 'dash' => '4,2,1,4,2,1', 'cap' => 'butt',
    ]);
    expect($props['fill_color_sv'])->toContain('|color:');
});

it('is as big as its box, and keeps its proportions', function () {
    $layout = fn (array $attributes) => (new ReflectionMethod(NativeElementCollector::class, 'createElement'))->invoke(null, 'path', $attributes)->getLayout();

    expect($layout(['d' => 'M0 0L40 20']))->toMatchArray(['width' => 40.0, 'height' => 20.0])
        ->and($layout(['d' => 'M0 0L40 20', 'width' => 100]))->toMatchArray(['aspect_ratio' => 2.0])->not->toHaveKey('height')
        ->and($layout(['d' => 'M0 0L40 20', 'class' => 'w-full h-[130]']))->toMatchArray(['height' => 130.0])->not->toHaveKey('aspect_ratio')
        // A colour is no request to fill the parent.
        ->and($layout(['d' => 'M0 0L40 20', 'fill' => 'red-500']))->toMatchArray(['width' => 40.0]);
});

it('says what a path takes', function (array $attributes, string $message) {
    expect(fn () => Path::make('M0 0L1 1')->applyAttributes($attributes))->toThrow(InvalidArgumentException::class, $message);
})->with([
    [['view-box' => '0 0 24'], 'takes four numbers'],
    [['cap' => 'pointy'], '`cap` is one of: round, butt, square'],
    [['dash' => '0 0'], 'lengths of a stroke and a gap'],
    [['trim-end' => 'half'], '`trim-end` takes a number'],
    [['stroke' => 'glitter'], 'Unknown colour [glitter]'],
]);

// ── Colours ─────────────────────────────────────────

it('mixes through another space', function (string $space, string $from, string $to, string $middle) {
    $colour = SharedValue::make(0.5)->interpolateColors([0, 1], [$from, $to], $space);

    expect($colour->value())->toBe($middle);
})->with([
    'straight' => ['rgb', '#ff0000', '#00ff00', '#FF808000'],
    'round the wheel' => ['hsv', '#ff0000', '#00ff00', '#FFFFFF00'],
    'round the wheel, past the top' => ['hsv', '#ff0000', '#0000ff', '#FFFF00FF'],
    'from a grey' => ['hsv', '#808080', '#ff0000', '#FFC06060'],
    'evenly bright' => ['oklab', '#000000', '#ffffff', '#FF636363'],
    'from nothing' => ['oklab', 'transparent', '#0000ff', '#800000FF'],
]);

it('keeps the stops it was given', function () {
    $value = SharedValue::make();
    $colour = $value->interpolateColors([0, 1, 2], ['#ff0000', '#00ff00', '#0000ff'], 'hsv');

    foreach (['#FFFF0000', '#FF00FF00', '#FF0000FF'] as $at => $expected) {
        $value->setValue($at);
        expect($colour->value())->toBe($expected);
    }
    expect((string) SharedColor::through('rgb', $value, [0.0, 1.0], [0, 1]))->toBe($value.'|color:0,1:00000000,00000001');
});

it('names the spaces it knows', function () {
    SharedValue::make()->interpolateColors([0, 1], ['#000000', '#ffffff'], 'cmyk');
})->throws(InvalidArgumentException::class, "'rgb', 'oklab' or 'hsv'");

// ── What follows a value ────────────────────────────

it('binds the rest of what an element is drawn with', function (string $attribute, string $wire) {
    $value = SharedValue::make(6);

    expect(propsOf('column', [$attribute => $value]))->toHaveKey($wire.'_sv', (string) $value);
})->with([
    ['skew-x', 'skew-x'], ['skew-y', 'skew-y'], ['elevation', 'elevation'], ['blur', 'blur'], ['glow-radius', 'glow_radius'],
    ['glow-opacity', 'glow_opacity'], ['border-width', 'border-width'], ['border-radius', 'border-radius'], ['padding-left', 'padding-left'],
    ['margin-top', 'margin-top'], ['gap', 'gap'], ['font-size', 'font_size'], ['letter-spacing', 'letter_spacing'],
    ['border-radius-top-left', 'radius_tl'],
]);

it('gives one padding to the sides that have none', function () {
    $value = SharedValue::make(6);
    $props = propsOf('column', ['padding' => $value, 'class' => 'pt-4']);

    expect($props)->toHaveKeys(['padding-right_sv', 'padding-bottom_sv', 'padding-left_sv'])
        ->not->toHaveKeys(['padding-top_sv', 'padding_sv']);
});

it('gives one radius to the corners that have none', function () {
    $value = SharedValue::make(6);
    $props = propsOf('column', ['border-radius' => $value, 'class' => 'rounded-br-none']);

    expect($props)->toHaveKeys(['radius_tl_sv', 'radius_tr_sv', 'radius_bl_sv'])->not->toHaveKeys(['radius_br_sv', 'border-radius_sv'])
        ->toMatchArray(['radius_tl' => 6.0, 'radius_br' => 0.0]);
});

it('moves the colours of a gradient', function () {
    $to = SharedValue::make(1)->interpolateColors([0, 1], ['#000000', '#102030']);
    $props = propsOf('column', ['class' => 'bg-gradient-to-b from-red-500 to-green-500', 'gradient-to' => $to]);

    expect($props['gradient_to_sv'])->toBe((string) $to)
        ->and($props['gradient_stops'])->toEndWith(',#FF102030')
        ->and(propsOf('column', ['class' => 'bg-gradient-to-b from-red-500 to-green-500', 'gradient-from' => '#102030'])['gradient_stops'])->toStartWith('#FF102030,');
});

it('takes the size and place of an element', function () {
    $height = SharedValue::make();

    expect(propsOf('column', ['measure-height' => $height]))->toMatchArray(['measure_height' => $height->id])
        ->and(fn () => propsOf('column', ['measure-height' => $height->add(1)]))->toThrow(LogicException::class, '`measure-height`');
});

it('says how a layout moves', function () {
    expect(NativeElementCollector::buildLayoutAnimationProps(['animate-layout' => true]))->toBe(['animate_layout' => true])
        ->and(NativeElementCollector::buildLayoutAnimationProps(['animate-layout' => true, 'layout-duration' => 500, 'layout-delay' => 50]))
        ->toBe(['animate_layout' => true, 'layout_duration' => 500.0, 'layout_easing' => '{"curve":[0.42,0,0.58,1]}', 'layout_delay' => 50.0])
        ->and(NativeElementCollector::buildLayoutAnimationProps(['layout-duration' => 500]))->toBe([]);
});

// ── What the device drives ──────────────────────────

it('has an id for each axis of each sensor', function () {
    $ids = [];
    foreach ((new ReflectionClassConstant(SharedValue::class, 'SENSORS'))->getValue() as $sensor => $axes) {
        foreach ($axes as $axis) {
            $ids[] = SharedValue::sensor($sensor, $axis)->id;
        }
    }

    expect($ids)->toBe(range(-10, -24))
        ->and(SharedValue::clock()->id)->toBe(-4)
        ->and(SharedValue::sensor('gravity', 'x'))->toBe(SharedValue::sensor('gravity', 'x'));
});

it('names the sensors it knows', function (string $sensor, string $axis, string $message) {
    expect(fn () => SharedValue::sensor($sensor, $axis))->toThrow(InvalidArgumentException::class, $message);
})->with([['barometer', 'x', 'accelerometer, gyroscope'], ['rotation', 'x', 'yaw, pitch, roll']]);

it('cannot set the clock', function () {
    SharedValue::clock()->setValue(0);
})->throws(LogicException::class);

it('springs in the time it is given', function (string $easing, bool $overshoots) {
    $table = Motion::timing(1, easing: $easing)->toArray()['steps'][0]['table'];

    expect($table[0])->toBe(0.0)->and($table[120])->toBe(1.0)->and($table[119])->toEqualWithDelta(1.0, 0.002)
        ->and(max($table) > 1.02)->toBe($overshoots);
})->with([['spring', true], ['spring(0.6)', true], ['spring(0)', false]]);
