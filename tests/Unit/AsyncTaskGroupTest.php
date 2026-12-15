<?php

use Illuminate\Support\Facades\Exceptions;
use Native\Mobile\AsyncTask;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\Lane;
use Native\Mobile\Testing\FakeBridge;

/** A work closure that throws $message, written where no class name can go astray. */
function groupWorkThrowing(string $message): Closure
{
    return static fn () => throw new RuntimeException($message);
}

afterEach(function () {
    FakeBridge::disable();
    emptyAsyncSpool();
});

describe('all()', function () {
    it('refuses a value that is no closure, naming its key, before any task starts', function () {
        $bridge = asyncBridge();

        expect(fn () => AsyncTask::all(['users' => static fn () => 1, 'orders' => 'not a closure']))->toThrow(
            InvalidArgumentException::class,
            'AsyncTask::all() expects an array of closures, and [orders] is string. To run a task class, dispatch it on its own.'
        )->and($bridge->callsTo('AsyncTask.Dispatch'))->toBe([]);
    });

    it('gives finished() every result under its key, once, under the fake', function () {
        $fake = AsyncTask::fake();
        $calls = [];

        AsyncTask::all(['users' => static fn () => 3, 7 => static fn () => ['open' => 2], 'none' => static fn () => null])
            ->finished(function (array $results) use (&$calls) {
                $calls[] = $results;
            });

        expect($calls)->toBe([['users' => 3, 7 => ['open' => 2], 'none' => null]])
            ->and($fake->count())->toBe(3);
    });

    it('gives failed() the first failure, once, and finished() never, while every task still runs under the fake', function () {
        $fake = AsyncTask::fake();
        $failures = [];
        $finished = false;

        AsyncTask::all([
            'first' => static fn () => 1,
            'second' => groupWorkThrowing('The second failed.'),
            'third' => groupWorkThrowing('The third failed.'),
        ])
            ->finished(function () use (&$finished) {
                $finished = true;
            })
            ->failed(function (AsyncTaskException $e) use (&$failures) {
                $failures[] = $e->getMessage();
            });

        expect($failures)->toBe(['The second failed.'])
            ->and($finished)->toBeFalse()
            ->and($fake->count())->toBe(3);
    });

    it('finishes at once with no results for an empty array', function () {
        $calls = [];

        AsyncTask::all([])->finished(function (array $results) use (&$calls) {
            $calls[] = $results;
        });

        expect($calls)->toBe([[]]);
    });
});

describe('what a callback throws under the fake', function () {
    it('reports what the finished() of a group throws, and does not hand it to failed()', function () {
        Exceptions::fake();
        AsyncTask::fake();
        $failed = null;

        AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])
            ->finished(fn () => throw new RuntimeException('finished() threw.'))
            ->failed(function (AsyncTaskException $e) use (&$failed) {
                $failed = $e->getMessage();
            });

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'finished() threw.');

        expect($failed)->toBeNull();
    });

    it('lets what the finished() of a group throws leave start() and wait()', function () {
        AsyncTask::fake();

        $started = AsyncTask::all(['a' => static fn () => 1])->finished(fn () => throw new RuntimeException('From start().'));

        expect(fn () => $started->start())->toThrow(RuntimeException::class, 'From start().')
            ->and(fn () => AsyncTask::all(['a' => static fn () => 1])->finished(fn () => throw new RuntimeException('From wait().'))->wait())
            ->toThrow(RuntimeException::class, 'From wait().');
    });

    it('reports what the failed() of a group throws, once', function () {
        Exceptions::fake();
        AsyncTask::fake();
        $calls = 0;

        AsyncTask::all(['a' => groupWorkThrowing('The work failed.')])->failed(function () use (&$calls) {
            $calls++;

            throw new RuntimeException('failed() threw.');
        });

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'failed() threw.');

        expect($calls)->toBe(1);
    });
});

describe('the log', function () {
    beforeEach(function () {
        $this->errorLog = ini_get('error_log');
        $this->log = tempnam(sys_get_temp_dir(), 'async-group-error-log-');
        ini_set('error_log', $this->log);
    });

    afterEach(function () {
        ini_set('error_log', $this->errorLog);
        @unlink($this->log);
    });

    it('has one line in the debug log for a group with no failed() that cannot start, and none in the error log', function () {
        FakeBridge::enable();
        $lines = (static fn () => yield 'row')();

        $debug = debugLogOf(fn () => AsyncTask::all(['users' => static fn () => 1, 'orders' => static fn () => $lines]));

        expect($debug)->toHaveCount(1)
            ->and($debug[0])->toContain('async task group: a task failed and the group has no failed() to tell. InvalidArgumentException: The async work under [orders] could not be serialized')
            ->and((string) file_get_contents($this->log))->toBe('');
    });
});

describe('wait() with no task started', function () {
    it('waits for a group under the fake: its results, null after failed(), or the first failure thrown', function () {
        AsyncTask::fake();

        expect(AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])->wait())->toBe(['a' => 1, 'b' => 2])
            ->and(AsyncTask::all([groupWorkThrowing('one'), groupWorkThrowing('two')])->failed(fn () => null)->wait())->toBeNull()
            ->and(fn () => AsyncTask::all([static fn () => 1, groupWorkThrowing('two')])->wait())
            ->toThrow(AsyncTaskException::class, 'two');
    });

    it('is recorded by the fake once for each task, and gives a settled group its outcome again', function () {
        $fake = AsyncTask::fake();
        $group = AsyncTask::all(['a' => static fn () => 2, 'b' => static fn () => 3]);

        expect($group->wait())->toBe(['a' => 2, 'b' => 3])
            ->and($group->wait())->toBe(['a' => 2, 'b' => 3]);

        $fake->assertDispatchedTimes(2);
    });

    it('is refused while no screen runs, and the group never starts', function () {
        $bridge = asyncBridge();
        $bridge->answersWaits = true;
        $failure = null;

        $result = AsyncTask::all([static fn () => 1])
            ->failed(function (AsyncTaskException $e) use (&$failure) {
                $failure = $e->getMessage();
            })
            ->wait();

        expect($result)->toBeNull()
            ->and($failure)->toBe(AsyncTaskTransport::WAIT_NO_SCREEN)
            ->and($bridge->callsTo('AsyncTask.Dispatch'))->toBe([]);
    });

    it('is refused outside the PHP that runs the screens, and the group never starts', function () {
        $bridge = asyncBridge();

        expect(fn () => Lane::background(fn () => AsyncTask::all([static fn () => 1])->wait()))
            ->toThrow(AsyncTaskException::class, AsyncTaskTransport::WAIT_NOT_MAIN)
            ->and($bridge->callsTo('AsyncTask.Dispatch'))->toBe([]);
    });
});
