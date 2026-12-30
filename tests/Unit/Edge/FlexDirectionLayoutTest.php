<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\NativeElementCollector;

beforeEach(fn () => NativeElementCollector::reset());
afterEach(fn () => NativeElementCollector::reset());

// flex-row / flex-col parse to a flexDirection attribute; the collector
// must forward it into the layout wire format or the utility silently
// does nothing on device.

it('forwards flex-row into the layout array', function () {
    NativeElementCollector::open('column', ['class' => 'flex-row']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['layout']['flex_direction'] ?? null)->toBe(1);
});

it('forwards flex-col into the layout array', function () {
    NativeElementCollector::open('row', ['class' => 'flex-col']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['layout']['flex_direction'] ?? null)->toBe(0);
});

// A reversed line keeps its flex_direction and adds flex_reverse to the
// props, so a renderer that has not learned it draws the plain line.

function collectDirection(string $class): array
{
    NativeElementCollector::reset();
    NativeElementCollector::open('column', ['class' => $class]);
    NativeElementCollector::close();

    return NativeElementCollector::collect()->toArray(new CallbackRegistry);
}

it('sends a reversed line as its direction and flex_reverse', function (string $class, int $direction) {
    $tree = collectDirection($class);

    expect($tree['layout']['flex_direction'])->toBe($direction)
        ->and($tree['props']['flex_reverse'])->toBeTrue();
})->with([
    'flex-row-reverse' => ['flex-row-reverse', 1],
    'flex-col-reverse' => ['flex-col-reverse', 0],
]);

it('sends a plain line as before, with no flex_reverse', function (string $class) {
    expect(collectDirection($class))->not->toHaveKey('props');
})->with(['flex-row', 'flex-col', 'flex-col-reverse flex-row']);

it('gives an element built in PHP its flex_reverse', function () {
    $tree = Column::make()->class('flex-row-reverse')->toArray(new CallbackRegistry);

    expect($tree['layout']['flex_direction'])->toBe(1)
        ->and($tree['props']['flex_reverse'])->toBeTrue();
});

it('streams a reversed line as it sends it otherwise', function (string $type) {
    $nodes = streamClassNodes($type, 'flex-row-reverse');

    expect(array_column($nodes, 'props'))->toBe([['flex_reverse' => true], ['flex_reverse' => true]])
        ->and(array_column(array_column($nodes, 'layout'), 'flex_direction'))->toBe([1, 1]);
})->with(['column', 'row', 'pressable']);

it('streams a plain line with no flex_reverse', function () {
    expect(array_column(streamClassNodes('column', 'flex-row'), 'props'))->toBe([[], []]);
});

it('reverses a line at a breakpoint, and undoes a reversed base there', function (string $class, bool $base, bool $wide) {
    $tree = collectDirection($class);
    $variants = array_column(json_decode($tree['props']['_variants'], true), null, 'min');

    expect($tree['props']['flex_reverse'] ?? false)->toBe($base)
        ->and($variants[768]['props']['flex_reverse'])->toBe($wide);
})->with([
    'reversed from md' => ['flex-col md:flex-row-reverse', false, true],
    'plain from md' => ['flex-col-reverse md:flex-row', true, false],
    'column again from md' => ['flex-col-reverse md:flex-col', true, false],
]);

it('sends no flex_reverse from a breakpoint that leaves the direction alone', function () {
    $variants = json_decode(collectDirection('flex-row-reverse md:p-4')['props']['_variants'], true);

    expect($variants)->toEqual([['min' => 768.0, 'layout' => ['padding' => 16.0]]]);
});
