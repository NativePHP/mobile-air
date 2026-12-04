<?php

use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Laravel\SerializableClosure\SerializableClosure;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Support\GlobalEventTransport;
use Native\Mobile\Support\NativeCallbacks;
use Native\Mobile\Support\ThisCopy;
use Native\Mobile\Testing\FakeBridge;
use Tests\Fixtures\Edge\MemoHostScreen;
use Tests\Fixtures\Edge\MemoItem;
use Tests\Fixtures\Edge\MemoObjectChild;
use Tests\Fixtures\Edge\OtherWorkScreen;
use Tests\Fixtures\Edge\WorkScreen;
use Tests\Fixtures\Reporter;

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);
});

afterEach(fn () => FakeBridge::disable());

/** A screen that says itself which of its properties go, private ones and ones of the framework among them. */
class SleepingScreen extends WorkScreen
{
    private string $own = 'mine';

    public function __sleep(): array
    {
        return ['title', 'own', 'tenant', 'hidesNavBar', 'unset', "\0Tests\\Fixtures\\Edge\\WorkBaseScreen\0secret"];
    }
}

class ModelsScreen extends WorkScreen
{
    use SerializesModels;
}

class EventWithAScreen
{
    public function __construct(public NativeComponent $screen) {}
}

/** An object that serializes work of its own when it is serialized. */
class SerializesOtherWork
{
    public function __serialize(): array
    {
        (new ThisCopy)->serialize(['closure' => new SerializableClosure(static fn () => 1)]);

        return [];
    }
}

/** An element with a component among its props. */
class ElementWithAScreen extends Element
{
    protected string $type = 'text';

    public ?NativeComponent $screen = null;

    protected function resolveProps(CallbackRegistry $registry): array
    {
        return ['screen' => $this->screen];
    }
}

/** The screen as a user would have it, with what only the framework keeps on it. */
function setScreen(NativeComponent $screen = new MemoHostScreen): NativeComponent
{
    $screen->setParams(['report' => 'weekly']);
    $screen->setNavBar(['title' => 'Only the framework keeps this']);
    $screen->setRouter(new NativeRouter);

    return $screen;
}

/** What PHP writes of an object without a say in it: the same as of an array, with its class in front. */
function asPhpWrites(object $object): string
{
    return sprintf('O:%d:"%s":', strlen($object::class), $object::class).substr(serialize((array) $object), 2);
}

/** What NativeCallbacks keeps for after a kill, of a callback that captured this. */
function keptCallback(mixed $captured): string
{
    NativeCallbacks::register('id', 'event', static fn () => $captured);

    return base64_decode(Cache::get((fn () => static::key('id', 'event'))->bindTo(null, NativeCallbacks::class)())['data']);
}

it('is written as PHP does it, by itself and wherever something else in an app holds it', function (Closure $written) {
    $screen = setScreen();

    expect($written($screen))->toContain(asPhpWrites($screen))->toContain('Only the framework keeps this')->not->toContain('nativeDetached');
})->with([
    'by itself' => [fn (NativeComponent $screen) => serialize($screen)],
    'in an array' => [fn (NativeComponent $screen) => serialize(['screen' => $screen])],
    'read back and written again' => [fn (NativeComponent $screen) => serialize(unserialize(serialize($screen)))],
    'in a callback that outlives the app' => [fn (NativeComponent $screen) => keptCallback($screen)],
    'in an event for another lane' => [function (NativeComponent $screen) {
        $bridge = FakeBridge::enable();
        (new GlobalEventTransport)->send(new EventWithAScreen($screen));

        return base64_decode(end($bridge->calls)['params']['payload']['data'] ?? end($bridge->calls)['params']['data']);
    }],
    'in the state of a #[Memo] child' => [function (NativeComponent $screen) {
        $child = new MemoObjectChild;
        $child->item = new MemoItem('First', $screen);

        (fn () => $this->rememberMemoState())->bindTo($child, NativeComponent::class)();

        return (fn () => $this->nativeMemoSerialized)->bindTo($child, NativeComponent::class)();
    }],
    'after the work of a task was serialized' => [function (NativeComponent $screen) {
        (new ThisCopy)->serialize(['closure' => new SerializableClosure(static fn () => $screen)]);

        return serialize($screen);
    }],
    'after the work of a task was refused' => [function (NativeComponent $screen) {
        $file = fopen('php://memory', 'r');

        expect(fn () => (new ThisCopy)->serialize(['closure' => new SerializableClosure(static fn () => $file)]))
            ->toThrow(InvalidArgumentException::class);

        return serialize($screen);
    }],
]);

it('is in the hash of an element with all there is on it', function () {
    $element = new ElementWithAScreen;
    $element->screen = new MemoHostScreen;
    $hash = fn () => $element->toArray(new CallbackRegistry)['_hash'];
    $before = $hash();

    expect($hash())->toBe($before);

    $element->screen->setNavBar(['title' => 'Only the framework keeps this']);

    expect($hash())->not->toBe($before);
});

it('is written by the __sleep() of its class, as PHP does it', function () {
    $screen = (new SleepingScreen)->open('Acme', 'set by the screen');

    expect(serialize($screen))->toBe('O:14:"SleepingScreen":5:{s:5:"title";s:5:"Sales";s:19:"'."\0".'SleepingScreen'."\0".'own";s:4:"mine";s:9:"'."\0*\0".'tenant";s:4:"Acme";s:14:"'."\0*\0".'hidesNavBar";b:0;s:42:"'."\0".'Tests\Fixtures\Edge\WorkBaseScreen'."\0".'secret";s:17:"set by the screen";}')
        ->and(unserialize(serialize($screen))->title)->toBe('Sales');
});

it('is written by SerializesModels in a class that uses it', function () {
    expect(serialize(new ModelsScreen))->toStartWith('O:12:"ModelsScreen":');
});

it('takes calls when it was read back, as it is no copy of a task', function () {
    expect(unserialize(serialize(new MemoHostScreen))->dispatch('told')->name())->toBe('told');
});

it('gives its state only while work is serialized, also after work inside of that', function () {
    $screen = setScreen(new WorkScreen);
    (fn () => $this->stack = [['component' => new OtherWorkScreen, 'uri' => '/', 'params' => []]])->call((fn () => $this->nativeRouter)->call($screen));
    $service = [new SerializesOtherWork, new Reporter('weekly', $screen)];

    $serialized = (new ThisCopy)->serialize(['closure' => new SerializableClosure(static fn () => $service)]);

    expect($serialized)->not->toContain('Only the framework keeps this')->not->toContain(OtherWorkScreen::class);
});
