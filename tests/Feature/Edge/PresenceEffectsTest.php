<?php

use Native\Mobile\Edge\NativeElementCollector;

/** `enter`, `exit` and `stagger`: what each element tells native about coming and going. */
it('says how an element comes and goes', function () {
    expect(NativeElementCollector::buildPresenceProps([
        'enter' => 'fade-up',
        'exit' => 'slide-left',
        'enter-duration' => '400',
        'enter-delay' => 100,
        'exit-duration' => 150,
    ]))->toBe([
        'enter' => 'fade-up',
        'exit' => 'slide-left',
        'enter_duration' => 400.0,
        'enter_delay' => 100.0,
        'exit_duration' => 150.0,
    ]);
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

it('knows the same effects as native', function (string $file) {
    $source = file_get_contents(dirname(__DIR__, 3).'/resources/'.$file);
    $effects = (new ReflectionClassConstant(NativeElementCollector::class, 'PRESENCE_EFFECTS'))->getValue();

    foreach (array_diff($effects, ['fade', 'zoom', 'bounce']) as $effect) {
        expect($source)->toContain("\"{$effect}\"");
    }
})->with([
    'xcode/NativePHP/NativeRender/NodePresence.swift',
    'androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/NodePresence.kt',
]);
