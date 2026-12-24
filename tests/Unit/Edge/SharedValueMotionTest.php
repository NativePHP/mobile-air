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

// ── Easings and decay ───────────────────────────────

function easingTable(string|Closure $easing): array
{
    return Motion::timing(1, easing: $easing)->toArray()['steps'][0];
}

it('sends other easings as a table of the curve', function (string $easing) {
    $step = easingTable($easing);

    expect($step)->not->toHaveKey('curve')
        ->and($step['table'])->toHaveCount(121)
        ->and($step['table'][0])->toEqualWithDelta(0, 0.001)
        ->and($step['table'][120])->toEqualWithDelta(1, 0.001)
        ->and($step['hold'])->toBeFalse();
})->with(['ease-in-bounce', 'ease-out-bounce', 'ease-in-out-bounce', 'ease-in-elastic', 'ease-out-elastic', 'ease-in-out-elastic']);

it('goes past the end with back and elastic, but not with bounce', function () {
    expect(max(easingTable('ease-out-elastic')['table']))->toBeGreaterThan(1.1)
        ->and(max(easingTable('ease-out-bounce')['table']))->toBeLessThanOrEqual(1.0)
        ->and(easingTable('ease-out-back')['curve'])->toBe([0.34, 1.56, 0.64, 1.0]);
});

it('takes a closure as an easing, and calls it only here', function () {
    $calls = 0;
    $step = easingTable(function (float $t) use (&$calls) {
        $calls++;

        return $t ** 2;
    });

    expect($step['table'][60])->toBe(0.25)->and($calls)->toBe(121);
});

it('jumps with steps()', function () {
    expect(easingTable('steps(4)'))->toMatchArray(['table' => [0.0, 0.25, 0.5, 0.75], 'hold' => true]);
});

it('sends a decay and knows where it ends', function () {
    $bridge = FakeBridge::enable();
    $x = SharedValue::make(100);

    $x->decay(velocity: 1000, max: 400);

    expect(lastMotion($bridge)['steps'])->toBe([
        ['kind' => 'decay', 'deceleration' => 0.998, 'velocity' => 1000.0, 'max' => 400.0],
    ])->and($x->value())->toBe(400.0)
        ->and(Motion::decay(1000)->endsAt(0))->toEqualWithDelta(499.4998, 0.001)
        ->and(Motion::decay()->endsAt(30))->toBe(30.0);
});

it('rejects easings and decays native could not play', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'unknown direction' => [fn () => Motion::timing(1, easing: 'bounce')],
    'no steps' => [fn () => Motion::timing(1, easing: 'steps(0)')],
    'too many steps' => [fn () => Motion::timing(1, easing: 'steps(501)')],
    'closure without a number' => [fn () => Motion::timing(1, easing: fn () => 'half')],
    'closure off to infinity' => [fn () => Motion::timing(1, easing: fn (float $t) => log($t))],
    'speeding up' => [fn () => Motion::decay(100, deceleration: 1)],
    'limits swapped' => [fn () => Motion::decay(100, min: 5, max: 1)],
    'decay played back' => [fn () => Motion::decay(100)->repeat(2, reverse: true)],
]);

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
})->with(['SharedValue.Animate', 'SharedValue.Stop', 'SharedValue.Watch', 'SharedValue.Heard', 'SharedValue.Unwatch']);

// ── Sides left open, and lines that go on ───────────

it('leaves a side of clamp() open with INF', function () {
    $x = SharedValue::make(500);

    expect((string) $x->clamp(0, INF))->toBe("__sv:{$x->id}|max:0")
        ->and((string) $x->clamp(-INF, 100))->toBe("__sv:{$x->id}|min:100")
        ->and($x->clamp(-INF, INF)->value())->toBe(500.0)
        ->and($x->clamp(0, INF)->value())->toBe(500.0);
});

it('says what is wrong with a number that is not finite', function (Closure $make) {
    expect(fn () => $make(SharedValue::make()))->toThrow(InvalidArgumentException::class);
})->with([
    'a bound' => [fn (SharedValue $x) => $x->clamp(NAN, 1)],
    'a factor' => [fn (SharedValue $x) => $x->multiply(INF)],
    'a stop' => [fn (SharedValue $x) => $x->interpolate([0, INF], [0, 1])],
]);

it('goes on past the stops when told to', function (float $at, bool|string $extend, float $expected) {
    expect(SharedValue::make($at)->interpolate([0, 100, 200], [0, 1, 3], extend: $extend)->value())->toBe($expected);
})->with([
    [300, true, 5.0], [-100, true, -1.0], [150, true, 2.0],
    [300, 'above', 5.0], [-100, 'above', 0.0],
    [300, 'below', 3.0], [-100, 'below', -1.0],
    [300, false, 3.0], [-100, false, 0.0],
]);

it('writes down which side goes on', function () {
    $x = SharedValue::make();

    expect((string) $x->interpolate([0, 1], [0, 2], extend: true))->toBe("__sv:{$x->id}|interp:0,1:0,2:both")
        ->and((string) $x->interpolate([0, 1], [0, 2]))->toBe("__sv:{$x->id}|interp:0,1:0,2");
});

// ── More to say about a motion ──────────────────────

it('springs by how long it takes and how much it bounces', function () {
    $step = Motion::spring(10, ms: 500, bounce: 0.3)->toArray()['steps'][0];

    // SwiftUI's spring(duration: 0.5, bounce: 0.3).
    expect($step['stiffness'])->toEqualWithDelta(157.9137, 0.001)
        ->and($step['damping'])->toEqualWithDelta(17.5929, 0.001)
        ->and($step)->not->toHaveKey('overshoot');
});

it('sends the options of a motion only when they are used', function () {
    expect(Motion::spring(10, overshoot: false)->toArray()['steps'][0]['overshoot'])->toBeFalse()
        ->and(Motion::decay(10, max: 5, rubberBand: true)->toArray()['steps'][0]['rubberBand'])->toBeTrue()
        ->and(Motion::spring(10)->toArray())->not->toHaveKey('essential')
        ->and(Motion::spring(10)->essential()->delay(5)->repeat(2)->toArray()['essential'])->toBeTrue()
        ->and(Motion::sequence(Motion::spring(1), Motion::spring(2)->essential())->toArray()['essential'])->toBeTrue();
});

it('rejects springs that would never rest', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'no time' => [fn () => Motion::spring(1, ms: 0)],
    'bouncing forever' => [fn () => Motion::spring(1, bounce: 1)],
    'negative' => [fn () => Motion::spring(1, bounce: -0.5)],
]);
