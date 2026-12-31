<?php

use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native as ClosureSerializer;
use Native\Mobile\AsyncTask;
use Native\Mobile\Edge\ComponentRegistry;
use Native\Mobile\Edge\ElementRegistry;
use Native\Mobile\Edge\Elements\TextInput;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\PendingAsyncTask;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\ThisCopy;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;
use Tests\Fixtures\Edge\BadgeChild;
use Tests\Fixtures\Edge\NestedHostScreen;
use Tests\Fixtures\Edge\OtherWorkScreen;
use Tests\Fixtures\Edge\UserCardChild;
use Tests\Fixtures\Edge\WorkBaseScreen;
use Tests\Fixtures\Edge\WorkScreen;
use Tests\Fixtures\Reporter;
use Tests\Fixtures\ReportRecord;

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);
});

afterEach(function () {
    NativeComponent::restoreActive(null);
    FakeBridge::disable();
    emptyAsyncSpool();
});

/** Laravel's own provider of the hook, under a name that no test has loaded. */
class LateQueueServiceProvider extends QueueServiceProvider {}

/** A screen of an app that has Laravel serialize its models. */
class SerializesModelsScreen extends WorkScreen
{
    use SerializesModels;
}

/** A screen of an app that declares a property of the framework again, and so has it as its own. */
class OwnBarScreen extends WorkScreen
{
    protected bool $hidesNavBar = false;
}

/** The component a test harness drives, as a handler of it has it in $this. */
function driven(string $class, array $params = [], array $data = []): NativeComponent
{
    return Native::test($class, $params, $data)->instance();
}

/** A screen that was opened, set and drawn the way a user would have it. */
function workScreen(): WorkScreen
{
    $screen = driven(WorkScreen::class, ['report' => 'weekly'], ['month' => 'October']);
    $screen->open('Acme', 'set by the screen')->filterBy('paid')->setQuery(['range' => '30d']);
    $screen->dynamic = 'set on the object';

    return $screen;
}

/** The screen, on top of the other one on the stack of a router. */
function onTop(WorkScreen $other, WorkScreen $screen): WorkScreen
{
    $router = new NativeRouter;
    $screen->setRouter($router);

    (fn () => $this->stack = array_map(fn ($screen) => ['component' => $screen, 'uri' => '/', 'params' => []], [$other, $screen]))->call($router);

    return $screen;
}

/** The screen, on top of one that holds what no task could take along. */
function onTopOfAnother(WorkScreen $screen): WorkScreen
{
    $other = new OtherWorkScreen;
    $other->held = fopen('php://memory', 'r');

    return onTop($other, $screen);
}

/** The work, as a handler of the screen would have it, or a method that its class got from a parent. */
function writtenIn(object $screen, Closure $work, ?string $class = null): Closure
{
    return $work->bindTo($screen, $class ?? $screen::class);
}

/** The work of a task, as it was written for the PHP which runs it. */
function handedOver(PendingAsyncTask $task): string
{
    asyncBridge();
    $task->start();

    return AsyncTaskTransport::readPayload($task->getId());
}

/** What the runner tells of a task that it ran, in a real round trip. */
function outcomeElsewhere(PendingAsyncTask $task): array
{
    $bridge = asyncBridge();
    $task->start();

    Artisan::call('native:async:run', ['--id' => $task->getId()]);

    return $bridge->callsTo('AsyncTask.Complete')[0]['params'];
}

/** What the work of a task answers in a real round trip. */
function ranElsewhere(PendingAsyncTask $task): mixed
{
    $outcome = outcomeElsewhere($task);

    expect($outcome['event'])->toBe(AsyncTaskFinished::class, $outcome['payload']['message'] ?? '');

    return $outcome['payload']['result'];
}

/** What the work of a task answers under the fake. */
function ranUnderTheFake(PendingAsyncTask $task): mixed
{
    AsyncTask::fake();
    $answer = null;

    $task->finished(function (mixed $result) use (&$answer) {
        $answer = $result;
    })->failed(fn (Throwable $e) => throw $e)->start();

    AsyncTask::clearFake();

    return $answer;
}

dataset('both ways', [
    'on a real round trip' => [fn (PendingAsyncTask $task) => ranElsewhere($task)],
    'under the fake' => [fn (PendingAsyncTask $task) => ranUnderTheFake($task)],
]);

dataset('what a screen has', [
    'a property' => [fn () => $this->title, 'Sales'],
    'a private method' => [fn () => $this->priced(10), 40],
    'a private property of a parent' => [fn () => $this->secret, 'set by the screen', WorkBaseScreen::class],
    'a readonly property of a parent' => [fn () => $this->tenant, 'Acme'],
    'a property of a trait' => [fn () => $this->filter, 'paid'],
    'a computed property' => [fn () => $this->shout, 'SALES'],
    'a route param' => [fn () => $this->param('report'), 'weekly'],
    'the query' => [fn () => $this->query('range'), '30d'],
    'the navigation data' => [fn () => $this->data('month'), 'October'],
    'a dynamic property' => [fn () => $this->dynamic, 'set on the object'],
    'a property that has no value yet' => [fn () => $this->hasAValue('unset'), false],
    'parent::' => [fn () => parent::label().' '.$this->title, 'base Sales'],
    'static:: and self:: of a parent, without $this' => [fn () => static::label().' '.self::hidden(), 'work hidden', WorkBaseScreen::class],
    'a new static of a parent, without $this' => [fn () => new static instanceof self, true, WorkBaseScreen::class],
]);

dataset('wrapped work', [
    'work that takes an argument' => [function (WorkScreen $screen) {
        return writtenIn($screen, fn (int $amount) => $this->priced($amount));
    }, 12],
    'work that assigns' => [fn (WorkScreen $screen) => $screen->assigns(), 'assigned in the work'],
    'work that changes an object of the screen' => [function (WorkScreen $screen) {
        return writtenIn($screen, fn () => ++$this->held->tries);
    }, 1],
    'a $this in a nested function only' => [fn (WorkScreen $screen) => $screen->usesThisInsideOnly(), [4, 8]],
    'a method' => [fn (WorkScreen $screen) => $screen->callable('private'), 'Sales 4'],
    'a method of a parent that uses no $this' => [fn (WorkScreen $screen) => $screen->privateWithoutThis(), 'work hidden'],
    'work that uses no $this' => [fn (WorkScreen $screen) => $screen->usesNothing(), 'ran'],
]);

describe('work that uses no $this', function () {
    it('takes nothing of the screen along, and runs', function (Closure $work, string $expected) {
        $work = writtenIn(workScreen(), $work);
        $asLaravelDoes = serialize(['kind' => 'closure', 'closure' => new SerializableClosure($work)]);

        expect(handedOver(AsyncTask::dispatch($work)))->toBe($asLaravelDoes)->not->toContain('set by the screen')
            ->and(ranElsewhere(AsyncTask::dispatch($work)))->toBe($expected);
    })->with([
        'nor anything of its class' => [fn () => 'ran', 'ran'],
        'a static method of the class it was written in' => [fn () => self::label(), 'work'],
        'a $this in its text only' => [function () {
            // This comment says $this and static::label().
            return '$this';
        }, '$this'],
    ]);
});

describe('work that uses $this', function () {
    it('reads what the app keeps on the screen', function (Closure $run, Closure $work, mixed $expected, string $class = WorkScreen::class) {
        expect($run(AsyncTask::dispatch(writtenIn(workScreen(), $work, $class))))->toBe($expected);
    })->with('both ways')->with('what a screen has');

    it('finds a $this in a nested function, in a closure that the screen holds, and in itself', function (Closure $run, string $closure, mixed $expected) {
        expect($run(AsyncTask::dispatch(workScreen()->{$closure}())))->toBe($expected);
    })->with('both ways')->with([
        'in a nested function only' => ['usesThisInsideOnly', [4, 8]],
        'static:: in a nested function, without $this' => ['callsStaticInside', ['work']],
        'a private method of a parent that uses no $this' => ['privateWithoutThis', 'work hidden'],
        'a closure that the screen holds' => ['callsWhatItHolds', 'sales 8'],
        'itself, through a reference' => ['callsItself', 'Sales'],
    ]);

    it('reads past the hooks of a property, and leaves a virtual one to be computed', function () {
        if (! class_exists('Tests\Fixtures\Edge\HookedWorkScreen', false)) {
            eval('namespace Tests\Fixtures\Edge; class HookedWorkScreen extends WorkScreen {
                public string $hooked = "raw" { get => "got ".$this->hooked; set => "set ".$value; }
                public string $virtual { get => "computed from ".$this->title; }
            }');
        }

        $screen = driven('Tests\Fixtures\Edge\HookedWorkScreen');
        $screen->hooked = 'mine';
        $work = writtenIn($screen, fn () => $this->hooked.' '.$this->virtual);

        expect(ranElsewhere(AsyncTask::dispatch($work)))->toBe('got set mine computed from Sales')
            ->and($screen->hooked)->toBe('got set mine');
    })->skip(PHP_VERSION_ID < 80400, 'Property hooks came with PHP 8.4.');

    it('is dispatched as $this->method(...) too', function (Closure $run, string $method, string $expected) {
        expect($run(AsyncTask::dispatch(workScreen()->callable($method))))->toBe($expected);
    })->with('both ways')->with([
        'a public method' => ['public', 'Sales work work base'],
        'a protected method' => ['protected', 'Sales work'],
        'a private method' => ['private', 'Sales 4'],
        'one that uses no $this' => ['without $this', 'ran'],
    ]);

    it('takes the screen along as it is when the work is serialized', function () {
        $screen = workScreen();
        $task = AsyncTask::dispatch($screen->readsAProperty());

        $screen->title = 'set after dispatch()';

        expect(ranElsewhere($task))->toBe('set after dispatch()');
    });

    it('changes only the copy when the work assigns', function (Closure $run) {
        $screen = workScreen();

        expect($run(AsyncTask::dispatch($screen->assigns())))->toBe('assigned in the work')
            ->and($screen->title)->toBe('Sales');
    })->with('both ways');

    it('shares its copy with a closure and a screen that it captured', function () {
        $screen = workScreen();

        expect(ranElsewhere(AsyncTask::dispatch($screen->sharesThisWithWhatItCaptured())))->toBe('Sales!?')
            ->and($screen->title)->toBe('Sales');
    });

    it('goes along of a screen that has a serialize() of its own', function () {
        $screen = onTopOfAnother(driven(SerializesModelsScreen::class)->listens());
        $serialized = handedOver(AsyncTask::dispatch($screen->readsAProperty()));

        expect($serialized)->not->toContain(OtherWorkScreen::class)->not->toContain(NativeRouter::class)
            ->and(ranElsewhere(AsyncTask::dispatch($screen->readsAProperty())))->toBe('Sales');
    });

    it('goes through the async() of the component', function () {
        $screen = workScreen();

        expect(ranElsewhere($screen->dispatchAsync($screen->readsAProperty())))->toBe('Sales');
    });

    it('throws for what would be lost on the copy, and publishes no frame', function (string $method, array $arguments) {
        $work = writtenIn(workScreen(), fn () => $this->{$method}(...$arguments));
        $message = "{$method}() cannot run here. The work of an async task runs on a copy of the screen, which reaches no other screen. Call it in finished() instead.";
        $published = count(FakeBridge::current()->publishes);

        $outcome = outcomeElsewhere(AsyncTask::dispatch($work))['payload'];

        expect([$outcome['exceptionClass'], $outcome['message']])->toBe([LogicException::class, $message])
            ->and(FakeBridge::current()->publishes)->toHaveCount($published)
            ->and(fn () => ranUnderTheFake(AsyncTask::dispatch($work)))->toThrow(AsyncTaskException::class, $message);
    })->with([
        'navigate()' => ['navigate', ['/elsewhere']],
        'replace()' => ['replace', ['/elsewhere']],
        'back()' => ['back', []],
        'exitToWeb()' => ['exitToWeb', ['/elsewhere']],
        'dispatch()' => ['dispatch', ['told']],
        'emit()' => ['emit', ['told']],
        'setNavBar()' => ['setNavBar', [['title' => 'told']]],
        'setTabBar()' => ['setTabBar', [['hidden' => true]]],
    ]);

    it('opens a URL outside the app, as that takes no screen', function (string $method) {
        $work = writtenIn(workScreen(), fn () => [$this->{$method}('https://nativephp.com'), 'ran'][1]);

        expect(ranElsewhere(AsyncTask::dispatch($work)))->toBe('ran')
            ->and(FakeBridge::current()->callsTo('Browser.Open'))->toHaveCount(1);
    })->with(['navigate', 'replace', 'exitToWeb']);

    it('runs the code as it was written under the fake, and not the code that unserialize() would read', function () {
        AsyncTask::fake();
        $error = null;
        $work = function () {
            throw new DomainException('From '.$this->title);
        };

        AsyncTask::dispatch(writtenIn(workScreen(), $work))->failed(function (Throwable $e) use (&$error) {
            $error = $e;
        });

        expect($error->getMessage())->toBe('From Sales')
            ->and($error->originalClass())->toBe(DomainException::class);
    });

    it('is lost in a test of an app as it is on a device', function () {
        AsyncTask::fake();

        Native::test(WorkScreen::class)->call('assignInTheWork')->assertSet('title', 'Sales');
    });
});

describe('what the framework keeps on a screen', function () {
    beforeEach(function () {
        app('view')->addLocation(__DIR__.'/../Fixtures/views');
        ElementRegistry::swap('text_input', TextInput::class);
        ComponentRegistry::reset();
        ComponentRegistry::components(['user-card-child' => UserCardChild::class, 'badge-child' => BadgeChild::class]);
    });

    afterEach(fn () => ComponentRegistry::reset());

    it('stays behind', function (Closure $screen) {
        $screen = $screen();
        $work = writtenIn($screen, fn () => $this::class);

        expect(ranElsewhere(AsyncTask::dispatch($work)))->toBe($screen::class);

        $serialized = handedOver(AsyncTask::dispatch($work));

        foreach ([NativeRouter::class, OtherWorkScreen::class, BadgeChild::class, UserCardChild::class, NestedHostScreen::class, 'ValidationException'] as $class) {
            expect(str_contains($serialized, '"'.$class.'"'))->toBe($class === $screen::class);
        }
    })->with([
        'a screen the test harness drives' => fn () => driven(WorkScreen::class),
        'one that listens with a closure' => fn () => driven(WorkScreen::class)->listens(),
        'one that holds a caught exception' => function () {
            $screen = driven(WorkScreen::class);
            $caught = (fn (Closure $argument) => new RuntimeException('boom'))(fn () => 1);
            (new ReflectionProperty(NativeComponent::class, 'errorException'))->setValue($screen, $caught);

            return $screen;
        },
        'one that caught a failed validation' => fn () => driven(WorkScreen::class)->catchesAFailedValidation(),
        'one on top of another' => fn () => onTopOfAnother(driven(WorkScreen::class)),
        'one with children' => fn () => driven(NestedHostScreen::class),
        'a child of one' => fn () => iterator_to_array(driven(NestedHostScreen::class)->componentTree(), false)[1],
    ]);

    it('stays behind on every way there is to a screen, and is not looked at for a refusal', function (Closure $work, mixed $expected, bool $holdsAClosure) {
        $screen = onTopOfAnother((new WorkScreen)->open('Acme', 'set by the screen')->listens());

        if ($holdsAClosure) {
            $screen->callsWhatItHolds();
        }

        $work = $work($screen);
        $serialized = handedOver(AsyncTask::dispatch($work));

        expect(ranElsewhere(AsyncTask::dispatch($work)))->toBe($expected)
            ->and($serialized)->not->toContain(OtherWorkScreen::class)->not->toContain(NativeRouter::class)
            ->and(substr_count($serialized, 'set by the screen'))->toBe(1);
    })->with([
        'a $this' => [fn (WorkScreen $screen) => $screen->readsAProperty(), 'Sales'],
        'a closure that the work captured' => [fn (WorkScreen $screen) => $screen->callsACapturedClosure(), 'Report of Sales'],
        'a closure in an array' => [fn (WorkScreen $screen) => $screen->callsAClosureInAnArray(), 'Report of Sales'],
        'a screen that the work captured' => [function (WorkScreen $screen) {
            return static fn () => $screen->title;
        }, 'Sales'],
        'a screen in an array, and a closure of it' => [function (WorkScreen $screen) {
            $captured = [$screen, $screen->readsAProperty()];

            return static fn () => [$captured[0]->title, $captured[1]()];
        }, ['Sales', 'Sales']],
        'a screen in a service' => [function (WorkScreen $screen) {
            $reporter = new Reporter('weekly', $screen);

            return static fn () => $reporter->source()->title;
        }, 'Sales'],
        'a closure in a service' => [function (WorkScreen $screen) {
            $reporter = new Reporter('weekly', $screen->readsAProperty());

            return static fn () => $reporter->source()();
        }, 'Sales'],
        'a screen in a property of a screen' => [function (WorkScreen $screen) {
            $host = new WorkScreen;
            $host->held = $screen;

            return writtenIn($host, fn () => $this->held->title);
        }, 'Sales'],
    ])->with([
        'on which the app keeps no closure' => false,
        'on which the app keeps a closure that uses it' => true,
    ]);

    it('is not looked through by the serializer of Laravel either, where the work holds the screen itself', function (Closure $work, mixed $expected) {
        // Laravel's serializer fails on an object that declares a readonly property again.
        $other = new OtherWorkScreen;
        $other->held = new class('weekly') extends Reporter
        {
            public function __construct(protected readonly string $name) {}
        };

        expect(ranElsewhere(AsyncTask::dispatch($work(onTop($other, workScreen())))))->toBe($expected);
    })->with([
        'as its $this' => [fn (WorkScreen $screen) => $screen->readsAProperty(), 'Sales'],
        'as a captured variable' => [function (WorkScreen $screen) {
            return static fn () => $screen->title;
        }, 'Sales'],
        'as the $this of a captured closure' => [fn (WorkScreen $screen) => $screen->callsAClosureInAnArray(), 'Report of Sales'],
    ]);

    it('is what the framework declares, and not what the app declares again', function (string $class, bool $expected) {
        $screen = driven($class);
        (new ReflectionProperty($class, 'hidesNavBar'))->setValue($screen, true);

        expect(ranElsewhere(AsyncTask::dispatch(writtenIn($screen, fn () => $this->hidesNavBar))))->toBe($expected);
    })->with([
        'the one of the framework' => [WorkScreen::class, false],
        'one of the app' => [OwnBarScreen::class, true],
    ]);

    it('gets the value it was declared with where the screen arrives', function () {
        $screen = onTopOfAnother(workScreen()->listens())->catchesAFailedValidation();
        $work = writtenIn($screen, fn () => [$this->nativeRouter, $this->nativeEventClosures, $this->errorBag]);

        expect(ranElsewhere(AsyncTask::dispatch($work)))->toBe([null, [], null]);
    });
});

describe('an object that is no screen', function () {
    it('goes along as it is', function (Closure $run, string $closure, string $expected) {
        $reporter = new Reporter('weekly', fn (): string => 'made by the app');

        expect($run(AsyncTask::dispatch($reporter->{$closure}())))->toBe($expected);
    })->with('both ways')->with([
        'its properties, readonly ones of a parent among them' => ['reads', 'weekly of the parent'],
        'a method' => ['callable', 'weekly of the parent'],
    ]);

    it('goes along with what is not saved yet when it is a model', function () {
        $record = new ReportRecord(['name' => 'not saved']);

        expect(ranElsewhere(AsyncTask::dispatch($record->readsItsName())))->toBe('not saved')
            ->and(ClosureSerializer::$transformUseVariables)->not->toBeNull();
    });
});

describe('the hook of Laravel for captured variables', function () {
    it('still has its say on what the work captured, with a $this and without one', function (Closure $work) {
        $before = ClosureSerializer::$transformUseVariables;
        app('queue');
        SerializableClosure::transformUseVariablesUsing(fn (array $captured) => array_map(fn (mixed $value) => $value === 'raw' ? 'hooked' : $value, $captured));

        try {
            expect(ranElsewhere(AsyncTask::dispatch($work('raw'))))->toContain('hooked');
        } finally {
            SerializableClosure::transformUseVariablesUsing($before);
        }
    })->with([
        'with one' => [function (string $name) {
            return writtenIn(workScreen(), fn () => $name.' of '.$this->title);
        }],
        'without one' => [function (string $name) {
            return static fn () => $name;
        }],
    ]);

    it('is the same one again after a dispatch, and after one that was refused', function () {
        app('queue');
        $hook = fn (array $captured) => $captured;
        $before = ClosureSerializer::$transformUseVariables;
        SerializableClosure::transformUseVariablesUsing($hook);
        $screen = workScreen();

        handedOver(AsyncTask::dispatch($screen->readsAProperty()));
        $after = ClosureSerializer::$transformUseVariables;

        $screen->held = (static fn () => yield 'row')();
        expect(fn () => AsyncTask::dispatch($screen->readsAProperty())->start())->toThrow(InvalidArgumentException::class);
        $refused = ClosureSerializer::$transformUseVariables;

        SerializableClosure::transformUseVariablesUsing($before);

        expect($after)->toBe($hook)->and($refused)->toBe($hook);
    });

    it('is there before the work is looked through, also when nothing has loaded its provider yet', function () {
        $before = ClosureSerializer::$transformUseVariables;
        SerializableClosure::transformUseVariablesUsing(null);
        app()->addDeferredServices(['queue' => LateQueueServiceProvider::class]);
        $record = new ReportRecord;
        $record->held = app();

        try {
            expect(handedOver(AsyncTask::dispatch(static fn () => $record)))->toContain('ModelIdentifier');
        } finally {
            SerializableClosure::transformUseVariablesUsing($before);
        }
    });
});

describe('sendable()', function () {
    it('gives the closure where it arrives, bound to the copy, to a closure that wraps it', function (Closure $work, mixed $expected) {
        $screen = workScreen();
        $screen->held = (object) ['tries' => 0];
        $given = ThisCopy::sendable($work($screen));

        expect(ranElsewhere(AsyncTask::dispatch(static fn () => $given()(3))))->toBe($expected)
            ->and($screen->title)->toBe('Sales');
    })->with('wrapped work');

    it('gives the closure as it was written under the fake, bound to the copy that would arrive', function (Closure $work, mixed $expected) {
        AsyncTask::fake();
        $screen = workScreen();
        $screen->held = (object) ['tries' => 0];
        $given = ThisCopy::sendable($work($screen));

        expect(ranUnderTheFake(AsyncTask::dispatch(static fn () => $given()(3))))->toBe($expected)
            ->and([$screen->title, $screen->held->tries])->toBe(['Sales', 0]);
    })->with('wrapped work');

    it('refuses what a dispatch refuses, after the words that the caller put in front', function (Closure $held, string $reason) {
        $screen = workScreen();
        $screen->held = $held();

        expect(fn () => ThisCopy::sendable($screen->readsAProperty(), 'Not sent: '))->toThrow(InvalidArgumentException::class, "Not sent: {$reason}");
    })->with([
        'what the walk finds' => [fn () => app(), "\$this->held is Laravel's container, so the copy"],
        'what serialize() does not take' => [fn () => (static fn () => yield 'row')(), "Serialization of 'Generator' is not allowed. What the work takes along must survive serialize()."],
    ]);
});

describe('all()', function () {
    it('takes a copy of its own along for each closure', function () {
        $screen = workScreen();

        $group = AsyncTask::all(['assigned' => $screen->assigns(), 'read' => $screen->readsAProperty()]);
        $bridge = asyncBridge();
        $group->start();

        foreach ($group->ids() as $id) {
            Artisan::call('native:async:run', ['--id' => $id]);
        }

        expect(array_map(fn (array $call) => $call['params']['payload']['result'], $bridge->callsTo('AsyncTask.Complete')))
            ->toBe(['assigned in the work', 'Sales'])
            ->and($screen->title)->toBe('Sales');
    });

    it('takes a copy of its own along for each closure under the fake', function () {
        AsyncTask::fake();
        $screen = workScreen();

        expect(AsyncTask::all(['assigned' => $screen->assigns(), 'read' => $screen->readsAProperty()])->wait())
            ->toBe(['assigned' => 'assigned in the work', 'read' => 'Sales'])
            ->and($screen->title)->toBe('Sales');
    });
});
