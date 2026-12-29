<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\NativeElementCollector;

beforeEach(fn () => NativeElementCollector::reset());
afterEach(fn () => NativeElementCollector::reset());

// An overflow class is a number in the layout: 1 cuts off what hangs
// over the edges, 0 lets it show. A scroll view is sent with a 2,
// whatever overflow class it is given, so it can still scroll.

function collectOverflow(string $type, string $class): array
{
    NativeElementCollector::reset();
    NativeElementCollector::open($type, ['class' => $class]);
    NativeElementCollector::close();

    return NativeElementCollector::collect()->toArray(new CallbackRegistry);
}

it('sends overflow-hidden as an overflow of 1, and overflow-visible as 0', function (string $class, int $overflow) {
    expect(collectOverflow('column', $class)['layout']['overflow'] ?? null)->toBe($overflow);
})->with([
    'overflow-hidden' => ['overflow-hidden', 1],
    'overflow-visible' => ['overflow-visible', 0],
    'the last one wins' => ['overflow-hidden overflow-visible', 0],
]);

it('sends no overflow for a node whose classes name none', function () {
    expect(collectOverflow('column', 'rounded-xl p-4')['layout'])->not->toHaveKey('overflow');
});

it('gives an element built in PHP its overflow', function () {
    $tree = Column::make()->class('rounded-xl overflow-hidden')->toArray(new CallbackRegistry);

    expect($tree['layout']['overflow'])->toBe(1);
});

it('streams overflow-hidden as it sends it otherwise', function (string $type) {
    $layouts = array_column(streamClassNodes($type, 'overflow-hidden'), 'layout');

    expect(array_column($layouts, 'overflow'))->toBe([1, 1]);
})->with(['column', 'row', 'stack', 'pressable']);

it('keeps a scroll view at 2, whatever its classes say', function (string $class) {
    // The second node streamed is the one opened with children; a
    // scroll view streamed as a leaf has never been given a 2.
    $opened = streamClassNodes('scroll_view', $class)[1]['layout'];

    expect(collectOverflow('scroll_view', $class)['layout']['overflow'])->toBe(2)
        ->and($opened['overflow'])->toBe(2);
})->with(['p-4', 'overflow-hidden']);

it('hides overflow at a breakpoint, and shows it again there', function (string $class, ?int $base, int $wide) {
    $tree = collectOverflow('column', $class);
    $variants = array_column(json_decode($tree['props']['_variants'], true), null, 'min');

    expect($tree['layout']['overflow'] ?? null)->toBe($base)
        ->and($variants[768]['layout']['overflow'])->toBe($wide);
})->with([
    'hidden from md' => ['md:overflow-hidden', null, 1],
    'visible from md' => ['overflow-hidden md:overflow-visible', 1, 0],
]);
