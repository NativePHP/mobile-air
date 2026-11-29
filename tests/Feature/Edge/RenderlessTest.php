<?php

use Illuminate\Validation\ValidationException;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Attributes\Renderless;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Concerns\ValidatesInput;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

/**
 * A screen with renderless handlers of each kind, beside handlers that
 * change what it shows and one that changes nothing yet still renders.
 * It counts its renders, so a test sees which turns kept the frame.
 */
class RenderlessScreen extends NativeComponent
{
    use ValidatesInput;

    public int $count = 0;

    public bool $skips = true;

    public int $renders = 0;

    public function render(): Element
    {
        $this->renders++;

        return Column::make(
            Text::make("Count {$this->count}"),
            Text::make('Ping')->onPress('ping'),
            Text::make('Bump')->onPress('bump'),
            Text::make('Decide')->onPress('decide'),
            Text::make('Check')->onPress('check'),
            Text::make('Refresh')->onPress('refresh'),
        );
    }

    #[Renderless]
    public function ping(): void {}

    public function bump(): void
    {
        $this->count++;
    }

    public function decide(): void
    {
        if ($this->skips) {
            $this->skipRender();
        }
    }

    #[Renderless]
    public function check(): void
    {
        throw ValidationException::withMessages(['name' => 'A name is required.']);
    }

    /** Changes nothing the view shows, and is not renderless. */
    public function refresh(): void {}

    #[Poll(500)]
    #[Renderless]
    public function read(): void {}

    #[On('reading.taken')]
    #[Renderless]
    public function heard(): void {}
}

/** RenderlessScreen with a poll on its class, which draws it again beside the renderless read(). */
#[Poll(500)]
class RenderlessClockScreen extends RenderlessScreen {}

function renderlessTap(string $method): array
{
    return ['type' => 0, 'callback_id' => (new CallbackRegistry)->register($method)];
}

/**
 * Run a loop of the screen over these turns, then shut it down. A closure
 * in the script runs before an idle wake, so a test can make polls due.
 *
 * @param  list<array<string, mixed>|Closure|null>  $script
 */
function runRenderlessLoop(NativeComponent $screen, string $loop, array $script): FakeBridge
{
    $bridge = new class($script) extends FakeBridge
    {
        public function __construct(private array $script) {}

        public function elementWaitEvent(int $timeoutMs): ?array
        {
            if ($this->script === []) {
                return ['type' => NativeComponent::EVENT_SHUTDOWN];
            }

            $next = array_shift($this->script);

            if ($next instanceof Closure) {
                $next();

                return null;
            }

            return $next;
        }
    };

    app()->instance(FakeBridge::class, $bridge);

    $screen->{$loop}();

    return $bridge;
}

/** Make every #[Poll] of the screen due, as though its interval had passed. */
function makeRenderlessPollsDue(NativeComponent $screen): void
{
    $polls = new ReflectionProperty(NativeComponent::class, 'pollDefinitions');
    $polls->setValue($screen, array_map(fn (array $poll) => [...$poll, 'next' => 0.0], $polls->getValue($screen)));
}

afterEach(function () {
    putenv('JUMP_BRIDGE_PORT');
    FakeBridge::disable();
});

$loops = ['run()' => 'run', 'runLoop()' => 'runLoop'];

// ── The kept frame ──────────────────────────────────

it('keeps the frame after a renderless action, and draws one after an action that is not', function (string $loop) {
    $screen = new RenderlessScreen;

    $bridge = runRenderlessLoop($screen, $loop, [renderlessTap('ping'), renderlessTap('ping'), renderlessTap('bump')]);

    // The first frame, and the one after the bump.
    expect($screen->renders)->toBe(2)
        ->and($bridge->publishes)->toHaveCount(2)
        ->and($screen->count)->toBe(1);
})->with($loops);

it('keeps the frame after an action that calls skipRender(), and draws one when it does not', function (string $loop) {
    $screen = new RenderlessScreen;

    runRenderlessLoop($screen, $loop, [
        renderlessTap('decide'),
        fn () => $screen->skips = false,
        renderlessTap('decide'),
    ]);

    // The first frame, the idle wake that changed $skips, and the second decide.
    expect($screen->renders)->toBe(3);
})->with($loops);

it('keeps the frame after a renderless #[Poll] method on an idle wake', function (string $loop) {
    $screen = new RenderlessScreen;

    runRenderlessLoop($screen, $loop, [fn () => makeRenderlessPollsDue($screen)]);

    expect($screen->renders)->toBe(1);
})->with($loops);

it('draws the frame of a poll on the class that comes due beside a renderless one', function (string $loop) {
    $screen = new RenderlessClockScreen;

    runRenderlessLoop($screen, $loop, [fn () => makeRenderlessPollsDue($screen)]);

    expect($screen->renders)->toBe(2);
})->with($loops);

it('keeps the frame after a renderless #[On] handler of a native event', function (string $loop) {
    $screen = new RenderlessScreen;

    runRenderlessLoop($screen, $loop, [
        ['type' => NativeComponent::EVENT_NATIVE, 'event' => 'reading.taken', 'payload' => []],
    ]);

    expect($screen->renders)->toBe(1);
})->with($loops);

it('draws the frame of a renderless action whose validation failed, so the error shows', function (string $loop) {
    $screen = new RenderlessScreen;

    runRenderlessLoop($screen, $loop, [renderlessTap('check')]);

    expect($screen->renders)->toBe(2)
        ->and($screen->getErrorBag()->has('name'))->toBeTrue();
})->with($loops);

it('leaves skipRender() inert outside a handler', function () {
    $screen = Native::test(RenderlessScreen::class);

    $screen->instance()->skipRender();

    $screen->call('refresh')->assertRenderCount(2);
});

it('keeps the frame in the test harness as the loops do', function () {
    Native::test(RenderlessScreen::class)
        ->tap('Ping')
        ->assertRenderCount(1)
        ->firePolls()
        ->assertRenderCount(1)
        ->tap('Bump')
        ->assertRenderCount(2)
        ->assertSee('Count 1');

    Native::test(RenderlessClockScreen::class)
        ->firePolls()
        ->assertRenderCount(2);
});

it('draws every frame under Jump, which sends them all', function () {
    putenv('JUMP_BRIDGE_PORT=3002');

    Native::test(RenderlessScreen::class)
        ->tap('Ping')
        ->assertRenderCount(2);
});
