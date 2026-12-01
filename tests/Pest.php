<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Events\Async\AsyncTaskFailed;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Testing\FakeBridge;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

uses(
    TestCase::class,
)->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Render a Blade string through the native EDGE pipeline and return the
 * element tree as an array. The helper owns its whole file lifecycle:
 * it provisions the scratch view, registers the location once, and
 * removes both the source and the compiled artifact afterwards.
 * Callers only toggle the precompiler, the thing under test.
 *
 * View names are random per call so a name can never collide with an
 * earlier run's different content inside Blade's compiled cache,
 * which compares mtimes at one second granularity.
 */
function renderEdgeTree(string $blade, array $data = []): array
{
    $viewPath = __DIR__.'/Feature/Edge/views';
    @mkdir($viewPath, 0755, true);

    if (! in_array($viewPath, app('view')->getFinder()->getPaths())) {
        app('view')->addLocation($viewPath);
    }

    $name = 'edge-tree-'.bin2hex(random_bytes(8));
    $source = $viewPath.'/'.$name.'.blade.php';
    file_put_contents($source, $blade);

    try {
        NativeElementCollector::reset();
        view($name, $data)->render();

        return NativeElementCollector::collect()
            ->toArray(new CallbackRegistry);
    } finally {
        @unlink(app('blade.compiler')->getCompiledPath($source));
        @unlink($source);
    }
}

/**
 * A tap on the element whose handler is
 * $method the way native posts it to
 * the loop, with its callback id.
 */
function tapEvent(string $method): array
{
    return ['type' => 0, 'callback_id' => (new CallbackRegistry)->register($method)];
}

function finishedEvent(string $id, mixed $result): array
{
    return ['type' => 20, 'event' => AsyncTaskFinished::class, 'payload' => ['id' => $id, 'result' => $result]];
}

/**
 * The completion of a task that failed, the way native posts it to the loop.
 * Its class is not that of a timeout, so a test can tell these two apart.
 */
function failedEvent(string $id, string $message): array
{
    return ['type' => 20, 'event' => AsyncTaskFailed::class, 'payload' => [
        'id' => $id, 'exceptionClass' => 'DomainException', 'message' => $message, 'trace' => null,
    ]];
}

/** The parameter $name of every dispatch that the bridge got, oldest first. */
function dispatched(FakeBridge $bridge, string $name): array
{
    return array_column(array_column($bridge->callsTo('AsyncTask.Dispatch'), 'params'), $name);
}

/**
 * The lines that $run writes to the debug log of
 * the router, which is on while it runs only.
 *
 * @return list<string>
 */
function debugLogOf(Closure $run): array
{
    $log = storage_path('logs/edge-nav.log');
    $toggle = fn (?bool $on) => (fn () => static::$debugLogging = $on)->bindTo(null, NativeRouter::class)();

    @unlink($log);
    $toggle(true);

    try {
        $run();

        return array_values(array_filter(explode("\n", (string) @file_get_contents($log))));
    } finally {
        $toggle(null);
        @unlink($log);
    }
}

/** Empty the spool of the async tasks, for the next test. */
function emptyAsyncSpool(): void
{
    foreach (['payload', 'complete'] as $sub) {
        array_map('unlink', glob(AsyncTaskTransport::directory($sub).DIRECTORY_SEPARATOR.'*') ?: []);
    }
}

/**
 * A fake bridge, which takes every async
 * task it gets as a device would with
 * a slot free. Nothing comes back.
 */
function asyncBridge(): FakeBridge
{
    return FakeBridge::enable()->respondTo('AsyncTask.Dispatch', ['success' => true]);
}
