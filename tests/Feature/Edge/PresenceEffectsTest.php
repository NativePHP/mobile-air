<?php

use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\Presence;
use Native\Mobile\Edge\SharedValue;

/** `enter`, `exit` and `stagger`: what each element tells native about coming and going. */
it('says how an element comes and goes', function () {
    expect(NativeElementCollector::buildPresenceProps([
        'enter' => 'fade-up',
        'exit' => 'slide-left',
        'enter-duration' => '400',
        'enter-delay' => 100,
        'exit-duration' => 150,
    ]))->toBe([
        'enter' => 'opacity,translate-y;0,0,24;1,1,0',
        'enter_duration' => 400.0,
        'enter_easing' => '{"curve":[0.22,1,0.36,1]}',
        'exit' => 'shift-x;0,0;1,-1',
        'exit_duration' => 150.0,
        'exit_easing' => '{"curve":[0.42,0,1,1]}',
        'enter_delay' => 100.0,
    ]);
});

it('goes on the way it came in', function (string $effect, string $enter, string $exit) {
    $props = NativeElementCollector::buildPresenceProps(['enter' => $effect, 'exit' => $effect]);

    expect([$props['enter'], $props['exit']])->toBe([$enter, $exit]);
})->with([
    ['fade-left', 'opacity,translate-x;0,0,24;1,1,0', 'opacity,translate-x;0,1,0;1,0,-24'],
    ['flip-x', 'opacity,rotate-x;0,0,90;1,1,0', 'opacity,rotate-x;0,1,0;1,0,90'],
    ['roll-left', 'shift-x,rotate;0,1.2,180;1,0,0', 'shift-x,rotate;0,0,0;1,-1.2,-180'],
    ['light-speed-left', 'opacity,shift-x,skew-x;0,0,1,40;0.6,1,0,-14;0.8,1,0,6;1,1,0,0', 'opacity,shift-x,skew-x;0,1,0,0;1,0,-1,-40'],
]);

it('takes a look of your own', function () {
    $props = NativeElementCollector::buildPresenceProps([
        'enter' => ['opacity' => 0, 'translate-y' => '50%', 'rotate' => -8],
        'enter-easing' => 'linear',
        'exit' => ['scale' => 0],
    ]);

    expect($props)->toMatchArray([
        'enter' => 'opacity,shift-y,rotate;0,0,0.5,-8;1,1,0,0',
        'enter_easing' => '{"curve":[0,0,1,1]}',
        'exit' => 'scale;0,1;1,0',
    ]);
});

it('fills in what a look along the way leaves out', function () {
    $props = NativeElementCollector::buildPresenceProps([
        'enter' => [0 => ['scale' => 0, 'opacity' => 0], 50 => ['scale' => 1.2], 80 => ['scale' => 0.9, 'opacity' => 1]],
    ]);

    expect($props['enter'])->toBe('scale,opacity;0,0,0;0.5,1.2,0.625;0.8,0.9,1;1,1,1');
});

it('says what a look can hold', function (array $look, string $message) {
    expect(fn () => NativeElementCollector::buildPresenceProps(['enter' => $look]))->toThrow(InvalidArgumentException::class, $message);
})->with([
    [['blur' => 4], "`enter` can't use [blur]. A look has: opacity, translate-x"],
    [['scale' => 'big'], 'The `scale` of `enter` must be a number.'],
    [[0 => 'fade'], 'go by the percentage'],
    [[120 => ['scale' => 1]], 'go by the percentage'],
]);

it('leaves what a screen opens with where it is', function () {
    expect(NativeElementCollector::buildPresenceProps(['skip-enter' => true]))->toBe(['skip_enter' => true])
        ->and(NativeElementCollector::buildPresenceProps(['skip-enter' => 'false']))->toBe([]);
});

it('resolves every effect both ways', function () {
    foreach (Presence::effects() as $effect) {
        $props = NativeElementCollector::buildPresenceProps(['enter' => $effect, 'exit' => $effect]);

        expect($props['enter'])->toMatch('/^[a-z,-]+;0,[\d.,;-]+$/')->and($props['exit'])->not->toBe($props['enter']);
    }
});

it('says nothing for an element without them', function (array $attributes) {
    expect(NativeElementCollector::buildPresenceProps($attributes))->toBe([]);
})->with([
    'no attributes' => [[]],
    'none' => [['enter' => 'none', 'exit' => 'none']],
    'null, from a condition' => [['enter' => null, 'exit' => null]],
    'false, from a condition' => [['enter' => false, 'exit' => false]],
]);

it('staggers the children of a container', function () {
    expect(NativeElementCollector::buildPresenceProps(['stagger' => 60]))->toBe(['stagger' => 60.0]);
});

it('never sends a negative time', function () {
    expect(NativeElementCollector::buildPresenceProps(['enter' => 'fade', 'enter-delay' => -50])['enter_delay'])->toBe(0.0);
});

it('names the effects when it gets one it does not know', function (mixed $effect) {
    NativeElementCollector::buildPresenceProps(['exit' => $effect]);
})->with(['wobble', true, 3])->throws(InvalidArgumentException::class, 'Use one of: fade, fade-up');

it('knows the same looks as native', function (string $file) {
    $source = file_get_contents(dirname(__DIR__, 3).'/resources/'.$file);

    foreach (array_keys((new ReflectionClassConstant(Presence::class, 'LOOKS'))->getValue()) as $look) {
        expect($source)->toContain("\"{$look}\"");
    }
})->with([
    'xcode/NativePHP/NativeRender/NodePresence.swift',
    'androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/NodePresence.kt',
]);

it('leaves an effect it does not know to an element of a plugin or the app', function () {
    $element = new class extends Element
    {
        protected string $type = 'curtain';
    };

    expect(NativeElementCollector::buildPresenceProps(['enter' => 'wipe', 'exit' => 'fade'], $element))->toHaveKey('exit')->not->toHaveKey('enter');
});

// ── What transforms go around, and colours ──────────

it('scales and turns around a side or a corner', function (string|array $origin, array $expected) {
    $props = NativeElementCollector::buildAnimationProps(['transform-origin' => $origin]);

    expect([$props['origin-x'], $props['origin-y']])->toBe($expected);
})->with([
    ['top-left', [0.0, 0.0]],
    ['bottom right', [1.0, 1.0]],
    ['left', [0.0, 0.5]],
    ['center', [0.5, 0.5]],
    [[0.25, 1], [0.25, 1.0]],
]);

it('says what a transform origin can be', function (mixed $origin) {
    NativeElementCollector::buildAnimationProps(['transform-origin' => $origin]);
})->with(['middle', [[1]], true])->throws(InvalidArgumentException::class, 'takes a side or a corner');

it('refuses a colour for a transform', function () {
    $colour = SharedValue::make()->interpolateColors([0, 1], ['#000000', '#ffffff']);

    NativeElementCollector::buildAnimationProps(['rotate' => $colour]);
})->throws(InvalidArgumentException::class, 'takes a number, not a colour');
