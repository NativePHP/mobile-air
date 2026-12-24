<?php

use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\Motion;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

class WatchingScreen extends NativeComponent
{
    public SharedValue $drag;

    public bool $armed = false;

    public int $heard = 0;

    public function mount(): void
    {
        $this->drag = SharedValue::make();
        $this->watch();
    }

    public function watch(): void
    {
        $this->drag->map(fn (float $x) => $x > 120)->onChange(function (bool $armed) {
            $this->armed = $armed;
            $this->heard++;
        });
    }

    public function forget(): void
    {
        $this->drag->map(fn (float $x) => $x > 120)->onChange(null);
    }

    public function pulse(): void
    {
        $this->drag->animate(Motion::timing(1)->repeat());
    }

    public function settle(): void
    {
        $this->drag->spring(0);
    }

    public function render(): Element
    {
        return Column::make(Text::make($this->armed ? 'Release' : 'Pull'));
    }
}

/** @return list<array> what native was called with */
function bridgeCalls(string $method): array
{
    return array_values(array_column(array_filter(FakeBridge::current()->calls, fn (array $call) => $call['method'] === $method), 'params'));
}

it('runs PHP when a watched value changes, and only then', function () {
    $screen = Native::test(WatchingScreen::class);
    $drag = $screen->get('drag');

    $screen->moveValue($drag, 80)->assertSee('Pull')
        ->moveValue($drag, 130)->assertSee('Release')
        ->moveValue($drag, 200)
        ->moveValue($drag, 20)->assertSee('Pull');

    expect($screen->get('heard'))->toBe(2);
});

it('tells native what to watch, and when it can send the next change', function () {
    $screen = Native::test(WatchingScreen::class);
    [$watch] = bridgeCalls('SharedValue.Watch');

    expect($watch['ref'])->toBe("__sv:{$screen->get('drag')->id}|gt:120|finite")
        ->and($watch['value'])->toBe(0.0)
        ->and(bridgeCalls('SharedValue.Heard'))->toBe([]);

    $screen->moveValue($screen->get('drag'), 130);

    expect(bridgeCalls('SharedValue.Heard'))->toBe([['token' => $watch['token']]]);
});

it('watches a value once, however often it is asked to', function () {
    Native::test(WatchingScreen::class)->call('watch')->call('watch');

    expect(bridgeCalls('SharedValue.Watch'))->toHaveCount(1);
});

it('stops watching when told to, and when the screen closes', function (Closure $end) {
    $screen = Native::test(WatchingScreen::class);
    $drag = $screen->get('drag');
    $end($screen);

    expect(bridgeCalls('SharedValue.Unwatch'))->toBe([['token' => bridgeCalls('SharedValue.Watch')[0]['token']]])
        ->and($drag->moveTo(500))->toBe([]);
})->with([
    'told to' => [fn ($screen) => $screen->call('forget')],
    'closed' => [fn ($screen) => $screen->instance()->unmount()],
]);

it('takes no change that it does not watch', function (array $payload) {
    $screen = Native::test(WatchingScreen::class)->emitNative(SharedValue::CHANGED_EVENT, $payload);

    expect($screen->get('heard'))->toBe(0);
})->with([
    'made up' => [['token' => 'made-up', 'value' => 1]],
    'without a token' => [['value' => 1]],
    'of another type' => [['token' => ['a'], 'value' => 'x']],
]);

it('has to belong to a screen', function () {
    SharedValue::make()->onChange(fn () => null);
})->throws(LogicException::class, 'belongs to a screen');

it('stops an endless motion when its screen closes', function () {
    $screen = Native::test(WatchingScreen::class)->call('pulse')->call('pulse');
    $id = $screen->get('drag')->id;
    $screen->instance()->unmount();

    expect(bridgeCalls('SharedValue.Stop'))->toBe([['id' => $id]]);
});

it('leaves a motion alone that will end by itself', function () {
    $screen = Native::test(WatchingScreen::class)->call('pulse')->call('settle');
    $screen->instance()->unmount();

    expect(bridgeCalls('SharedValue.Stop'))->toBe([]);
});
