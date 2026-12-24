<?php

use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Laravel\SerializableClosure\SerializableClosure;
use Native\Mobile\AsyncTask;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Edge\Transition;
use Native\Mobile\Events\Async\AsyncTaskFailed;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Exceptions\AsyncTaskWaitStoppedException;
use Native\Mobile\Support\AsyncTaskRegistry;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Edge\MemoTone;
use Tests\Fixtures\Edge\WorkScreen;
use Tests\Fixtures\Reporter;
use Tests\Fixtures\ReportJob;
use Tests\Fixtures\ReportRecord;
use Tests\Support\AsyncScreenDouble;

/**
 * What anything able to write to the spool could leave there: an object whose
 * magic methods run the moment unserialize() reads it.
 */
class PlantedTaskGadget
{
    public static bool $woken = false;

    public function __wakeup(): void
    {
        static::$woken = true;
    }
}

beforeEach(function () {
    // Payloads are sealed with the app key, which every app on a device has.
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);

    PlantedTaskGadget::$woken = false;
});

/** Where the spool keeps the payload of a task id. */
function payloadPath(string $id): string
{
    return AsyncTaskTransport::directory('payload').DIRECTORY_SEPARATOR.$id.'.task';
}

/** Seal a payload for a task id and spool it, as a dispatch does. */
function spoolPayload(string $id, string $payload): void
{
    $writer = (new ReflectionClass(AsyncTaskTransport::class))->getMethod('writePayload');
    $writer->setAccessible(true);
    $writer->invoke(null, $id, $payload);
}

/** Put bytes in the spool for a task id without sealing them. */
function plantPayload(string $id, string $contents): void
{
    File::ensureDirectoryExists(AsyncTaskTransport::directory('payload'));
    file_put_contents(payloadPath($id), $contents);
}

afterEach(function () {
    FakeBridge::disable();

    // Clean the spool dirs between tests.
    emptyAsyncSpool();
});

it('round-trips a payload through the temp spool and consumes it on read', function () {
    $id = (string) Str::uuid();
    $payload = serialize(['kind' => 'closure', 'secret' => 'captured-value']);

    spoolPayload($id, $payload);

    // The file on disk is encrypted, so what the closure captured isn't readable there.
    expect(file_get_contents(payloadPath($id)))->not->toContain('captured-value');

    expect(AsyncTaskTransport::readPayload($id))->toBe($payload)
        // Second read is null — readPayload deletes the file (consume-once).
        ->and(AsyncTaskTransport::readPayload($id))->toBeNull();
});

it('runs no task file that this app did not seal', function () {
    $bridge = FakeBridge::enable();
    $id = (string) Str::uuid();

    plantPayload($id, serialize(new PlantedTaskGadget));

    Artisan::call('native:async:run', ['--id' => $id]);

    $completion = $bridge->callsTo('AsyncTask.Complete')[0]['params'];

    // Never unserialized, and the run still reports an outcome for the id.
    expect(PlantedTaskGadget::$woken)->toBeFalse()
        ->and($completion['event'])->toBe(AsyncTaskFailed::class)
        ->and($completion['payload']['message'])->toContain('not sealed by this app')
        ->and(is_file(payloadPath($id)))->toBeFalse();
});

it('does not open a sealed payload under another task id', function () {
    $sealedFor = (string) Str::uuid();
    $movedTo = (string) Str::uuid();

    spoolPayload($sealedFor, serialize(['kind' => 'closure']));
    rename(payloadPath($sealedFor), payloadPath($movedTo));

    expect(AsyncTaskTransport::readPayload($movedTo))->toBeNull();
});

it('does not open something else the app key encrypted as a task', function () {
    // The app key also encrypts cookies and `encrypted` casts, which can hold
    // text a user typed. None of that may open as a task payload.
    $id = (string) Str::uuid();

    plantPayload($id, Crypt::encryptString(serialize(new PlantedTaskGadget)));

    expect(AsyncTaskTransport::readPayload($id))->toBeNull()
        ->and(PlantedTaskGadget::$woken)->toBeFalse();
});

it('looks up no file for an id that is not a task id', function () {
    // Native takes the id from any bridge call, a web view page's included,
    // and the id becomes part of a path.
    File::ensureDirectoryExists(AsyncTaskTransport::directory());
    $outside = AsyncTaskTransport::directory('outside.task');
    file_put_contents($outside, 'not a task');

    expect(AsyncTaskTransport::readPayload('../outside'))->toBeNull()
        ->and(is_file($outside))->toBeTrue();

    unlink($outside);
});

it('forgets no file for an id that is not a task id', function () {
    // A failed task's id comes back in an event, and the id becomes part of
    // a path, so forgetting its payload must not reach outside the spool.
    File::ensureDirectoryExists(AsyncTaskTransport::directory());
    $outside = AsyncTaskTransport::directory('outside.task');
    file_put_contents($outside, 'not a task');

    AsyncTaskTransport::forgetPayload('../outside');

    expect(is_file($outside))->toBeTrue();

    unlink($outside);
});

it('fails the dispatch when the app has no key to seal the task with', function () {
    config(['app.key' => null]);
    app()->forgetInstance('encrypter');

    $bridge = asyncBridge();
    $error = null;

    AsyncTask::dispatch(static fn () => 'never runs')
        ->failed(function (AsyncTaskException $e) use (&$error) {
            $error = $e;
        })
        ->start();

    expect($error)->toBeInstanceOf(AsyncTaskException::class)
        ->and($error->getMessage())->toContain('need an app key')
        ->and($bridge->callsTo('AsyncTask.Dispatch'))->toBe([])
        ->and(glob(AsyncTaskTransport::directory('payload').DIRECTORY_SEPARATOR.'*') ?: [])->toBe([]);
});

it('drains the oldest jump completion as a native event and removes it', function () {
    $dir = AsyncTaskTransport::directory('complete');
    @mkdir($dir, 0755, true);

    file_put_contents($dir.'/aaa.json', json_encode([
        'event' => AsyncTaskFinished::class,
        'payload' => ['id' => 'aaa', 'result' => 'first'],
    ]));

    $event = AsyncTaskTransport::drainJumpCompletion();

    expect($event)->toBeArray()
        ->and($event['type'])->toBe(20)
        ->and($event['event'])->toBe(AsyncTaskFinished::class)
        ->and($event['payload']['result'])->toBe('first')
        // File consumed.
        ->and(AsyncTaskTransport::drainJumpCompletion())->toBeNull();
});

it('returns null when there is no completion to drain', function () {
    expect(AsyncTaskTransport::drainJumpCompletion())->toBeNull();
});

it('stores and forgets scope metadata', function () {
    $origin = new stdClass;

    AsyncTaskRegistry::register('t1', $origin, null);
    AsyncTaskRegistry::register('t2', null, 'my-alias');

    expect(AsyncTaskRegistry::origin('t1'))->toBe($origin)
        ->and(AsyncTaskRegistry::scope('t1')['shared'])->toBeNull()
        ->and(AsyncTaskRegistry::scope('t2'))->toBe(['origin' => null, 'shared' => 'my-alias'])
        ->and(AsyncTaskRegistry::scope('missing'))->toBeNull();

    AsyncTaskRegistry::forget('t1');
    expect(AsyncTaskRegistry::scope('t1'))->toBeNull();
});

it('holds the origin screen weakly so a recycled object id cannot be mistaken for it', function () {
    $origin = new stdClass;
    AsyncTaskRegistry::register('t3', $origin, null);

    // The screen is popped and freed while the task is still running.
    unset($origin);

    expect(AsyncTaskRegistry::origin('t3'))->toBeNull()
        // The scope itself is still there — the task is in flight, it just has
        // no live component to deliver to.
        ->and(AsyncTaskRegistry::scope('t3'))->toBeArray();
});

it('drops the spooled payload when the background lane refuses the task', function () {
    // Drive the refusal through the bridge rather than skipping when one
    // exists: the Jump polyfill defines nativephp_call() in every testbench
    // boot, so a function_exists() guard here would never run at all.
    $bridge = FakeBridge::enable();
    $bridge->respondTo('AsyncTask.Dispatch', ['success' => false, 'error' => 'executor not running']);

    $id = (string) Str::uuid();

    expect(AsyncTaskTransport::dispatch($id, serialize(['kind' => 'closure'])))->toBeFalse()
        ->and(is_file(AsyncTaskTransport::directory('payload').DIRECTORY_SEPARATOR.$id.'.task'))->toBeFalse();

    FakeBridge::disable();
});

it('accepts the task when the lane reports success', function () {
    $bridge = FakeBridge::enable();
    $bridge->respondTo('AsyncTask.Dispatch', ['success' => true]);

    $id = 'accepted-'.uniqid();

    expect(AsyncTaskTransport::dispatch($id, serialize(['kind' => 'closure'])))->toBeTrue()
        // Payload stays on disk for the background runner to consume.
        ->and(is_file(AsyncTaskTransport::directory('payload').DIRECTORY_SEPARATOR.$id.'.task'))->toBeTrue();

    FakeBridge::disable();
});

it('treats an unanswered dispatch as a refusal', function () {
    // No scripted response → the polyfill returns null. A bridge that says
    // nothing hasn't accepted anything.
    FakeBridge::enable();

    $id = 'silent-'.uniqid();

    expect(AsyncTaskTransport::dispatch($id, serialize(['kind' => 'closure'])))->toBeFalse();

    FakeBridge::disable();
});

it('falls back to a failure envelope when a completion will not encode', function () {
    $encode = (new ReflectionClass(AsyncTaskTransport::class))->getMethod('encodeCompletion');
    $encode->setAccessible(true);

    // An invalid UTF-8 byte sequence — json_encode() returns false on this.
    $json = $encode->invoke(null, [
        'id' => 'x1',
        'event' => AsyncTaskFinished::class,
        'payload' => ['id' => 'x1', 'result' => "\xB1\x31"],
    ], 'x1');

    $decoded = json_decode($json, true);

    expect($decoded['event'])->toBe(AsyncTaskFailed::class)
        ->and($decoded['payload']['id'])->toBe('x1')
        ->and($decoded['payload']['message'])->toContain('could not be encoded');
});

it('drains jump completions in the order they finished, not by filename', function () {
    // Spool names are random UUIDs, so a lexicographic sort orders them
    // arbitrarily. Stage two completions where name order is the REVERSE of
    // completion order and assert the older one drains first.
    $dir = AsyncTaskTransport::directory('complete');
    File::ensureDirectoryExists($dir);

    $older = $dir.'/zzzzzzzz-0000-0000-0000-000000000000.json';
    $newer = $dir.'/aaaaaaaa-0000-0000-0000-000000000000.json';

    file_put_contents($older, json_encode(['event' => 'First', 'payload' => ['id' => 'older']]));
    file_put_contents($newer, json_encode(['event' => 'Second', 'payload' => ['id' => 'newer']]));

    touch($older, time() - 60);
    touch($newer, time());
    clearstatcache();

    // Name order would give 'aaaa…' (the NEWER one) first.
    expect(AsyncTaskTransport::drainJumpCompletion()['payload']['id'])->toBe('older')
        ->and(AsyncTaskTransport::drainJumpCompletion()['payload']['id'])->toBe('newer');
});

it('keeps the spool owner-only', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX permissions are not meaningful on Windows.');
    }

    // The payload is handed straight to unserialize() by the runner, and a task
    // subclass's constructor args are not signed the way a closure is.
    $dir = AsyncTaskTransport::directory('payload');
    File::deleteDirectory(AsyncTaskTransport::directory());
    AsyncTaskTransport::dispatch('perm-check', serialize(['kind' => 'closure']));

    clearstatcache();
    expect(fileperms($dir) & 0777)->toBe(0700);

    // ...and a directory left world-readable by an earlier run is tightened.
    chmod($dir, 0755);
    AsyncTaskTransport::dispatch('perm-check-2', serialize(['kind' => 'closure']));
    clearstatcache();
    expect(fileperms($dir) & 0777)->toBe(0700);
});

it('reports pending jump runners so the runloop does not block past a completion', function () {
    // Nothing WAKES a blocked nativephp_element_wait_event() when a completion
    // spools under Jump — a screen with no #[Poll] asks for timeout -1, so the
    // completion would sit undelivered until an unrelated tap woke the loop.
    // The polyfill clamps its wait while this returns true.
    expect(AsyncTaskTransport::hasPendingJumpRunners())->toBeFalse();

    // A spooled-but-undrained completion must keep the loop ticking even when
    // the subprocess itself has already exited.
    $dir = AsyncTaskTransport::directory('complete');
    File::ensureDirectoryExists($dir);
    file_put_contents($dir.'/pending-probe.json', json_encode([
        'event' => AsyncTaskFinished::class,
        'payload' => ['id' => 'pending-probe'],
    ]));

    expect(AsyncTaskTransport::hasPendingJumpRunners())->toBeTrue();

    AsyncTaskTransport::drainJumpCompletion();

    expect(AsyncTaskTransport::hasPendingJumpRunners())->toBeFalse();
});

it('fails a jump runner that exits without spooling a completion', function () {
    // The dev-loop failure: a parse error from a half-saved file, a fatal in
    // bootstrap, an OOM, a SIGKILL. The process is gone and nothing was
    // spooled, so dropping its entry would drop the deadline with it and
    // nothing would ever report on the task.
    $id = 'died-'.uniqid();

    $process = new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "Parse error: syntax error"); exit(255);']);
    $process->run();

    $entries = new ReflectionProperty(AsyncTaskTransport::class, 'jumpProcesses');
    $entries->setAccessible(true);
    $entries->setValue(null, [$id => [
        'process' => $process,
        'deadline' => microtime(true) + 60,
        'event' => AsyncTaskFailed::class,
        'payload' => ['id' => $id],
    ]]);

    $event = AsyncTaskTransport::drainJumpCompletion();

    expect($event)->toBeArray()
        ->and($event['event'])->toBe(AsyncTaskFailed::class)
        ->and($event['payload']['id'])->toBe($id)
        ->and($event['payload']['message'])->toContain('exit code 255')
        // The runner's own words, so the cause is visible rather than a
        // generic timeout a minute later.
        ->and($event['payload']['message'])->toContain('Parse error')
        // Entry cleared, so the failure is delivered exactly once.
        ->and($entries->getValue())->toBe([]);
});

it('leaves a jump runner that exited cleanly alone', function () {
    $id = 'clean-'.uniqid();

    $dir = AsyncTaskTransport::directory('complete');
    File::ensureDirectoryExists($dir);
    file_put_contents($dir.DIRECTORY_SEPARATOR.$id.'.json', json_encode([
        'event' => AsyncTaskFinished::class,
        'payload' => ['id' => $id, 'result' => 'DONE'],
    ]));

    $process = new Process([PHP_BINARY, '-r', 'exit(0);']);
    $process->run();

    $entries = new ReflectionProperty(AsyncTaskTransport::class, 'jumpProcesses');
    $entries->setAccessible(true);
    $entries->setValue(null, [$id => [
        'process' => $process,
        'deadline' => microtime(true) + 60,
        'event' => AsyncTaskFailed::class,
        'payload' => ['id' => $id],
    ]]);

    // Its real outcome is already spooled; no synthesized failure on top of it.
    $event = AsyncTaskTransport::drainJumpCompletion();

    expect($event['event'])->toBe(AsyncTaskFinished::class)
        ->and($event['payload']['result'])->toBe('DONE')
        ->and(AsyncTaskTransport::drainJumpCompletion())->toBeNull();
});

/**
 * A bridge that takes every dispatch, and hands out the events of its
 * script, calling a closure for its event once it is read. Then it
 * ends a loop with a shutdown, or sleeps the timeout of a wait.
 */
class WaitEventBridge extends FakeBridge
{
    /** @var list<array<string, mixed>|Closure(self): array<string, mixed>> */
    protected array $script = [];

    /** @var list<int> */
    public array $timeouts = [];

    public function __construct(protected bool $shutdownWhenDone = false)
    {
        $this->respondTo('AsyncTask.Dispatch', ['success' => true]);
        $this->answersWaits = true;
    }

    /**
     * Bind a new bridge in place of the fake of this test,
     * and answer it, for the test to script. A shutdown
     * ends a loop once its script is done, if asked.
     */
    public static function bind(bool $shutdownWhenDone = false): static
    {
        $bridge = new static($shutdownWhenDone);
        app()->instance(FakeBridge::class, $bridge);

        return $bridge;
    }

    /** @param  array<string, mixed>|Closure(self): array<string, mixed>  ...$events */
    public function script(array|Closure ...$events): static
    {
        array_push($this->script, ...$events);

        return $this;
    }

    /**
     * The id of the task which the bridge was handed in the
     * dispatch at $index, which counts from 0. A closure
     * in a script reads ids with it, once they exist.
     */
    public function dispatched(int $index): string
    {
        return dispatched($this, 'id')[$index];
    }

    public function elementWaitEvent(int $timeoutMs): ?array
    {
        $this->timeouts[] = $timeoutMs;

        if ($this->script !== []) {
            $event = array_shift($this->script);

            return $event instanceof Closure ? $event($this) : $event;
        }

        if ($this->shutdownWhenDone) {
            return ['type' => NativeComponent::EVENT_SHUTDOWN];
        }

        if ($timeoutMs < 0 || $timeoutMs > 2000) {
            throw new LogicException('The script is done, and this wait would last longer than a test may.');
        }

        usleep($timeoutMs * 1000);

        return null;
    }
}

/**
 * A screen to wait on in the loop. Its begin button
 * starts one task, the refresh one waits for two
 * more, and the third one writes that it ran.
 */
class WaitingScreen extends NativeComponent
{
    /** @var list<string> */
    public static array $log = [];

    public function render(): Element
    {
        return Column::make(
            Text::make('Begin')->onPress('begin'),
            Text::make('Refresh')->onPress('refresh'),
            Text::make('Other')->onPress('other'),
        );
    }

    public function begin(): void
    {
        AsyncTask::dispatch(static fn () => 'runs elsewhere')->finished(function (string $result) {
            static::$log[] = "other task: {$result}";
        });
    }

    public function refresh(): void
    {
        $counts = AsyncTask::all(['users' => static fn () => 1, 'orders' => static fn () => 2])->wait();

        static::$log[] = 'waited: '.json_encode($counts);
    }

    public function other(): void
    {
        static::$log[] = 'tapped other';
    }
}

/**
 * A screen that waits in mount() for the numbers it draws.
 * One which was cut short leaves the property without a
 * value, so to render this screen after that throws.
 */
class WaitingMountScreen extends NativeComponent
{
    public array $counts;

    public function mount(): void
    {
        $this->counts = AsyncTask::all(['users' => static fn () => 1])->wait();
    }

    public function render(): Element
    {
        return Column::make(Text::make("Users {$this->counts['users']}"));
    }
}

/**
 * A screen that counts its renders. Its start button runs what the test gave
 * it, and each render can send a component event, which the loop flushes.
 */
class CountingScreen extends NativeComponent
{
    public int $renders = 0;

    public bool $emits = false;

    public ?Closure $onStart = null;

    public function render(): Element
    {
        $this->renders++;

        if ($this->emits) {
            $this->dispatch('rendered');
        }

        return Column::make(Text::make('Start')->onPress('start'));
    }

    public function start(): void
    {
        ($this->onStart)($this);
    }
}

/**
 * Whether the work of a task is still in the spool.
 * Its runner reads it once a context is free, so
 * one whose work is gone does not run at all.
 */
function workIsSpooled(string $id): bool
{
    return is_file(payloadPath($id));
}

/**
 * A screen with a router, marked as the live one.
 * A device has both for any handler that runs,
 * and a wait reads the events through them.
 */
function liveScreen(): AsyncScreenDouble
{
    $screen = new AsyncScreenDouble;
    $screen->setRouter(new NativeRouter);

    NativeComponent::markActive($screen);

    return $screen;
}

/** A task class with arguments, for what a dispatch refuses in them. */
class ArgumentsTask extends AsyncTask
{
    public function handle(int $month, mixed $held): string
    {
        return 'ran';
    }
}

/**
 * What a door refuses, under the fake or not, as the developer gets it:
 * thrown, or given to failed(). Nothing was dispatched by that time.
 */
function refusedAt(Closure $door, mixed $given, bool $faked = false): InvalidArgumentException|AsyncTaskException|null
{
    $bridge = WaitEventBridge::bind();
    $fake = $faked ? AsyncTask::fake() : null;
    $screen = liveScreen();
    $refusal = null;

    try {
        $door($given, function (AsyncTaskException $e) use (&$refusal) {
            $refusal = $e;
        });
    } catch (InvalidArgumentException $e) {
        $refusal = $e;
    }

    expect($bridge->callsTo('AsyncTask.Dispatch'))->toBe([])
        ->and($fake?->count())->toBe($faked ? 0 : null);

    return $refusal;
}

function containerRefusal(string $path): string
{
    return "{$path} is Laravel's container, so the copy would take the whole application along. Copy what it needs into variables first, and resolve a service inside the work instead.";
}

function resourceRefusal(string $holder): string
{
    return "{$holder} holds a resource, such as an open file or a connection. A resource cannot leave this PHP. Open it inside the work instead.";
}

const GENERATOR_REFUSAL = "Serialization of 'Generator' is not allowed. What the work takes along must survive serialize(). Pass it plain values, and load the rest inside the work.";

describe('what a dispatch refuses', function () {
    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('is refused in the same words at every door, under the fake too, and nothing is dispatched', function (bool $faked, string $expected, string $named, Closure $door, Closure $work, string $reason) {
        $refusal = refusedAt($door, $work(new WorkScreen), $faked);

        expect($refusal)->toBeInstanceOf($expected)
            ->and($refusal->getMessage())->toBe("{$named} could not be serialized: {$reason}")
            ->and($refusal instanceof AsyncTaskException ? $refusal->originalClass() : $refusal::class)->toBe(InvalidArgumentException::class);
    })->with([
        'for real' => false,
        'under the fake' => true,
    ])->with([
        'dispatch() and start()' => [
            InvalidArgumentException::class, 'The async work',
            fn (Closure $work) => AsyncTask::dispatch($work)->start(),
        ],
        'dispatch(), let go of' => [
            AsyncTaskException::class, 'The async work',
            fn (Closure $work, Closure $failed) => AsyncTask::dispatch($work)->failed($failed),
        ],
        'the async() of a component' => [
            InvalidArgumentException::class, 'The async work',
            fn (Closure $work) => (new WorkScreen)->dispatchAsync($work)->start(),
        ],
        'all() and start()' => [
            InvalidArgumentException::class, 'The async work under [orders]',
            fn (Closure $work) => AsyncTask::all(['users' => fn () => 1, 'orders' => $work])->start(),
        ],
        'all() and wait()' => [
            InvalidArgumentException::class, 'The async work under [orders]',
            fn (Closure $work) => AsyncTask::all(['users' => fn () => 1, 'orders' => $work])->wait(),
        ],
        'all(), let go of' => [
            AsyncTaskException::class, 'The async work under [orders]',
            fn (Closure $work, Closure $failed) => AsyncTask::all(['users' => fn () => 1, 'orders' => $work])->failed($failed),
        ],
        'the first closure of all()' => [
            InvalidArgumentException::class, 'The async work under [users]',
            fn (Closure $work) => AsyncTask::all(['users' => $work, 'orders' => fn () => 1])->start(),
        ],
    ])->with([
        'an open file that the work captured' => [function () {
            $held = fopen('php://memory', 'r');

            return static fn () => $held;
        }, resourceRefusal('The captured variable $held')],
        'a Generator that the work captured' => [function () {
            $held = (static fn () => yield 'row')();

            return static fn () => $held;
        }, GENERATOR_REFUSAL],
        "Laravel's container in \$this" => [
            fn (WorkScreen $screen) => tap($screen, fn () => $screen->held = ['app' => app()])->readsAProperty(),
            containerRefusal("\$this->held['app']"),
        ],
    ]);

    it('is refused for the arguments of a task class, under the fake too', function (bool $faked, string $expected, Closure $door, Closure $hold, string $reason) {
        $refusal = refusedAt($door, $hold(), $faked);

        expect($refusal)->toBeInstanceOf($expected)
            ->and($refusal->getMessage())->toBe('The async work could not be serialized: '.$reason);
    })->with([
        'for real' => false,
        'under the fake' => true,
    ])->with([
        'start()' => [InvalidArgumentException::class, fn (mixed $held) => ArgumentsTask::dispatch(1, $held)->start()],
        'let go of' => [AsyncTaskException::class, fn (mixed $held, Closure $failed) => ArgumentsTask::dispatch(1, $held)->failed($failed)],
    ])->with([
        'an open file' => [fn () => fopen('php://memory', 'r'), resourceRefusal('Argument 2 of ArgumentsTask::dispatch()')],
        'a Generator' => [fn () => (static fn () => yield 'row')(), GENERATOR_REFUSAL],
        "Laravel's container" => [fn () => app(), containerRefusal('Argument 2 of ArgumentsTask::dispatch()')],
        'an object with the container' => [fn () => new Reporter('weekly', ['app' => app()]), containerRefusal("Argument 2 of ArgumentsTask::dispatch()->source['app']")],
    ]);

    it('is refused wherever the work or its $this holds it, by its path', function (Closure $work, string $reason) {
        $refusal = refusedAt(fn (Closure $work) => AsyncTask::dispatch($work)->start(), $work(new WorkScreen));

        expect($refusal?->getMessage())->toStartWith('The async work could not be serialized: '.$reason);
    })->with([
        'the record of a job in $this' => [
            fn () => (new ReportJob)->setJob(new SyncJob(app(), '{}', 'sync', 'default'))->reads(),
            containerRefusal('$this->job->container'),
        ],
        'a container that a captured variable holds' => [function () {
            $service = (object) ['app' => app()];

            return static fn () => $service;
        }, containerRefusal('$service->app')],
        'a container in the $this of a captured closure' => [function (WorkScreen $screen) {
            $screen->held = app();
            $load = $screen->readsAProperty();

            return static fn () => $load();
        }, containerRefusal('$load\'s $this->held')],
        'a container captured by a closure in $this' => [function (WorkScreen $screen) {
            $app = app();
            $screen->held = static fn () => $app;

            return $screen->readsAProperty();
        }, containerRefusal('$this->held\'s $app')],
        'a container in the screen of a service' => [function (WorkScreen $screen) {
            $screen->held = app();
            $reporter = new Reporter('weekly', $screen);

            return static fn () => $reporter->source();
        }, containerRefusal('$reporter->source->held')],
        'a container past a resource' => [function (WorkScreen $screen) {
            $screen->held = [fopen('php://memory', 'r'), app()];

            return $screen->readsAProperty();
        }, containerRefusal('$this->held[1]')],
        'a container in a closure that was wrapped already' => [function () {
            $app = app();
            $load = SerializableClosure::unsigned(static fn () => $app);

            return static fn () => $load;
        }, containerRefusal('$load\'s $app')],
        'a resource in $this' => [
            fn (WorkScreen $screen) => tap($screen, fn () => $screen->held = fopen('php://memory', 'r'))->readsAProperty(),
            '$this holds a resource, such as an open file or a connection. Work that uses $this takes the whole object along. Copy what it needs into variables first.',
        ],
        'a resource in two captured variables' => [function () {
            $first = fopen('php://memory', 'r');
            $second = fopen('php://memory', 'r');

            return static fn () => [$first, $second];
        }, resourceRefusal('The captured variable $first')],
        'a closed resource' => [function () {
            $closed = tap(fopen('php://memory', 'r'), fclose(...));

            return static fn () => $closed;
        }, resourceRefusal('The captured variable $closed')],
        'a resource in the $this of a captured closure' => [function (WorkScreen $screen) {
            $screen->held = fopen('php://memory', 'r');
            $load = $screen->readsAProperty();

            return static fn () => $load();
        }, resourceRefusal('The captured variable $load')],
        'a $this of an anonymous class' => [
            fn () => (new class extends WorkScreen {})->readsAProperty(),
            "Serialization of 'Tests\Fixtures\Edge\WorkScreen@anonymous' is not allowed. What the work takes along must survive serialize().",
        ],
        'the static:: of an anonymous class' => [
            fn () => (new class extends WorkScreen {})->callsStaticInside(),
            "Serialization of 'Tests\Fixtures\Edge\WorkScreen@anonymous' is not allowed. What the work takes along must survive serialize().",
        ],
    ]);

    it('is refused for a closure in a property with that type, in words of the version of the serializer', function () {
        $screen = new WorkScreen;
        $screen->typed = fn () => 1;

        expect(fn () => AsyncTask::dispatch($screen->readsAProperty())->start())
            ->toThrow(InvalidArgumentException::class, 'What the work takes along must survive serialize().');
    });

    it('does not look into a captured model, as that goes along by its identifier', function () {
        $bridge = asyncBridge();
        $record = new ReportRecord;
        $record->held = app();

        AsyncTask::dispatch(static fn () => $record);

        expect($bridge->callsTo('AsyncTask.Dispatch'))->toHaveCount(1);
    });

    it('lets work of an anonymous class through that needs neither the class nor $this', function () {
        $bridge = asyncBridge();

        AsyncTask::dispatch((new class extends WorkScreen {})->usesNothing());

        expect($bridge->callsTo('AsyncTask.Dispatch'))->toHaveCount(1);
    });

    it('does not look at a static variable that the work declares, as that does not go along', function () {
        $bridge = asyncBridge();
        $work = static function () {
            static $file;

            return get_resource_type($file ??= fopen('php://memory', 'r'));
        };

        $work();
        AsyncTask::dispatch($work);

        expect($bridge->callsTo('AsyncTask.Dispatch'))->toHaveCount(1);
    });

    it('lets captures without a resource through, objects that hold each other among them', function () {
        $bridge = asyncBridge();
        $parent = new stdClass;
        $parent->child = new stdClass;
        $parent->child->parent = $parent;
        $when = new DateTimeImmutable('2026-10-10');

        AsyncTask::dispatch(static fn () => [$parent->child->parent === $parent, $when->format('Y'), MemoTone::Calm->value]);

        expect($bridge->callsTo('AsyncTask.Dispatch'))->toHaveCount(1);
    });
});

describe('AsyncTask::all() through the bridge', function () {
    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('drops the tasks that have not started at its first failure, so they never run, and the outcome of one that started', function () {
        asyncBridge();
        $screen = new AsyncScreenDouble;
        NativeComponent::markActive($screen);
        $failures = [];
        $finished = false;

        $group = AsyncTask::all(array_fill(0, 6, static fn () => 'runs elsewhere'))
            ->finished(function () use (&$finished) {
                $finished = true;
            })
            ->failed(function (AsyncTaskException $e) use (&$failures) {
                $failures[] = $e->getMessage();
            });
        $group->start();
        $ids = array_values($group->ids());

        // Four background contexts start the first
        // four tasks, as a device does, and the
        // other two wait for one to be free.
        foreach (array_slice($ids, 0, 4) as $id) {
            AsyncTaskTransport::readPayload($id);
        }

        $screen->fireEvent(failedEvent($ids[0], 'The first failed.'));

        // The task that started finishes
        // after the failure, and that
        // outcome is dropped then.
        $screen->fireEvent(finishedEvent($ids[1], 'late'));

        expect($failures)->toBe(['The first failed.'])
            ->and($finished)->toBeFalse()
            ->and(workIsSpooled($ids[4]))->toBeFalse()
            ->and(workIsSpooled($ids[5]))->toBeFalse()
            ->and(AsyncTaskTransport::readPayload($ids[4]))->toBeNull();
    });

    it('hands each task the deadline of the group, and starts them in the order of the keys', function () {
        $bridge = asyncBridge();

        $group = AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])->timeout(30);
        $group->start();

        expect(dispatched($bridge, 'timeout'))->toBe([30, 30])
            ->and(dispatched($bridge, 'id'))->toBe(array_values($group->ids()))
            ->and(array_keys($group->ids()))->toBe(['a', 'b']);
    });

    it('fails the group when a task is refused, and the tasks after it never start', function () {
        $dispatched = 0;
        $bridge = FakeBridge::enable()->respondTo('AsyncTask.Dispatch', function () use (&$dispatched) {
            return ['success' => ++$dispatched === 1];
        });
        $failures = [];

        AsyncTask::all([static fn () => 1, static fn () => 2, static fn () => 3])
            ->failed(function (AsyncTaskException $e) use (&$failures) {
                $failures[] = $e->getMessage();
            });

        expect($failures)->toBe(['The async task could not be started — the background lane is not available.'])
            ->and($bridge->callsTo('AsyncTask.Dispatch'))->toHaveCount(2);
    });
});

describe('wait() on the events of the screens', function () {
    beforeEach(function () {
        $this->screen = liveScreen();
        $this->router = NativeComponent::activeRouter();
    });

    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('takes the outcomes of its tasks, runs finished() inside the wait, and gives the results in the order of the keys', function () {
        $bridge = WaitEventBridge::bind()->script(
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(1), ['open' => 2]),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(0), 5),
        );
        $order = [];

        $results = AsyncTask::all(['users' => static fn () => 'runs elsewhere', 'orders' => static fn () => 'runs elsewhere'])
            ->timeout(30)
            ->finished(function (array $results) use (&$order) {
                $order[] = $results;
            })
            ->wait();

        $order[] = 'returned';

        expect($results)->toBe(['users' => 5, 'orders' => ['open' => 2]])
            ->and($order)->toBe([['users' => 5, 'orders' => ['open' => 2]], 'returned'])
            ->and($bridge->timeouts[0])->toBeGreaterThan(30_900)->toBeLessThanOrEqual(31_000)
            ->and(AsyncTaskRegistry::scope($bridge->dispatched(0)))->toBeNull()
            ->and(AsyncTaskRegistry::scope($bridge->dispatched(1)))->toBeNull()
            ->and(AsyncTaskRegistry::takeGroupTask($bridge->dispatched(0)))->toBeFalse();
    });

    it('sets a tap and the outcome of another task aside, in the order they came, and runs neither', function () {
        $other = null;
        $bridge = WaitEventBridge::bind();

        AsyncTask::dispatch(static fn () => 'runs elsewhere')->finished(function ($result) use (&$other) {
            $other = $result;
        });

        $bridge->script(
            tapEvent('other'),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(0), 'done'),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(1), 1),
        );

        $results = AsyncTask::all(['a' => static fn () => 1])->wait();

        expect($results)->toBe(['a' => 1])
            ->and($other)->toBeNull()
            ->and($this->router->takeCarriedEvent())->toBe(tapEvent('other'))
            ->and($this->router->takeCarriedEvent())->toBe(finishedEvent($bridge->dispatched(0), 'done'))
            ->and($this->router->takeCarriedEvent())->toBeNull();
    });

    it('takes outcomes that were set aside before it began, and leaves the rest', function () {
        $bridge = WaitEventBridge::bind();
        $group = AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2]);
        $group->start();

        $this->router->putBack(finishedEvent($group->ids()['a'], 1), tapEvent('other'));
        $bridge->script(finishedEvent($group->ids()['b'], 2));

        expect($group->wait())->toBe(['a' => 1, 'b' => 2])
            ->and($this->router->takeCarriedEvent())->toBe(tapEvent('other'))
            ->and($this->router->takeCarriedEvent())->toBeNull();
    });

    it('gives the results of a group that another screen started, and runs finished() for that screen', function () {
        $bridge = WaitEventBridge::bind();
        $group = AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])->timeout(1)->finished(function (array $results) {
            $this->result = $results;
        });
        $group->start();

        $current = liveScreen();
        $bridge->script(finishedEvent($group->ids()['a'], 1), finishedEvent($group->ids()['b'], 2));

        expect($group->wait())->toBe(['a' => 1, 'b' => 2])
            ->and($this->screen->result)->toBe(['a' => 1, 'b' => 2])
            ->and($current->result)->toBeNull();
    });

    it('gives the results that came in while another screen was up, through the loop or through the wait there', function () {
        $bridge = WaitEventBridge::bind();
        $start = fn () => tap(AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])->timeout(1)->finished(function (array $results) {
            $this->result = $results;
        }))->start();

        $settled = $start();
        $halfway = $start();
        $current = liveScreen();

        $current->fireEvent(finishedEvent($settled->ids()['a'], 1));
        $current->fireEvent(finishedEvent($settled->ids()['b'], 2));
        $current->fireEvent(finishedEvent($halfway->ids()['b'], 2));

        expect($settled->wait())->toBe(['a' => 1, 'b' => 2])
            ->and($this->screen->result)->toBeNull()
            ->and($current->result)->toBeNull();

        $bridge->script(finishedEvent($halfway->ids()['a'], 1));

        expect($halfway->wait())->toBe(['a' => 1, 'b' => 2])
            ->and($this->screen->result)->toBe(['a' => 1, 'b' => 2])
            ->and($current->result)->toBeNull();
    });

    it('throws the failure that failed() never got, as its screen was covered by then', function () {
        WaitEventBridge::bind();
        $group = AsyncTask::all(['a' => static fn () => 1])->timeout(1)->failed(function (AsyncTaskException $e) {
            $this->error = $e->getMessage();
        });
        $group->start();

        $current = liveScreen();
        $current->fireEvent(failedEvent($group->ids()['a'], 'No network.'));

        expect(fn () => $group->wait())->toThrow(AsyncTaskException::class, 'No network.')
            ->and($this->screen->error)->toBeNull()
            ->and($current->error)->toBeNull();
    });

    it('gives the outcome again once the loop has delivered it, and runs finished() once', function () {
        $bridge = WaitEventBridge::bind();
        $finished = 0;

        $group = AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])->finished(function () use (&$finished) {
            $finished++;
        });
        $group->start();

        $this->screen->fireEvent(finishedEvent($group->ids()['a'], 1));
        $this->screen->fireEvent(finishedEvent($group->ids()['b'], 2));

        expect($group->wait())->toBe(['a' => 1, 'b' => 2])
            ->and($finished)->toBe(1)
            ->and($bridge->timeouts)->toBe([])
            ->and(AsyncTaskRegistry::takeGroupTask($group->ids()['a']))->toBeFalse();
    });

    it('waits only for the tasks the loop has not delivered yet', function () {
        $bridge = WaitEventBridge::bind();
        $group = AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2]);
        $group->start();

        $this->screen->fireEvent(finishedEvent($group->ids()['a'], 1));
        $bridge->script(finishedEvent($group->ids()['b'], 2));

        expect($group->wait())->toBe(['a' => 1, 'b' => 2])
            ->and($bridge->timeouts)->toHaveCount(1);
    });

    it('fails at once, with what start() threw, for a group that could not start', function () {
        $bridge = WaitEventBridge::bind();
        $lines = (static fn () => yield 'row')();
        $group = AsyncTask::all(['users' => static fn () => 1, 'orders' => static fn () => $lines])->timeout(1);

        expect(fn () => $group->start())->toThrow(InvalidArgumentException::class, 'The async work under [orders]')
            ->and(fn () => $group->wait())->toThrow(InvalidArgumentException::class, 'The async work under [orders]')
            ->and($bridge->timeouts)->toBe([]);
    });

    it('fails at once, with what a first wait threw, when that one was stopped', function () {
        $bridge = WaitEventBridge::bind()->script(['type' => NativeComponent::EVENT_SHUTDOWN]);
        $group = AsyncTask::all(['a' => static fn () => 1])->timeout(1);

        expect(fn () => $group->wait())->toThrow(AsyncTaskWaitStoppedException::class)
            ->and(fn () => $group->wait())->toThrow(AsyncTaskWaitStoppedException::class)
            ->and($bridge->timeouts)->toHaveCount(1);
    });

    it('gives back null after the loop gave failed() the failure, and throws it without failed()', function () {
        WaitEventBridge::bind();

        $handled = AsyncTask::all(['a' => static fn () => 1])->failed(fn () => null);
        $handled->start();
        $this->screen->fireEvent(failedEvent($handled->ids()['a'], 'No network.'));

        $thrown = AsyncTask::all(['a' => static fn () => 1]);
        $thrown->start();
        $this->screen->fireEvent(failedEvent($thrown->ids()['a'], 'No network.'));

        expect($handled->wait())->toBeNull()
            ->and(fn () => $thrown->wait())->toThrow(AsyncTaskException::class, 'No network.');
    });

    it('gives failed() the first failure, drops the work of each task with no outcome, reads no further, and gives back null', function () {
        $finished = false;
        $failures = [];
        $bridge = WaitEventBridge::bind()->script(
            fn (WaitEventBridge $bridge) => failedEvent($bridge->dispatched(1), 'The orders failed.'),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(0), 1),
        );

        $result = AsyncTask::all(['users' => static fn () => 1, 'orders' => static fn () => 2, 'more' => static fn () => 3])
            ->finished(function () use (&$finished) {
                $finished = true;
            })
            ->failed(function (AsyncTaskException $e) use (&$failures) {
                $failures[] = [$e->getMessage(), $e->originalClass()];
            })
            ->wait();

        expect($result)->toBeNull()
            ->and($failures)->toBe([['The orders failed.', 'DomainException']])
            ->and($finished)->toBeFalse()
            ->and($bridge->timeouts)->toHaveCount(1)
            ->and(workIsSpooled($bridge->dispatched(1)))->toBeFalse()
            ->and(workIsSpooled($bridge->dispatched(0)))->toBeFalse()
            ->and(workIsSpooled($bridge->dispatched(2)))->toBeFalse();
    });

    it('ends at a hot reload or a shutdown, sets that event aside for the loop, and runs no callback', function (int $type) {
        $ran = false;
        WaitEventBridge::bind()->script(tapEvent('other'), ['type' => $type]);

        $group = AsyncTask::all(['a' => static fn () => 1])
            ->finished(function () use (&$ran) {
                $ran = true;
            })
            ->failed(function () use (&$ran) {
                $ran = true;
            });

        expect(fn () => $group->wait())->toThrow(AsyncTaskWaitStoppedException::class, 'The app is closing or reloading.')
            ->and($ran)->toBeFalse()
            ->and(AsyncTaskRegistry::scope($group->ids()['a']))->toBeNull()
            ->and($this->router->takeCarriedEvent())->toBe(tapEvent('other'))
            ->and($this->router->takeCarriedEvent())->toBe(['type' => $type]);
    })->with([
        'a hot reload' => NativeComponent::EVENT_HOT_RELOAD,
        'a shutdown' => NativeComponent::EVENT_SHUTDOWN,
    ]);

    it('reads what was put back before it as it reads a new event, up to a hot reload that stopped an earlier wait', function () {
        $bridge = WaitEventBridge::bind()->script(['type' => NativeComponent::EVENT_HOT_RELOAD]);
        $group = AsyncTask::all(['a' => static fn () => 1]);
        $group->start();

        expect(fn () => AsyncTask::all([static fn () => 2])->wait())->toThrow(AsyncTaskWaitStoppedException::class);

        $this->router->putBack(finishedEvent($group->ids()['a'], 1));

        expect($group->wait())->toBe(['a' => 1])
            ->and(fn () => AsyncTask::all([static fn () => 3])->wait())->toThrow(AsyncTaskWaitStoppedException::class)
            ->and($bridge->timeouts)->toHaveCount(1)
            ->and($this->router->takeCarriedEvent())->toBe(['type' => NativeComponent::EVENT_HOT_RELOAD]);
    });

    it('fails the group with the timeout of a task a second past its deadline, and drops the work of each task left', function () {
        $failure = null;
        $bridge = WaitEventBridge::bind()->script(fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(0), 1));

        $result = AsyncTask::all(['quick' => static fn () => 1, 'slow' => static fn () => 2])
            ->timeout(1)
            ->failed(function (AsyncTaskException $e) use (&$failure) {
                $failure = $e;
            })
            ->wait();

        expect($result)->toBeNull()
            ->and($failure->getMessage())->toBe('The async task did not complete within 1 seconds.')
            ->and($failure->originalClass())->toBe('RuntimeException')
            ->and(workIsSpooled($bridge->dispatched(1)))->toBeFalse();
    });

    it('reads with no deadline for tasks that have none', function () {
        $bridge = WaitEventBridge::bind()->script(
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(0), 1),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(1), 2),
        );

        AsyncTask::all([static fn () => 1, static fn () => 2])->timeout(0)->wait();

        expect($bridge->timeouts)->toBe([-1, -1]);
    });

    it('reads the outcomes that runners of the dev machine spool, through the same events', function () {
        $ids = [(string) Str::uuid(), (string) Str::uuid()];

        File::ensureDirectoryExists(AsyncTaskTransport::directory('complete'));

        foreach ($ids as $place => $id) {
            $path = AsyncTaskTransport::directory('complete').DIRECTORY_SEPARATOR.$id.'.json';

            file_put_contents($path, json_encode(['event' => AsyncTaskFinished::class, 'payload' => ['id' => $id, 'result' => $place]]));
            touch($path, time() - 10 + $place);
        }

        expect(AsyncTaskTransport::wait($ids, 0))->toBe([$ids[0] => 0, $ids[1] => 1]);
    });
});

describe('wait() in a handler', function () {
    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('takes the outcomes of the group, and the loop then handles the tap and the other outcome it put back, in their order', function () {
        WaitingScreen::$log = [];

        WaitEventBridge::bind(shutdownWhenDone: true)->script(
            tapEvent('begin'),
            tapEvent('refresh'),
            tapEvent('other'),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(0), 'done'),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(1), 1),
            fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched(2), 2),
        );

        $screen = new WaitingScreen;
        $screen->setRouter(new NativeRouter);
        $screen->runLoop();

        expect(WaitingScreen::$log)->toBe(['waited: {"users":1,"orders":2}', 'tapped other', 'other task: done']);
    });
});

describe('wait() in a test of an app', function () {
    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('is refused at once on the fake bridge, with a message that names AsyncTask::fake()', function (Closure $wait) {
        $started = microtime(true);

        expect($wait)->toThrow(AsyncTaskException::class, 'Call AsyncTask::fake() in the test')
            ->and(microtime(true) - $started)->toBeLessThan(1.0);
    })->with([
        'in a handler' => fn () => Native::test(WaitingScreen::class)->call('refresh'),
        'in mount()' => fn () => Native::test(WaitingMountScreen::class),
        'for a group that started before it' => function () {
            asyncBridge();
            $screen = liveScreen();
            $group = AsyncTask::all([static fn () => 1])->timeout(2);
            $group->start();

            $group->wait();
        },
    ]);

    it('gives the results under AsyncTask::fake()', function () {
        AsyncTask::fake();
        WaitingScreen::$log = [];

        Native::test(WaitingScreen::class)->call('refresh');

        expect(WaitingScreen::$log)->toBe(['waited: {"users":1,"orders":2}']);
    });
});

describe('wait() that a hot reload or a shutdown stops', function () {
    afterEach(function () {
        NativeComponent::restoreActive(null);
        @unlink(storage_path('framework/.hot_restart'));
    });

    it('reports nothing and paints nothing, and the loop then acts on the event', function (string $screen, array $events, int $frames, int $type) {
        Exceptions::fake();
        $bridge = WaitEventBridge::bind()->script(...[...$events, ['type' => $type]]);

        (new NativeRouter)->start($screen);

        Exceptions::assertNothingReported();

        expect($bridge->publishes)->toHaveCount($frames)
            ->and($bridge->timeouts)->toHaveCount(count($events) + 1)
            ->and(is_file(storage_path('framework/.hot_restart')))->toBe($type === NativeComponent::EVENT_HOT_RELOAD);
    })->with([
        'in a handler' => [WaitingScreen::class, [tapEvent('refresh')], 1],
        'in a handler, after other events' => [WaitingScreen::class, [tapEvent('refresh'), tapEvent('other'), tapEvent('other')], 1],
        'in mount()' => [WaitingMountScreen::class, [], 0],
        'in mount(), after another event' => [WaitingMountScreen::class, [tapEvent('other')], 0],
    ])->with([
        'a hot reload' => NativeComponent::EVENT_HOT_RELOAD,
        'a shutdown' => NativeComponent::EVENT_SHUTDOWN,
    ]);

    it('is no error to the error screen, also when a view wrapped what the wait threw', function (Throwable $e) {
        Exceptions::fake();
        $bridge = FakeBridge::enable();

        (new AsyncScreenDouble)->renderErrorScreen($e);

        Exceptions::assertNothingReported();

        expect($bridge->publishes)->toBe([]);
    })->with([
        'as it was thrown' => fn () => new AsyncTaskWaitStoppedException,
        'in the exception of a view' => fn () => new ViewException('In a view.', 0, 1, __FILE__, __LINE__, new AsyncTaskWaitStoppedException),
    ]);

    it('survives the transition of a handler that navigated before it waited', function (int $type) {
        $bridge = WaitEventBridge::bind();
        $screen = liveScreen();
        $router = NativeComponent::activeRouter();
        (new ReflectionProperty(NativeRouter::class, 'deferredTransition'))->setValue($router, Transition::Fade);

        $bridge->script(tapEvent('other'), ['type' => $type]);

        expect(fn () => AsyncTask::all([static fn () => 1])->wait())->toThrow(AsyncTaskWaitStoppedException::class);

        $router->flushDeferredTransition();

        expect($router->takeCarriedEvent())->toBe(['type' => $type])
            ->and($router->takeCarriedEvent())->toBeNull();
    })->with([
        'a hot reload' => NativeComponent::EVENT_HOT_RELOAD,
        'a shutdown' => NativeComponent::EVENT_SHUTDOWN,
    ]);
});

describe('the renders of a group', function () {
    /**
     * Tap the start button of a screen, which runs $start. Hand the
     * loop $events, and answer how often it rendered after that.
     */
    function rendersAfter(CountingScreen $screen, Closure $start, array $events): int
    {
        WaitEventBridge::bind(shutdownWhenDone: true)->script(tapEvent('start'), ...$events);

        $screen->onStart = $start;
        $screen->setRouter(new NativeRouter);
        $screen->runLoop();

        // One for the first frame, and one for the tap.
        return $screen->renders - 2;
    }

    /** The outcomes of tasks that were dispatched as number $from up to $to. */
    function outcomesOf(int $from, int $to): array
    {
        return array_map(fn (int $index) => fn (WaitEventBridge $bridge) => finishedEvent($bridge->dispatched($index), $index), range($from, $to));
    }

    /** The failure that native posts for task $index at its deadline, as PHP handed it over. */
    function timeoutOf(int $index): Closure
    {
        return fn (WaitEventBridge $bridge) => [
            'type' => 20,
            'event' => AsyncTaskFailed::class,
            'payload' => dispatched($bridge, 'timeoutPayload')[$index],
        ];
    }

    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('renders once for a group of eight, as it finishes or as it fails', function (Closure $events) {
        $start = fn (CountingScreen $screen) => AsyncTask::all(array_fill(0, 8, static fn () => 1))->finished(fn () => null)->failed(fn () => null);

        expect(rendersAfter(new CountingScreen, $start, $events()))->toBe(1);
    })->with([
        'every task finishes' => fn () => outcomesOf(0, 7),
        'the third task fails' => fn () => [
            ...outcomesOf(0, 1),
            fn (WaitEventBridge $bridge) => failedEvent($bridge->dispatched(2), 'No network.'),
            ...outcomesOf(3, 7),
        ],
        'the third task times out, and its work ends after that' => fn () => [...outcomesOf(0, 1), timeoutOf(2), ...outcomesOf(2, 7)],
    ]);

    it('renders nothing for the late outcome of a task that timed out in a wait', function () {
        $start = function () {
            try {
                AsyncTask::all([static fn () => 1])->wait();
            } catch (AsyncTaskException) {
                // The app goes on without the results.
            }
        };

        expect(rendersAfter(new CountingScreen, $start, [timeoutOf(0), ...outcomesOf(0, 0)]))->toBe(0);
    });

    it('forgets a task that timed out once its work has ended', function () {
        rendersAfter(new CountingScreen, fn () => AsyncTask::all([static fn () => 1]), [timeoutOf(0), ...outcomesOf(0, 0)]);

        expect(AsyncTaskRegistry::takeGroupTask(app(FakeBridge::class)->dispatched(0)))->toBeFalse();
    });

    it('renders nothing for outcomes that run no callback of the app', function (Closure $start) {
        expect(rendersAfter(new CountingScreen, $start, outcomesOf(0, 1)))->toBe(0);
    })->with([
        'it has none' => fn () => AsyncTask::all([static fn () => 1, static fn () => 2]),
        'its screen is covered' => function (CountingScreen $screen) {
            $covered = liveScreen();

            AsyncTask::all([static fn () => 1, static fn () => 2])->finished(fn () => null);

            NativeComponent::markActive($screen);
        },
        'its child has gone' => fn () => AsyncTask::all([static fn () => 1, static fn () => 2])
            ->finished((fn () => fn () => null)->call(new AsyncScreenDouble)),
    ]);

    it('renders for each outcome while a component event waits to be delivered', function () {
        $screen = new CountingScreen;
        $screen->emits = true;

        expect(rendersAfter($screen, fn () => AsyncTask::all([static fn () => 1, static fn () => 2, static fn () => 3]), outcomesOf(0, 2)))->toBe(3);
    });

    it('still renders for the outcome of a single task, whatever it runs', function () {
        expect(rendersAfter(new CountingScreen, fn () => AsyncTask::dispatch(static fn () => 1), outcomesOf(0, 0)))->toBe(1);
    });
});

describe('the callbacks of a group', function () {
    afterEach(function () {
        NativeComponent::restoreActive(null);
    });

    it('runs a finished() that a child wrote against that child, as each task finishes on the screen', function () {
        asyncBridge();
        $child = new AsyncScreenDouble;
        $screen = (new AsyncScreenDouble)->withChildren($child);
        NativeComponent::markActive($screen);

        $group = AsyncTask::all(['a' => static fn () => 1, 'b' => static fn () => 2])
            ->finished((fn () => function (array $results) {
                $this->result = $results;
            })->call($child));
        $group->start();

        $screen->fireEvent(finishedEvent($group->ids()['b'], 2));
        $screen->fireEvent(finishedEvent($group->ids()['a'], 1));

        expect($child->result)->toBe(['a' => 1, 'b' => 2])
            ->and($screen->result)->toBeNull();
    });

    it('binds any other closure to the screen, for finished() and for failed()', function () {
        asyncBridge();
        $screen = new AsyncScreenDouble;
        NativeComponent::markActive($screen);

        $finished = AsyncTask::all(['a' => static fn () => 1])->finished(function (array $results) {
            $this->result = $results;
        });
        $finished->start();

        $failed = AsyncTask::all(['a' => static fn () => 1])->failed(function (AsyncTaskException $e) {
            $this->error = $e->getMessage();
        });
        $failed->start();

        $screen->fireEvent(finishedEvent($finished->ids()['a'], 1));
        $screen->fireEvent(failedEvent($failed->ids()['a'], 'kaboom'));

        expect($screen->result)->toBe(['a' => 1])
            ->and($screen->error)->toBe('kaboom');
    });
});
