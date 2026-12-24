<?php

use Illuminate\View\ViewException;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\NativeTagPrecompiler;
use Native\Mobile\Edge\SharedValue;

/**
 * Every prop that takes a shared value goes to native twice: as the number
 * or colour it has now, where a plain one would be, and as the reference to
 * follow in `{prop}_sv`.
 */
beforeEach(function () {
    $this->views = sys_get_temp_dir().'/shared-value-props-'.getmypid();
    @mkdir($this->views);
    app('view')->addLocation($this->views);

    NativeElementCollector::reset();
    NativeTagPrecompiler::setActive(true);
});

afterEach(function () {
    NativeTagPrecompiler::setActive(false);
    NativeElementCollector::reset();
    array_map(unlink(...), glob($this->views.'/*.blade.php') ?: []);
    rmdir($this->views);
});

/** @return array<string, mixed> the published tree of the only root */
function boundTree(string $template, array $data): array
{
    $name = 'bound-'.md5($template);
    file_put_contents(test()->views."/{$name}.blade.php", $template);
    view($name, $data)->render();

    return NativeElementCollector::collect()->toArray(new CallbackRegistry);
}

it('binds the size of an element', function () {
    $size = SharedValue::make(120);
    $tree = boundTree('<native:column :width="$size" :height="$size->multiply(2)" />', compact('size'));

    expect($tree['layout']['width'])->toBe(120.0)
        ->and($tree['layout']['height'])->toBe(240.0)
        ->and($tree['props']['width_sv'])->toBe("__sv:{$size->id}")
        ->and($tree['props']['height_sv'])->toBe("__sv:{$size->id}|mul:2");
});

it('never sends a size of 0, which would mean no size', function () {
    $size = SharedValue::make(0);
    $tree = boundTree('<native:column :width="$size" />', compact('size'));

    expect($tree['layout']['width'])->toBe(0.01);
});

it('binds colours and corners', function () {
    $x = SharedValue::make(0);
    $color = $x->interpolateColors([0, 1], ['red-500', 'blue-500']);
    $tree = boundTree('<native:column :bg="$color" :border-color="$color" border-width="2" :border-radius="$x->add(8)" />', compact('x', 'color'));

    expect($tree['style'])->toMatchArray(['bg_color' => $color->value(), 'border_color' => $color->value(), 'border_radius' => 8.0])
        ->and($tree['props'])->toMatchArray([
            'bg_sv' => (string) $color,
            'border-color_sv' => (string) $color,
            'border-radius_sv' => "__sv:{$x->id}|add:8",
        ]);
});

it('binds functions written in the attributes, on one line too', function () {
    $x = SharedValue::make(30);
    $tree = boundTree(<<<'BLADE'
        <native:column :translate-x="$x->map(fn ($v) => $v > 20 ? $v * 2 : 0)" :translate-y="$x->map(fn ($v) => $v < 20 ? 1 : $v * 3)"
            :scale="Native\Mobile\Edge\SharedValue::derive(fn () => $x->value() / 60)" />
        BLADE, compact('x'));

    expect($tree['props'])->toMatchArray([
        'translate-x' => 60.0,
        'translate-x_sv' => "__sv:{$x->id}|let:0|gt:20|get:0|mul:2|number:0|if|finite",
        'translate-y' => 90.0,
        'scale' => 0.5,
        'scale_sv' => "__sv:{$x->id}|div:60|finite",
    ]);
});

it('binds the colour of a text', function () {
    $x = SharedValue::make(0);
    $color = $x->interpolateColors([0, 1], ['black', 'white']);
    $tree = boundTree('<native:text :color="$color">Hi</native:text>', compact('color'));

    expect($tree['props'])->toMatchArray(['color' => '#FF000000', 'color_sv' => (string) $color, 'text' => 'Hi']);
});

it('binds a bound colour over one from a class', function () {
    $color = SharedValue::make(1)->interpolateColors([0, 1], ['black', 'white']);
    $tree = boundTree('<native:column class="bg-red-500" :bg="$color" />', compact('color'));

    expect($tree['style']['bg_color'])->toBe('#FFFFFFFF')
        ->and($tree['props']['bg_sv'])->toBe((string) $color);
});

it('scales one axis and turns in depth', function () {
    $x = SharedValue::make(30);
    $tree = boundTree('<native:column :scale-x="$x" scale-y="0.5" :rotate-x="$x" rotate-y="45" />', compact('x'));

    expect($tree['props'])->toMatchArray([
        'scale-x' => 30.0, 'scale-x_sv' => "__sv:{$x->id}", 'scale-y' => 0.5,
        'rotate-x' => 30.0, 'rotate-x_sv' => "__sv:{$x->id}", 'rotate-y' => 45.0,
    ]);
});

it('keeps bookkeeping out of what it publishes', function () {
    $x = SharedValue::make(30);

    expect(json_encode(boundTree('<native:column :width="$x"><native:text :color="$c">a</native:text></native:column>', [
        'x' => $x, 'c' => $x->interpolateColors([0, 1], ['black', 'white']),
    ])))->not->toContain('_bound');
});

it('hands a scrolling element the values it drives', function () {
    [$x, $y] = [SharedValue::make(), SharedValue::make()];
    $tree = boundTree('<native:scroll-view :scroll-x="$x" :scroll-y="$y" />', compact('x', 'y'));

    expect($tree['props'])->toMatchArray(['scroll_x' => $x->id, 'scroll_y' => $y->id]);
});

it('only lets scrolling drive a value of its own', function (SharedValue $value) {
    expect(fn () => boundTree('<native:scroll-view :scroll-y="$value" />', ['value' => $value]))
        ->toThrow(ViewException::class, '`scroll-y`');
})->with([
    'a formula' => fn () => SharedValue::make()->add(1),
    'the keyboard' => fn () => SharedValue::keyboard(),
]);

it('says what to do about a number for a colour, or the other way around', function (string $template, string $message) {
    $x = SharedValue::make();

    expect(fn () => boundTree($template, ['x' => $x, 'color' => $x->interpolateColors([0, 1], ['black', 'white'])]))
        ->toThrow(ViewException::class, $message);
})->with([
    ['<native:column :bg="$x" />', 'interpolateColors()'],
    ['<native:column :width="$color" />', 'takes a number'],
]);
