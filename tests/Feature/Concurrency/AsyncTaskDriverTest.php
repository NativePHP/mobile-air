<?php

use Carbon\CarbonInterval;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\UnauthorizedException;
use Native\Mobile\AsyncTask;
use Native\Mobile\Concurrency\AsyncTaskDriver;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\Lane;
use Native\Mobile\Testing\FakeBridge;
use Tests\Fixtures\Concurrency\NotingJob;
use Tests\Fixtures\Concurrency\RateLimited;
use Tests\Fixtures\Concurrency\RateLimitedForNow;
use Tests\Fixtures\Edge\OtherWorkScreen;
use Tests\Fixtures\Edge\WorkBaseScreen;
use Tests\Fixtures\Edge\WorkScreen;
use Tests\Fixtures\Reporter;
use Tests\Fixtures\ReportRecord;
use Tests\Support\TaskRunningBridge;

/** Counts each time PHP builds one again from what serialize() wrote. */
class CountsWaking
{
    public static int $woken = 0;

    public function __wakeup(): void
    {
        static::$woken++;
    }
}

/** Throws when PHP builds one again, which is in the task that it goes along to. */
class ThrowsWaking
{
    public function __wakeup(): void
    {
        throw new UnauthorizedException('Not read back.');
    }
}

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);

    NotingJob::$noted = [];

    $this->bridge = TaskRunningBridge::bind();
    $this->driver = new AsyncTaskDriver;
    $this->screen = new WorkScreen;
    $this->screen->setRouter(new NativeRouter);

    NativeComponent::markActive($this->screen);
});

afterEach(function () {
    NativeComponent::restoreActive(null);
    FakeBridge::disable();
    emptyAsyncSpool();
});

describe('run()', function () {
    it('gives back each result under its key, in the order of the keys, whatever order the tasks ended in', function () {
        $this->bridge->script(...array_map(fn (int $task) => fn (TaskRunningBridge $bridge) => $bridge->outcome($task), [2, 0, 1]));

        $results = $this->driver->run([
            'b' => static fn () => 'second',
            'a' => static fn () => 'first',
            7 => static fn () => null,
        ]);

        expect($results)->toBe(['b' => 'second', 'a' => 'first', 7 => null]);
    });

    it('takes one closure as a list of one, and an empty list as it is', function () {
        expect($this->driver->run(static fn () => 42))->toBe([42])
            ->and($this->driver->run([]))->toBe([]);
    });

    it('gives back what serialize() carries, for real and under the fake', function (bool $faked) {
        $fake = $faked ? AsyncTask::fake() : null;

        [$record, $total] = $this->driver->run([
            static fn () => new ReportRecord(['name' => 'one']),
            static fn () => 1.0,
        ]);

        expect($record)->toBeInstanceOf(ReportRecord::class)
            ->and($record->name)->toBe('one')
            ->and($total)->toBe(1.0)
            ->and($fake?->count())->toBe($faked ? 2 : null);
    })->with(['for real' => false, 'under the fake' => true]);

    it('throws what a closure threw in its own class, built from the arguments it keeps, and reports it where it ran', function () {
        Exceptions::fake();

        $limited = static fn () => throw new RateLimited('GitHub', 30);

        expect(fn () => $this->driver->run([$limited]))
            ->toThrow(fn (RateLimited $e) => expect([$e->service, $e->retryAfter])->toBe(['GitHub', 30]));

        Exceptions::assertReported(RateLimited::class);
    });

    it('builds an exception from its message when it has no arguments of its own', function () {
        $refused = static fn () => throw new UnauthorizedException('Not yours.');

        expect(fn () => $this->driver->run([$refused]))->toThrow(UnauthorizedException::class, 'Not yours.');
    });

    it('throws AsyncTaskException with the class, the message and the trace for an exception that is not built again', function (Closure $work, string $class) {
        expect(fn () => $this->driver->run([$work->bindTo(null)]))->toThrow(function (AsyncTaskException $e) use ($class) {
            expect($e->originalClass())->toBe($class)
                ->and($e->getMessage())->toBe('GitHub is rate limited for 30 seconds.')
                ->and($e->originalTrace())->toContain('AsyncTaskDriver::envelope');
        });
    })->with([
        'one that inherits its constructor' => [fn () => throw new RateLimitedForNow('GitHub', 30), RateLimitedForNow::class],
        'one with an argument that serialize() refuses' => [fn () => throw new RateLimited('GitHub', 30, NotingJob::dispatch(...)), RateLimited::class],
    ]);

    it('throws what the task threw as it read the closure back', function () {
        $held = new ThrowsWaking;

        expect(fn () => $this->driver->run([static fn () => $held]))->toThrow(UnauthorizedException::class, 'Not read back.');
    });

    it('throws the first failure in the order of the keys, whatever order the tasks ended in', function () {
        $this->bridge->script(...array_map(fn (int $task) => fn (TaskRunningBridge $bridge) => $bridge->outcome($task), [1, 0]));

        $a = static fn () => throw new UnauthorizedException('a');
        $b = static fn () => throw new UnauthorizedException('b');

        expect(fn () => $this->driver->run([$a, $b]))->toThrow(UnauthorizedException::class, 'a');
    });

    it('gives each task the timeout in seconds, 60 without one, none for 0, and a CarbonInterval rounded up', function () {
        foreach ([null, 5, CarbonInterval::milliseconds(1500), 0] as $timeout) {
            $this->driver->run([static fn () => 1], $timeout);
        }

        expect(array_map(fn (array $call) => $call['params']['timeout'] ?? null, $this->bridge->callsTo('AsyncTask.Dispatch')))->toBe([60, 5, 2, null]);
    });

    it('throws for a result that it cannot read', function (Closure $result) {
        CountsWaking::$woken = 0;
        $this->bridge->script(fn (TaskRunningBridge $bridge) => finishedEvent($bridge->dispatched(0), $result($bridge->outcome(0)['payload']['result'])));

        expect(fn () => $this->driver->run([static fn () => 1]))
            ->toThrow(RuntimeException::class, 'Concurrency::run() got back a result that it could not read.')
            ->and(CountsWaking::$woken)->toBe(0);
    })->with([
        'a plain result' => [fn () => 42],
        'an envelope with another payload' => [fn (array $envelope) => ['payload' => base64_encode(serialize(new CountsWaking))] + $envelope],
        'an envelope with another check' => [fn () => ['payload' => base64_encode(serialize(new CountsWaking)), 'check' => str_repeat('0', 64)]],
        'an envelope of another run' => [function () {
            $payload = base64_encode(serialize(['successful' => true, 'result' => new CountsWaking]));

            return ['payload' => $payload, 'check' => hash_hmac('sha256', $payload, random_bytes(32))];
        }],
    ]);

    it('throws when the results of two closures come back swapped', function () {
        $this->bridge->script(...array_map(
            fn (int $task) => fn (TaskRunningBridge $bridge) => finishedEvent($bridge->dispatched($task), $bridge->outcome(1 - $task)['payload']['result']),
            [0, 1],
        ));

        expect(fn () => $this->driver->run([static fn () => 1, static fn () => 2]))
            ->toThrow(RuntimeException::class, 'Concurrency::run() got back a result that it could not read.');
    });
});

describe('defer()', function () {
    it('dispatches each closure as a task with no deadline, waits for none, and returns at once', function () {
        $callback = $this->driver->defer([
            static fn () => NotingJob::$noted[] = 'a',
            static fn (Repository $config) => NotingJob::$noted[] = $config->get('app.name'),
        ]);

        expect($callback)->toBeInstanceOf(DeferredCallback::class)
            ->and(app(DeferredCallbackCollection::class)->count())->toBe(0)
            ->and(array_filter($this->bridge->callsTo('AsyncTask.Dispatch'), fn (array $call) => isset($call['params']['timeout'])))->toBe([])
            ->and(NotingJob::$noted)->toBe([])
            ->and($this->bridge->outcome(0)['payload']['result'])->toBeNull()
            ->and($this->bridge->outcome(1)['payload']['result'])->toBeNull()
            ->and(NotingJob::$noted)->toBe(['a', 'Test App']);
    });

    it('takes one closure as a list of one, also in a job', function () {
        NativeComponent::restoreActive(null);

        $closure = static fn () => NotingJob::$noted[] = 'alone';

        Lane::background(fn () => $this->driver->defer($closure));
        $this->bridge->outcome(0);

        expect(NotingJob::$noted)->toBe(['alone']);
    });

    it('reports what is thrown where the closure runs, and its task ends as finished', function (Closure $closure) {
        Exceptions::fake();

        $this->driver->defer($closure());

        expect($this->bridge->outcome(0)['event'])->toBe(AsyncTaskFinished::class);

        Exceptions::assertReported(UnauthorizedException::class);
    })->with([
        'by the closure' => [function () {
            return static fn () => throw new UnauthorizedException('Not yours.');
        }],
        'as the closure is read back' => [fn () => with(new ThrowsWaking, fn ($held) => static fn () => $held)],
    ]);

    it('throws when the dispatch of a task is refused, and starts no task after that one', function () {
        $this->bridge->respondTo('AsyncTask.Dispatch', ['success' => false]);
        $log = ini_set('error_log', '/dev/null');

        expect(fn () => $this->driver->defer([static fn () => 1, static fn () => 2]))
            ->toThrow(RuntimeException::class, 'Concurrency::defer() could not start its closures as async tasks: The async task could not be started')
            ->and(dispatched($this->bridge, 'id'))->toHaveCount(1);

        ini_set('error_log', $log);
    });
});

describe('what run() and defer() refuse', function () {
    it('is refused before any task starts', function (string $method, bool $faked, Closure $refused, string $message) {
        $fake = $faked ? AsyncTask::fake() : null;
        $this->screen->held = fopen('php://memory', 'r');

        expect(fn () => $this->driver->{$method}(['fine' => static fn () => NotingJob::$noted[] = 'ran', 'report' => $refused->call($this)]))
            ->toThrow(InvalidArgumentException::class, sprintf($message, "Concurrency::{$method}()"))
            ->and($this->bridge->callsTo('AsyncTask.Dispatch'))->toBe([])
            ->and($fake?->count())->toBe($faked ? 0 : null)
            ->and(NotingJob::$noted)->toBe([]);
    })->with(['run', 'defer'])->with([
        'a value that is no closure' => [false, fn () => 'Order::count()', '%s expects closures, and [report] is string.'],
        'a resource in $this' => [false, fn () => $this->screen->readsAProperty(), '%s cannot send [report] to an async task: $this holds a resource'],
        'a container in a variable, under the fake' => [true, fn () => with(app('db'), fn ($db) => static fn () => $db), "%s cannot send [report] to an async task: \$db->app is Laravel's container"],
        'what serialize() refuses' => [false, fn () => with((static fn () => yield 1)(), fn ($rows) => static fn () => $rows), "%s cannot send [report] to an async task: Serialization of 'Generator' is not allowed. What the work takes along"],
    ]);
});

describe('a closure that uses $this', function () {
    it('runs on a copy of the object, for real and under the fake', function (bool $faked, Closure $closure, mixed $expected) {
        $faked && AsyncTask::fake();

        expect($this->driver->run([$closure->call($this)]))->toBe([$expected]);
    })->with(['for real' => false, 'under the fake' => true])->with([
        'with a service that the container gives it' => [function () {
            return (fn (Repository $config) => $config->get('app.name').' '.$this->title)->bindTo($this->screen, WorkScreen::class);
        }, 'Test App Sales'],
        'as $this->method(...)' => [fn () => $this->screen->callable('private'), 'Sales 4'],
        'in a nested function only' => [fn () => $this->screen->usesThisInsideOnly(), [4, 8]],
        'for a static:: that a subclass inherited' => [function () {
            return (fn () => static::label())->bindTo($this->screen, WorkBaseScreen::class);
        }, 'work'],
        'of an object that is no screen' => [fn () => (new Reporter('weekly'))->reads(), 'weekly of the parent'],
    ]);

    it('changes only its own copy when it assigns, for real and under the fake', function (bool $faked, Closure $object) {
        $faked && AsyncTask::fake();
        $object = $object->call($this);

        $assigns = fn () => $this->title = 'new';
        $reads = fn () => $this->title;

        expect($this->driver->run([$assigns->bindTo($object), $reads->bindTo($object)]))->toBe(['new', 'Sales'])
            ->and($object->title)->toBe('Sales');
    })->with(['for real' => false, 'under the fake' => true])->with([
        'a screen' => [fn () => $this->screen],
        'an object that is no screen' => [fn () => new ReportRecord(['title' => 'Sales'])],
    ]);

    it('takes none of what the framework keeps on the screen along, whichever way it gets at it', function (Closure $closure) {
        $other = new OtherWorkScreen;
        $other->held = fopen('php://memory', 'r');
        (fn () => $this->stack = [['component' => $other, 'uri' => '/', 'params' => []]])->call((fn () => $this->nativeRouter)->call($this->screen));

        $this->driver->defer($closure->call($this));

        expect(AsyncTaskTransport::readPayload($this->bridge->dispatched(0)))
            ->toContain(WorkScreen::class)->not->toContain(OtherWorkScreen::class)->not->toContain(NativeRouter::class);
    })->with([
        'as its $this' => [fn () => $this->screen->readsAProperty()],
        'as a captured variable' => [function () {
            $screen = $this->screen;

            return static fn () => $screen->title;
        }],
        'in a service' => [function () {
            $reporter = new Reporter('weekly', $this->screen);

            return static fn () => $reporter->source()->title;
        }],
    ]);

    it('throws for what would be lost on the copy, for real and under the fake', function (bool $faked, string $method) {
        $faked && AsyncTask::fake();
        $lost = fn () => $this->{$method}('told');

        expect(fn () => $this->driver->run([$lost->bindTo($this->screen)]))
            ->toThrow(LogicException::class, "{$method}() cannot run here. The work of an async task runs on a copy of the screen, which reaches no other screen.");
    })->with(['for real' => false, 'under the fake' => true])->with(['navigate', 'dispatch']);

    it('runs on a copy in defer() too', function () {
        $assigns = fn () => NotingJob::$noted[] = $this->title = 'new';

        $this->driver->defer($assigns->bindTo($this->screen));
        $this->bridge->outcome(0);

        expect(NotingJob::$noted)->toBe(['new'])
            ->and($this->screen->title)->toBe('Sales');
    });
});

describe('where run() cannot wait', function () {
    $notMain = "Concurrency::run() was called in a job, an async task or a web view inside a screen, and none of those can wait for async tasks. Call Concurrency::driver('sync')->run() there, and the closures run one after another.";

    it('throws in the words of Concurrency, and starts no task', function (string $env, Closure $call, string $message) {
        NativeComponent::restoreActive(null);
        $this->app['env'] = $env;

        expect(fn () => $call(fn () => $this->driver->run([static fn () => 1])))->toThrow(RuntimeException::class, $message)
            ->and($this->bridge->callsTo('AsyncTask.Dispatch'))->toBe([]);
    })->with([
        'a job' => ['local', fn (Closure $run) => Lane::background($run), $notMain],
        'the PHP of a web view inside a screen' => ['local', function (Closure $run) {
            Lane::dedicateToWebView();
            $run();
        }, $notMain],
        'a PHP with no native screen' => ['local', fn (Closure $run) => $run(), "Concurrency::run() waits for async tasks, and only a native screen can do that. No screen is running here. Call Concurrency::driver('sync')->run(), and the closures run one after another."],
        'a test without AsyncTask::fake()' => ['testing', fn (Closure $run) => $run(), 'Concurrency::run() runs each closure as an async task, and nothing runs async tasks in a test. Call AsyncTask::fake() first, and the closures run one after another in the test.'],
    ]);

    it('throws so inside an async task, also inside a closure of its own', function () use ($notMain) {
        $nested = static fn () => (new AsyncTaskDriver)->run([]);

        expect(fn () => $this->driver->run([$nested]))->toThrow(RuntimeException::class, $notMain);
    });

    it('runs the closures under AsyncTask::fake(), as nothing has to be waited for', function () {
        AsyncTask::fake();

        expect(Lane::background(fn () => $this->driver->run([static fn () => 1])))->toBe([1]);
    });
});
