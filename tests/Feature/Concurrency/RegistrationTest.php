<?php

use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Concurrency\SyncDriver;
use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\BackgroundQueue;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Queue;
use Native\Mobile\AsyncTask;
use Native\Mobile\Concurrency\AsyncTaskDriver;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;
use Tests\Fixtures\Concurrency\NotingJob;
use Tests\Fixtures\Edge\WorkScreen;
use Tests\Support\TaskRunningBridge;

/** A screen with a handler as an app would write it. */
class RefreshingScreen extends WorkScreen
{
    public array $counts = [];

    public function refresh(): void
    {
        $this->counts = Concurrency::run([
            'users' => fn () => 120,
            'title' => fn () => $this->title,
        ]);
    }
}

/** The manager of an app that boots with these in its environment. */
function concurrencyIn(array $env): ConcurrencyManager
{
    foreach ($env as $name => $value) {
        putenv("{$name}={$value}");
    }

    test()->refreshApplication();

    return app(ConcurrencyManager::class);
}

afterEach(function () {
    array_map(putenv(...), ['NATIVEPHP_RUNNING', 'JUMP_BRIDGE_PORT', 'CONCURRENCY_DRIVER']);

    NativeComponent::restoreActive(null);
    FakeBridge::disable();
    emptyAsyncSpool();
});

it('is the default where the app runs natively, whatever the app chose, and is process and fork there too', function (array $env) {
    $manager = concurrencyIn($env + ['CONCURRENCY_DRIVER' => 'sync']);

    expect($manager->getDefaultInstance())->toBe('async-task')
        ->and($manager->driver())->toBeInstanceOf(AsyncTaskDriver::class)
        ->and($manager->driver('process'))->toBeInstanceOf(AsyncTaskDriver::class)
        ->and($manager->driver('fork'))->toBeInstanceOf(AsyncTaskDriver::class)
        ->and($manager->driver('sync'))->toBeInstanceOf(SyncDriver::class);
})->with([
    'on a device' => [['NATIVEPHP_RUNNING' => 'true']],
    'in a Jump session' => [['JUMP_BRIDGE_PORT' => '3002']],
]);

it('leaves a website of the same app with the drivers of Laravel, and is there by its own name', function () {
    $manager = concurrencyIn(['CONCURRENCY_DRIVER' => 'process']);

    expect($manager->driver())->toBeInstanceOf(ProcessDriver::class)
        ->and($manager->driver('async-task'))->toBeInstanceOf(AsyncTaskDriver::class);
});

it('runs in a test of an app that names it as the driver, under AsyncTask::fake()', function () {
    concurrencyIn(['CONCURRENCY_DRIVER' => 'async-task']);
    $fake = AsyncTask::fake();

    Native::test(RefreshingScreen::class)->call('refresh')->assertSet('counts', ['users' => 120, 'title' => 'Sales']);

    $fake->assertDispatchedTimes(2);
});

it('runs a job on the background connection of Laravel in an async task', function () {
    concurrencyIn(['NATIVEPHP_RUNNING' => 'true']);
    config([
        'app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC')),
        'queue.connections.background' => ['driver' => 'background'],
    ]);

    NotingJob::$noted = [];
    $bridge = TaskRunningBridge::bind();

    NotingJob::dispatch('ran')->onConnection('background');

    expect(Queue::connection('background'))->toBeInstanceOf(BackgroundQueue::class)
        ->and(NotingJob::$noted)->toBe([])
        ->and($bridge->outcome(0)['payload']['result'])->toBeNull()
        ->and(NotingJob::$noted)->toBe(['ran']);
})->skip(! class_exists(BackgroundQueue::class), 'The background connection came with Laravel 12.');
