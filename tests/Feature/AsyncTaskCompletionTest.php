<?php

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Native\Mobile\AsyncTask;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Edge\Transition;
use Native\Mobile\Events\Async\AsyncTaskFailed;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Support\AsyncTaskRegistry;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\NativeCallbacks;
use Native\Mobile\Testing\FakeBridge;
use Tests\Support\AsyncScreenDouble;

/**
 * A shared() consumer written the way a real screen writes one: an #[On] method
 * whose parameter names match the payload keys. The attribute path binds by
 * name, unlike the ->on() closure path, which receives the whole payload as one
 * object.
 */
class AsyncSharedListenerScreen extends AsyncScreenDouble
{
    public mixed $received = null;

    public ?string $receivedStatus = null;

    public ?string $receivedMessage = null;

    #[On('report-ready')]
    public function reportReady(mixed $result = null, string $status = 'finished', ?string $message = null): void
    {
        $this->received = $result;
        $this->receivedStatus = $status;
        $this->receivedMessage = $message;
    }
}

/** Point NativeComponent::active() at a specific component (as the runloop would). */
function setActiveComponent(?NativeComponent $component): void
{
    $prop = new ReflectionProperty(NativeComponent::class, 'nativeActiveComponent');
    $prop->setAccessible(true);
    $prop->setValue(null, $component !== null ? WeakReference::create($component) : null);
}

afterEach(function () {
    setActiveComponent(null);
});

it('fires the finished() callback when the origin screen is still topmost', function () {
    $screen = new AsyncScreenDouble;
    setActiveComponent($screen);

    $id = 'a1';
    AsyncTaskRegistry::register($id, $screen, null);
    NativeCallbacks::register($id, AsyncTaskFinished::class, function ($result) {
        $this->result = $result;
    });

    $screen->fireEvent(finishedEvent($id, 'DONE'));

    expect($screen->result)->toBe('DONE')
        // Task cleaned up after firing.
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('drops the callback when the user has navigated to another screen', function () {
    $origin = new AsyncScreenDouble;
    $current = new AsyncScreenDouble;

    $id = 'a2';
    AsyncTaskRegistry::register($id, $origin, null);
    NativeCallbacks::register($id, AsyncTaskFinished::class, function ($result) {
        $this->result = $result;
    });

    // A different screen is topmost when the result arrives.
    setActiveComponent($current);
    $current->fireEvent(finishedEvent($id, 'DONE'));

    expect($current->result)->toBeNull()
        ->and($origin->result)->toBeNull()
        // Dropped task is forgotten, not left dangling.
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('drops the callback when the origin screen has been freed and its object id recycled', function () {
    $origin = new AsyncScreenDouble;
    $id = 'a2b';
    AsyncTaskRegistry::register($id, $origin, null);
    NativeCallbacks::register($id, AsyncTaskFinished::class, function ($result) {
        $this->result = $result;
    });

    // The origin screen is popped and freed. PHP is free to hand its object id
    // to the next component allocated — which is what an id comparison would
    // mistake for the origin.
    unset($origin);

    $current = new AsyncScreenDouble;
    setActiveComponent($current);
    $current->fireEvent(finishedEvent($id, 'DONE'));

    expect($current->result)->toBeNull()
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('runs a child component\'s finished() callback against that child, not the screen', function () {
    $screen = new AsyncScreenDouble;
    $child = new AsyncScreenDouble;
    $screen->withChildren($child);
    setActiveComponent($screen);

    $id = 'a2c';
    AsyncTaskRegistry::register($id, $screen, null);
    NativeCallbacks::register($id, AsyncTaskFinished::class, (fn () => function ($result) {
        $this->result = $result;
    })->call($child));

    $screen->fireEvent(finishedEvent($id, 'DONE'));

    expect($child->result)->toBe('DONE')
        ->and($screen->result)->toBeNull()
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('drops a child component\'s callback once that child has left the screen', function () {
    $screen = new AsyncScreenDouble;
    $detached = new AsyncScreenDouble;
    setActiveComponent($screen);

    $id = 'a2d';
    AsyncTaskRegistry::register($id, $screen, null);
    NativeCallbacks::register($id, AsyncTaskFinished::class, (fn () => function ($result) {
        $this->result = $result;
    })->call($detached));

    $screen->fireEvent(finishedEvent($id, 'DONE'));

    expect($detached->result)->toBeNull()
        ->and($screen->result)->toBeNull()
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('routes a failed() callback an AsyncTaskException with the original message', function () {
    $screen = new AsyncScreenDouble;
    setActiveComponent($screen);

    $id = 'a3';
    AsyncTaskRegistry::register($id, $screen, null);
    NativeCallbacks::register($id, AsyncTaskFailed::class, function ($e) {
        $this->error = $e->getMessage();
    });

    $screen->fireEvent(failedEvent($id, 'kaboom'));

    expect($screen->error)->toBe('kaboom');
});

it('drops the work of a task that timed out while it waited for a background context', function () {
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);
    asyncBridge();

    $screen = new AsyncScreenDouble;
    setActiveComponent($screen);

    $task = AsyncTask::dispatch(static fn () => 'sent too late')
        ->timeout(5)
        ->failed(function ($e) {
            $this->error = $e->getMessage();
        });
    $id = $task->getId();
    $task->start();

    // Every context is busy, so the watchdog fails it before one picks it up.
    $screen->fireEvent(failedEvent($id, 'The async task did not complete within 5 seconds.'));

    expect($screen->error)->toBe('The async task did not complete within 5 seconds.')
        // When a context frees up, there is nothing left to run.
        ->and(AsyncTaskTransport::readPayload($id))->toBeNull();

    FakeBridge::disable();
});

it('delivers a shared() task as a named event regardless of active screen', function () {
    $origin = new AsyncScreenDouble;
    $current = new AsyncScreenDouble;

    $id = 'a4';
    // Shared alias set; origin is irrelevant for delivery.
    AsyncTaskRegistry::register($id, $origin, 'report-ready');

    // Any active component listening for the alias handles it.
    $current->registerNativeEventListener('report-ready', function ($event) {
        $this->sharedResult = $event->result;
    });

    setActiveComponent($current);
    $current->fireEvent(finishedEvent($id, 'SHARED'));

    expect($current->sharedResult)->toBe('SHARED')
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('delivers a shared() result to an #[On] listener by parameter name', function () {
    $origin = new AsyncScreenDouble;
    $screen = (new AsyncSharedListenerScreen)->bootListeners();

    $id = 'a5';
    AsyncTaskRegistry::register($id, $origin, 'report-ready');

    setActiveComponent($screen);
    $screen->fireEvent(finishedEvent($id, 'SHARED-ATTR'));

    // Bound from the payload's `result` key and the injected `status` key.
    expect($screen->received)->toBe('SHARED-ATTR')
        ->and($screen->receivedStatus)->toBe('finished')
        ->and(AsyncTaskRegistry::scope($id))->toBeNull();
});

it('delivers a shared() failure to an #[On] listener with the failure fields', function () {
    $origin = new AsyncScreenDouble;
    $screen = (new AsyncSharedListenerScreen)->bootListeners();

    $id = 'a6';
    AsyncTaskRegistry::register($id, $origin, 'report-ready');

    setActiveComponent($screen);
    $screen->fireEvent(failedEvent($id, 'kaboom'));

    // A failure payload has no `result` key, so the parameter's default is used.
    // That is why every #[On] parameter needs one.
    expect($screen->receivedStatus)->toBe('failed')
        ->and($screen->receivedMessage)->toBe('kaboom')
        ->and($screen->received)->toBeNull();
});

it('registers async callbacks in memory only, so a dispatch costs no cache write', function () {
    $screen = new AsyncScreenDouble;
    setActiveComponent($screen);

    // Go through a REAL dispatch (fake off, bridge accepting) rather than
    // hand-calling register(): the point of the test is that PendingAsyncTask
    // passes durable: false, and hand-registering would pass whatever the test
    // itself chose no matter what the dispatch path does.
    asyncBridge();

    // The payload is sealed with the app key, which every app on a device has.
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);

    $pending = AsyncTask::dispatch(static fn () => 'x')->finished(static fn () => null);
    $pending->start();
    $id = $pending->getId();

    expect(NativeCallbacks::resolve($id, AsyncTaskFinished::class))->not->toBeNull()
        ->and(Cache::has('native_cb:'.$id.':'.AsyncTaskFinished::class))->toBeFalse();

    NativeCallbacks::flush();

    // Tier 1 was the only copy: nothing survives the flush.
    expect(NativeCallbacks::resolve($id, AsyncTaskFinished::class))->toBeNull();

    FakeBridge::disable();
});

it('does not keep the last active screen alive once it has been freed', function () {
    $screen = new AsyncScreenDouble;
    setActiveComponent($screen);

    $weak = WeakReference::create($screen);
    unset($screen);

    // A strong static would pin the screen — and its whole state graph — for the
    // life of the process.
    expect($weak->get())->toBeNull()
        ->and(NativeComponent::active())->toBeNull();
});

it('scopes a task dispatched from mount() to the screen being mounted', function () {
    // "Start loading when the screen opens" is the canonical async dispatch and
    // it lives in mount() — which runs BEFORE the runloop marks itself active.
    // If the previous screen were still active at that moment, the completion
    // and its timeout would both be dropped as off-screen and the spinner would
    // never stop.
    $previous = new AsyncScreenDouble;
    setActiveComponent($previous);

    $opening = new AsyncScreenDouble;

    // What NativeRouter now does around mount()/onResume() + runLoop().
    $restore = NativeComponent::markActive($opening);

    // ...the dispatch that mount() would make.
    $origin = NativeComponent::active();

    NativeComponent::restoreActive($restore);

    expect($origin)->toBe($opening)
        ->and(NativeComponent::active())->toBe($previous);
});

it('keeps a completion that lands before the new screen has drawn its first frame', function () {
    $bridge = FakeBridge::enable();
    $router = new NativeRouter;
    (new ReflectionProperty(NativeRouter::class, 'deferredTransition'))->setValue($router, Transition::Fade);

    // A tap on the screen going away, then a task the new screen dispatched from mount() finishing.
    $bridge->queueEvent(['type' => 1, 'callback_id' => 7]);
    $bridge->queueEvent(['type' => 20, 'event' => 'native:'.AsyncTaskFinished::class, 'payload' => ['id' => 't1', 'result' => 'done']]);

    $router->flushDeferredTransition();

    expect($router->takeCarriedEvent())->toBe(['type' => 20, 'event' => 'native:'.AsyncTaskFinished::class, 'payload' => ['id' => 't1', 'result' => 'done']])
        ->and($router->takeCarriedEvent())->toBeNull()
        ->and(nativephp_element_wait_event(0))->toBeNull()
        ->and($bridge->resetCount)->toBe(1);

    FakeBridge::disable();
});

it('keeps a device event that lands before the new screen has drawn its first frame', function () {
    $bridge = FakeBridge::enable();
    $router = new NativeRouter;
    (new ReflectionProperty(NativeRouter::class, 'deferredTransition'))->setValue($router, Transition::Fade);

    // A position the new screen asked for in mount(), answered before its first frame, between two taps on the old one.
    $position = ['type' => 20, 'event' => 'App\\Events\\PositionReceived', 'payload' => ['id' => 'form', 'latitude' => 48.85]];
    $bridge->queueEvent(['type' => 1, 'callback_id' => 7]);
    $bridge->queueEvent($position);
    $bridge->queueEvent(['type' => 1, 'callback_id' => 8]);

    $router->flushDeferredTransition();

    expect($router->takeCarriedEvent())->toBe($position)
        ->and($router->takeCarriedEvent())->toBeNull()
        ->and(nativephp_element_wait_event(0))->toBeNull();

    FakeBridge::disable();
});

it('keeps a completion that lands while the transition is being signalled', function () {
    $bridge = FakeBridge::enable();
    $router = new NativeRouter;
    (new ReflectionProperty(NativeRouter::class, 'deferredTransition'))->setValue($router, Transition::Fade);

    $completion = ['type' => 20, 'event' => 'native:'.AsyncTaskFinished::class, 'payload' => ['id' => 't2', 'result' => 'done']];

    // iOS stages the transition on the main thread and the call waits for it, so a task can finish meanwhile.
    $bridge->respondTo('NativeUI.Transition.Set', function () use ($bridge, $completion): array {
        $bridge->queueEvent($completion);

        return ['success' => true];
    });

    $router->flushDeferredTransition();

    expect($router->takeCarriedEvent())->toBe($completion)
        ->and($router->takeCarriedEvent())->toBeNull()
        ->and($bridge->resetCount)->toBe(1);

    FakeBridge::disable();
});

it('treats the events a wait put back as the oldest ones at a transition', function () {
    $bridge = FakeBridge::enable();
    $router = new NativeRouter;

    $back = ['type' => NativeComponent::EVENT_SYSTEM_BACK];
    $first = ['type' => 20, 'event' => 'App\\Events\\First', 'payload' => []];
    $second = ['type' => 20, 'event' => 'App\\Events\\Second', 'payload' => []];

    $router->putBack($back, tapEvent('first'), $first);
    $bridge->queueEvent($second);
    $bridge->queueEvent($back);

    $backs = (new ReflectionMethod(NativeRouter::class, 'takeQueuedSystemBacks'))->invoke($router);

    expect($backs)->toBe(2)
        ->and($router->takeCarriedEvent())->toBe($first)
        ->and($router->takeCarriedEvent())->toBe($second)
        ->and($router->takeCarriedEvent())->toBeNull();

    FakeBridge::disable();
});

it('scopes an anyScreen() task to no screen, so whichever screen is on top runs its callback', function () {
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);
    asyncBridge();
    $origin = new AsyncScreenDouble;
    setActiveComponent($origin);

    $pending = AsyncTask::dispatch(static fn () => 'routes')
        ->anyScreen()
        ->finished(static function ($result) {
            $GLOBALS['anyScreenResult'] = $result;
        });
    $pending->start();
    $id = $pending->getId();

    expect(AsyncTaskRegistry::scope($id))->toBe(['origin' => null, 'shared' => null]);

    // The user has moved on; the completion still runs.
    $current = new AsyncScreenDouble;
    setActiveComponent($current);
    $current->fireEvent(finishedEvent($id, 'routes'));

    expect($GLOBALS['anyScreenResult'] ?? null)->toBe('routes');

    unset($GLOBALS['anyScreenResult']);
    FakeBridge::disable();
});

it('runs the callback of an anyScreen() task for the screen on top, and drops one written in a screen that is covered', function (string $written, mixed $onTop, mixed $covered) {
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);
    asyncBridge();
    $origin = new AsyncScreenDouble;
    setActiveComponent($origin);

    $finished = function ($result) {
        $this->result = $result;
    };

    $pending = AsyncTask::dispatch(static fn () => 'routes')
        ->anyScreen()
        ->finished($written === 'in the screen' ? Closure::bind($finished, $origin, AsyncScreenDouble::class) : $finished);
    $pending->start();

    $current = new AsyncScreenDouble;
    setActiveComponent($current);
    $current->fireEvent(finishedEvent($pending->getId(), 'routes'));

    expect($current->result)->toBe($onTop)
        ->and($origin->result)->toBe($covered);

    FakeBridge::disable();
})->with([
    'written outside a component' => ['outside', 'routes', null],
    'written in the screen that is covered' => ['in the screen', null, null],
]);
