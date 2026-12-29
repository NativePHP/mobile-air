<?php

use Native\Mobile\Edge\ComponentRegistry;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\Motion;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Fixtures\Edge\ProgrammaticHostScreen;

class FinishedMotionScreen extends NativeComponent
{
    public SharedValue $x;

    public array $cards = ['one', 'two'];

    public function mount(): void
    {
        $this->x = SharedValue::make();
    }

    public function dismiss(string $card): void
    {
        $this->x->timing(to: 400, finished: fn () => $this->remove($card));
    }

    public function dismissStatically(): void
    {
        $this->x->timing(to: 400, finished: static function () {
            FinishedMotionLog::$ran++;
        });
    }

    public function dismissInTwoSteps(): void
    {
        $this->x->spring(to: 50, finished: fn () => $this->x->timing(to: 400, finished: $this->clear(...)));
    }

    public function takeOver(): void
    {
        $this->x->spring(to: 0);
    }

    public function put(): void
    {
        $this->x->setValue(0);
    }

    public function halt(): void
    {
        $this->x->stop();
    }

    protected function clear(): void
    {
        $this->cards = [];
    }

    private function remove(string $card): void
    {
        $this->cards = array_values(array_diff($this->cards, [$card]));
    }

    public function render(): Element
    {
        return Column::make(...array_map(fn (string $card) => Text::make($card), $this->cards));
    }
}

class FinishedMotionChild extends NativeComponent
{
    public int $done = 0;

    public function start(): void
    {
        SharedValueHolder::$x = SharedValue::make();
        SharedValueHolder::$x->spring(to: 5, finished: fn () => $this->done++);
    }

    public function render(): Element
    {
        return Text::make("Child done: {$this->done}");
    }
}

/** Keeps the child's value alive once the child is gone. */
class SharedValueHolder
{
    public static ?SharedValue $x = null;
}

class FinishedMotionLog
{
    public static int $ran = 0;
}

/** The token native was given with the last motion. */
function finishToken(FakeBridge $bridge): ?string
{
    $calls = $bridge->callsTo('SharedValue.Animate');

    return end($calls)['params']['token'] ?? null;
}

beforeEach(fn () => FinishedMotionLog::$ran = 0);

it('runs the callback once native says the motion has ended, and renders', function () {
    $screen = Native::test(FinishedMotionScreen::class)->call('dismiss', 'one');
    $token = finishToken($screen->bridge());

    expect($token)->toBeString()->toHaveLength(32);
    $screen->assertSee('one');

    $screen->emitNative(SharedValue::FINISHED_EVENT, ['token' => $token])
        ->assertDontSee('one')
        ->assertSee('two');
});

it('runs it only once', function () {
    $screen = Native::test(FinishedMotionScreen::class)->call('dismissStatically');
    $token = finishToken($screen->bridge());

    $screen->emitNative(SharedValue::FINISHED_EVENT, ['token' => $token]);
    $screen->emitNative(SharedValue::FINISHED_EVENT, ['token' => $token])->assertNotRerendered();

    expect(FinishedMotionLog::$ran)->toBe(1);
});

it('drops it when the motion is cut short', function (string $how) {
    $screen = Native::test(FinishedMotionScreen::class)->call('dismiss', 'one');
    $token = finishToken($screen->bridge());

    $screen->call($how)
        ->emitNative(SharedValue::FINISHED_EVENT, ['token' => $token])
        ->assertNotRerendered()
        ->assertSee('one');
})->with(['takeOver', 'put', 'halt']);

it('asks native for nothing without a callback', function () {
    $screen = Native::test(FinishedMotionScreen::class)->call('takeOver');

    expect($screen->bridge()->callsTo('SharedValue.Animate')[0]['params'])->not->toHaveKey('token');
});

it('ignores a token it never gave out', function (mixed $payload) {
    Native::test(FinishedMotionScreen::class)
        ->call('dismiss', 'one')
        ->emitNative(SharedValue::FINISHED_EVENT, $payload)
        ->assertNotRerendered()
        ->assertSee('one');
})->with([
    'a guess' => [['token' => str_repeat('0', 32)]],
    'not a string' => [['token' => ['x']]],
    'none' => [[]],
]);

it('lets a callback start the next motion', function () {
    Native::test(FinishedMotionScreen::class)
        ->call('dismissInTwoSteps')
        ->finishMotions()
        ->assertSee('one')
        ->finishMotions()
        ->assertDontSee('one');
});

it('drops it when another screen is showing', function () {
    $left = Native::test(FinishedMotionScreen::class)->call('dismiss', 'one');
    $token = finishToken($left->bridge());

    Native::test(FinishedMotionScreen::class)->emitNative(SharedValue::FINISHED_EVENT, ['token' => $token]);

    expect($left->get('cards'))->toBe(['one', 'two']);
});

it('runs on the child component it was written in, while that is mounted', function (bool $unmount) {
    app('view')->addLocation(__DIR__.'/../../Fixtures/views');
    ComponentRegistry::reset();
    ComponentRegistry::components(['programmatic-child' => FinishedMotionChild::class]);

    $screen = Native::test(ProgrammaticHostScreen::class)->assertSee('Child done: 0');
    $child = array_values((fn () => $this->nativeChildComponents)->call($screen->instance()))[0];
    $child->start();

    if ($unmount) {
        (fn () => $this->nativeChildComponents = [])->call($screen->instance());
    }

    $screen->finishMotions();

    expect($child->done)->toBe($unmount ? 0 : 1);
    if (! $unmount) {
        $screen->assertSee('Child done: 1');
    }
})->with(['mounted' => false, 'unmounted' => true])->after(function () {
    ComponentRegistry::reset();
    SharedValueHolder::$x = null;
});

it('says so when no motion is waited for', function () {
    Native::test(FinishedMotionScreen::class)->call('takeOver')->finishMotions();
})->throws(AssertionFailedError::class, 'No motion with a `finished` callback is playing.');

it('refuses a callback on a motion that never ends', function () {
    $x = SharedValue::make();

    expect(fn () => $x->animate(Motion::timing(1)->repeat(), finished: fn () => null))
        ->toThrow(InvalidArgumentException::class);
    $x->animate(Motion::timing(1)->repeat(2), finished: fn () => null);
});

it('can still be serialized, as #[Memo] compares state', function () {
    FakeBridge::enable();
    $x = SharedValue::make(3);
    $x->spring(5);
    $before = serialize($x);

    $x->spring(5, finished: fn () => null);

    expect(serialize($x))->toBe($before)
        ->and(unserialize($before)->value())->toBe(5.0);
});

it('leaves the callback to the value itself, not one derived from it', function () {
    FakeBridge::enable();
    $x = SharedValue::make();
    $x->spring(5, finished: fn () => null);

    $derived = $x->multiply(2);
    unset($derived);

    expect(SharedValue::awaitingFinished())->toHaveCount(1);
});

it('names the event the same on both platforms', function () {
    $root = dirname(__DIR__, 3).'/resources/';

    expect(file_get_contents($root.'xcode/NativePHP/NativeRender/SharedValueAnimator.swift'))
        ->toContain('"'.SharedValue::FINISHED_EVENT.'"')
        ->and(file_get_contents($root.'androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/SharedValueAnimator.kt'))
        ->toContain('"'.SharedValue::FINISHED_EVENT.'"');
});
