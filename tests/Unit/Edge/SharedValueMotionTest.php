<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\GestureArea;
use Native\Mobile\Edge\Motion;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Testing\FakeBridge;

/** The params of the last SharedValue.Animate call. */
function lastMotion(FakeBridge $bridge): array
{
    $calls = array_filter($bridge->calls, fn (array $call) => $call['method'] === 'SharedValue.Animate');

    return end($calls)['params'];
}

// ── Starting a motion ───────────────────────────────

it('sends a timing to native and keeps where it ends', function () {
    $bridge = FakeBridge::enable();
    $x = SharedValue::make(20);

    $x->timing(to: 200, ms: 400, easing: 'ease-out');

    expect(lastMotion($bridge))->toBe([
        'id' => $x->id,
        'initial' => 20.0,
        'steps' => [['kind' => 'timing', 'to' => 200.0, 'ms' => 400, 'curve' => [0.0, 0.0, 0.58, 1.0]]],
        'times' => 1,
        'reverse' => false,
        'wait' => 0,
    ])->and($x->value())->toBe(200.0);
});

it('sends a spring, with a velocity only when one is given', function () {
    $bridge = FakeBridge::enable();
    $x = SharedValue::make();

    $x->spring(to: 200, stiffness: 300, damping: 15);
    expect(lastMotion($bridge)['steps'])->toBe([
        ['kind' => 'spring', 'to' => 200.0, 'stiffness' => 300.0, 'damping' => 15.0, 'mass' => 1.0],
    ]);

    $x->spring(to: 0, velocity: 900);
    expect(lastMotion($bridge)['steps'][0]['velocity'])->toBe(900.0);
});

it('starts from another value when told to', function () {
    $bridge = FakeBridge::enable();

    SharedValue::make()->spring(to: 0, from: -40);

    expect(lastMotion($bridge)['from'])->toBe(-40.0);
});

it('plays a sequence in order, delays included', function () {
    $bridge = FakeBridge::enable();
    $x = SharedValue::make();

    $x->sequence(Motion::timing(-10, ms: 50), Motion::timing(10, ms: 50)->delay(100), Motion::spring(0));

    expect(array_column(lastMotion($bridge)['steps'], 'kind'))->toBe(['timing', 'wait', 'timing', 'spring'])
        ->and($x->value())->toBe(0.0);
});

it('refuses to animate a value derived from another', function () {
    $bridge = FakeBridge::enable();

    expect(fn () => SharedValue::make()->multiply(2)->spring(10))->toThrow(LogicException::class);
    $bridge->assertNotCalled('SharedValue.Animate');
});

// ── Repeats and where they end ──────────────────────

it('repeats forever as 0 times', function () {
    $motion = Motion::timing(1.1, ms: 600)->repeat(reverse: true);

    expect($motion->toArray())->toMatchArray(['times' => 0, 'reverse' => true]);
});

it('waits once after repeat() and every round before it', function () {
    $once = Motion::timing(1)->repeat(3)->delay(200)->toArray();
    $everyRound = Motion::timing(1)->delay(200)->repeat(3)->toArray();

    expect($once['wait'])->toBe(200)
        ->and($once['steps'])->toHaveCount(1)
        ->and($everyRound['wait'])->toBe(0)
        ->and($everyRound['steps'][0])->toBe(['kind' => 'wait', 'ms' => 200]);
});

it('knows where a motion ends', function (Motion $motion, float $end) {
    expect($motion->endsAt(5))->toBe($end);
})->with([
    'once' => fn () => [Motion::timing(9), 9.0],
    'restarting' => fn () => [Motion::timing(9)->repeat(2), 9.0],
    'there and back' => fn () => [Motion::timing(9)->repeat(2, reverse: true), 5.0],
    'there, back and there' => fn () => [Motion::timing(9)->repeat(3, reverse: true), 9.0],
]);

it('leaves the original motion alone', function () {
    $motion = Motion::timing(1);
    $motion->delay(100)->repeat();

    expect($motion->toArray())->toMatchArray(['times' => 1, 'wait' => 0])
        ->and($motion->toArray()['steps'])->toHaveCount(1);
});

// ── Bad input ───────────────────────────────────────

it('rejects motions native could not play', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'unknown easing' => [fn () => Motion::timing(1, easing: 'bouncy')],
    'three bezier numbers' => [fn () => Motion::timing(1, easing: [0, 0, 1])],
    'bezier running back in time' => [fn () => Motion::timing(1, easing: [-0.5, 0, 1, 1])],
    'negative duration' => [fn () => Motion::timing(1, ms: -1)],
    'infinite target' => [fn () => Motion::timing(INF)],
    'no damping' => [fn () => Motion::spring(1, damping: 0)],
    'empty sequence' => [fn () => Motion::sequence()],
    'repeat inside a sequence' => [fn () => Motion::sequence(Motion::timing(1)->repeat())],
    'instant repeat' => [fn () => Motion::timing(1, ms: 0)->repeat()],
    'too many steps' => [fn () => Motion::sequence(...array_fill(0, 65, Motion::timing(1)))],
]);

it('takes a cubic-bezier easing', function () {
    expect(Motion::timing(1, easing: [0.2, 1.4, 0.4, 1])->toArray()['steps'][0]['curve'])->toBe([0.2, 1.4, 0.4, 1.0]);
});

// ── setValue() and stop() ───────────────────────────

it('reaches native through setValue() only once the value was animated', function () {
    $bridge = FakeBridge::enable();
    $x = SharedValue::make();

    $x->setValue(50);
    $bridge->assertNotCalled('SharedValue.Animate');

    $x->spring(100);
    $x->setValue(0);

    expect(lastMotion($bridge))->toMatchArray(['from' => 0.0])
        ->and(lastMotion($bridge)['steps'][0])->toMatchArray(['to' => 0.0, 'ms' => 0])
        ->and($x->value())->toBe(0.0);
});

it('stops a motion', function () {
    $bridge = FakeBridge::enable();
    $x = SharedValue::make();

    $x->stop();
    $bridge->assertNotCalled('SharedValue.Stop');

    $x->spring(100)->stop();
    $bridge->assertCalled('SharedValue.Stop', fn (array $params) => $params['id'] === $x->id);
});

// ── What is published with the elements ─────────────

it('does not publish a motion to a gesture area as a write', function () {
    FakeBridge::enable();
    $x = SharedValue::make(5);
    $initial = function () use ($x) {
        $area = GestureArea::make();
        $area->applyAttributes(['pan-x' => $x]);

        return $area->getResolvedProps(new CallbackRegistry)['pan-x-initial'];
    };

    $x->spring(200);
    expect($initial())->toBe(5.0);

    $x->setValue(80);
    expect($initial())->toBe(80.0);
});

it('publishes the snapshot of a bound opacity', function () {
    $fade = SharedValue::make(0);

    $props = NativeElementCollector::buildAnimationProps(['opacity' => $fade]);

    expect($props)->toBe(['opacity' => 0.0, 'opacity_sv' => '__sv:'.$fade->id]);
});

// ── interpolate() ───────────────────────────────────

it('interpolates through any number of stops', function (float $at, float $expected) {
    $value = SharedValue::make($at)->interpolate([0, 100, 200], [0, 1, 0.5]);

    expect($value->value())->toBe($expected);
})->with([[-10, 0.0], [50, 0.5], [100, 1.0], [150, 0.75], [300, 0.5]]);

it('takes input stops that run down', function () {
    $value = SharedValue::make(-50)->interpolate([0, -200], [1, 0]);

    expect($value->value())->toBe(0.75)
        ->and((string) $value)->toBe('__sv:'.$value->id.'|interp:-200,0:0,1');
});

it('rejects stops that cannot be interpolated', function (array $input, array $output) {
    expect(fn () => SharedValue::make()->interpolate($input, $output))->toThrow(InvalidArgumentException::class);
})->with([
    'one stop' => [[0], [1]],
    'uneven' => [[0, 1, 2], [0, 1]],
    'back and forth' => [[0, 100, 50], [0, 1, 2]],
]);

it('registers the bridge functions on both platforms', function (string $function) {
    $root = dirname(__DIR__, 3).'/resources/';

    expect(file_get_contents($root.'xcode/NativePHP/Bridge/BridgeFunctionRegistration.swift'))
        ->toContain('registry.register("'.$function.'"')
        ->and(file_get_contents($root.'androidstudio/app/src/main/java/com/nativephp/mobile/bridge/BridgeFunctionRegistration.kt'))
        ->toContain('registry.register("'.$function.'"');
})->with(['SharedValue.Animate', 'SharedValue.Stop']);
