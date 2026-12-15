# Concurrency

## Introduction

Laravel's `Concurrency` facade lets you run several closures at the same time and use their results once they are all done. On a server, Laravel starts a PHP process for each closure. A phone cannot do that, so inside your app NativePHP runs each closure as an async task instead.

You do not need to change or configure anything. On a device and in a Jump session this is the default driver of the facade, whatever your `concurrency` configuration file says. When the same Laravel app is deployed as a website, it keeps Laravel's own drivers there. The driver requires Laravel 11.24 or newer.

## Running Concurrent Tasks

To run closures side by side, you may pass them to the `run` method in a screen:

```php
use Illuminate\Support\Facades\Concurrency;
use Native\Mobile\Edge\NativeComponent;

class Dashboard extends NativeComponent
{
    public int $users = 0;

    public int $orders = 0;

    public function refresh(): void
    {
        [$this->users, $this->orders] = Concurrency::run([
            fn () => User::count(),
            fn () => Order::where('paid', false)->count(),
        ]);
    }
}
```

The results come back under the keys of your array, in its order. They keep their PHP types, so a closure may return a model, a collection or any other value that survives `serialize()`. You may type-hint the services that a closure needs:

```php
$totals = Concurrency::run([
    'month' => fn (Ledger $ledger) => $ledger->totalOf(now()),
    'year' => fn (Ledger $ledger) => $ledger->totalOf(now()->startOfYear()),
]);
```

You should write each closure on a line of its own, since Laravel cannot tell two closures on the same line apart.

### The Screen Waits

The `run` method waits until every closure is done, and your screen waits with it. Taps and other events are kept until your handler returns. So `run` is for short work, or for work that is done sooner side by side than one piece after another.

If you would like your screen to stay responsive, you may use `AsyncTask::all()` with `finished()` instead. It starts the tasks and returns at once:

```php
use Native\Mobile\AsyncTask;

public function refresh(): void
{
    AsyncTask::all([
        'users' => fn () => User::count(),
        'orders' => fn () => Order::where('paid', false)->count(),
    ])->finished(function (array $counts) {
        $this->counts = $counts;
    });
}
```

Since it waits, you may only call `run` in a native screen. In a job, in an async task or in a web view it throws a `RuntimeException`. There you may ask for the `sync` driver, which runs the closures one after another:

```php
Concurrency::driver('sync')->run($closures);
```

### Timeouts

Each closure may take 60 seconds. You may pass another number of seconds, or a `CarbonInterval`, as the second argument. Pass `0` for no deadline:

```php
$results = Concurrency::run($closures, 10);
```

When a closure passes its deadline, `run` throws an `AsyncTaskException`. The closure itself cannot be stopped, so it runs on until it returns. By default two closures run at once, and the others wait for their turn. You may change that with the `nativephp.async.max_slots` configuration value.

### Exceptions

When a closure throws, the exception is reported, and `run` throws it again once every closure is done. When several closures threw, you are given the first one in the order of your array. If the exception cannot be built again from its message or its public properties, `run` throws an `AsyncTaskException` with its class and its trace instead.

## Closures and `$this`

Your closures run in the background, so everything they take along is serialized. A closure that uses `$this` takes a copy of your screen along. It may read the properties of the screen and call its methods. However, an assignment in the closure changes the copy only, so you should return the value instead:

```php
// The closure runs on a copy of the screen, so this changes the copy and the screen never sees it.
Concurrency::run(fn () => $this->report = $this->buildReport());

// Return the value instead.
[$this->report] = Concurrency::run(fn () => $this->buildReport());
```

Since the copy cannot reach your other screens, methods such as `navigate`, `back` and `dispatch` throw a `LogicException` in the closure. You may call them once `run` has returned.

What cannot be sent to the background, such as an open file or Laravel's container, is refused with an `InvalidArgumentException` before any task starts.

## Deferring Concurrent Tasks

Sometimes you may not be interested in the results of your closures. The `defer` method starts each closure as an async task and returns at once:

```php
Concurrency::defer([
    fn () => Metrics::report('users'),
    fn () => Metrics::report('orders'),
]);
```

The tasks start right away and have no deadline. When a closure throws, the exception is reported. Unlike `run`, you may call `defer` in a job as well. If a task cannot be started, `defer` throws a `RuntimeException`.

> [!NOTE]
> Laravel's `background` connection uses `defer`. So inside your app, a job that you dispatch on it is tried once, and it is lost when the app closes before it ran.

## Testing

In your tests the facade uses the driver of your configuration. To test a screen that calls `run`, you may choose the `async-task` driver in your `phpunit.xml` file:

```xml
<env name="CONCURRENCY_DRIVER" value="async-task"/>
```

Then call `AsyncTask::fake()` in your test. The closures run one after another, and each is recorded as a dispatched task:

```php
use Native\Mobile\AsyncTask;
use Native\Mobile\Testing\Native;

it('counts the users', function () {
    AsyncTask::fake();

    User::factory()->count(3)->create();

    Native::test(Dashboard::class)
        ->call('refresh')
        ->assertSet('users', 3);
});
```
