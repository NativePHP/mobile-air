# Async Tasks — Background PHP Work with UI Completion Callbacks

## Running PHP work off the UI runloop, then updating component state on completion.

> Status: **design + initial implementation**. Companion to
> [`persistent-php-runtime-architecture.md`](./persistent-php-runtime-architecture.md)
> and [`native-callback-api-design.md`](./native-callback-api-design.md).

---

## The developer story

```php
public function generateReport(): void
{
    $this->generating = true; // spinner shows on the next (immediate) re-render

    AsyncTask::dispatch(function () {
        // Runs on a SEPARATE PHP thread with its OWN interpreter. What it
        // takes along is serialized, and a $this that it uses is a copy.
        return ExpensiveReport::build()->toArray();
    })
        ->finished(function (array $result) {
            // Back on the UI thread, rebound to this live component.
            $this->report = $result;
            $this->generating = false;
        })
        ->failed(function (Throwable $e) {
            $this->generating = false;
            $this->error = $e->getMessage();
        });
}
```

Sugar on `NativeComponent` for the common in-component case:

```php
$this->async(fn () => ExpensiveReport::build()->toArray())
    ->finished(fn ($result) => $this->report = $result);
```

Both forms return a `PendingAsyncTask`.

---

## Why this is mostly glue, not new infrastructure

Two halves already exist in the codebase; async tasks are the bridge between them.

1. **A real background PHP thread.** Each platform already boots independent PHP
   interpreter contexts on their own threads with their own TSRM storage — the
   queue worker (`worker_php_*`), the ephemeral lane (`ephemeral_php_*`), and the
   per-webview lanes (`webview_php_*`). Async tasks add one more lane of the same
   shape (`async_php_*`) — deliberately **not** the queue worker (see §Decisions).

2. **A completion channel into the parked UI runloop.** The fluent-callback
   machinery built for Camera (`NativeCallbacks` + `fireNativeCallback()` in
   `NativeComponent`) already: stores a callback correlated by id, receives a
   native event that wakes `nativephp_element_wait_event()`
   (`nphp_element_post_event` / `sendNativeEvent`), rebinds the callback to the
   **live** component, runs it, and re-renders. That is exactly `->finished()`.

The only missing piece was a way for a background PHP context to say "I'm done"
back to the UI runloop, plus a small API surface on top.

---

## Data flow

```
UI PHP thread (component runloop)          Async PHP thread (own interpreter)
────────────────────────────────           ──────────────────────────────────
handler: AsyncTask::dispatch($work)
  → serialize $work (SerializableClosure)
  → seal with the app key, write → storage/framework/async/payload/<id>.task
  → NativeCallbacks::register(id, …)        (finished/failed stored, screen-tagged)
  → AsyncTaskRegistry::register(id, origin)
  → nativephp_call('AsyncTask.Dispatch', {id})  ─┐  native assigns a booted async
  → handler returns → re-render (spinner)        │  context and runs:
                                                 ▼
                                    artisan native:async:run --id=<id>
                                      → read + delete payload/<id>.task
                                      → unseal (refuse if it doesn't open)
                                      → unserialize + run $work → $result
                                      → AsyncTask.Complete(id, event, payload) ─┐
                                                                                │
UI runloop  ◀── sendNativeEvent(event, {id, result}) ◀──────────────────────────┘
  → handleAsyncCompletion: scope check, bind cb to live component, run cb($result)
  → re-render → publish frame
```

No PHP value ever crosses a thread directly — everything is serialized. The
**work payload travels via a temp file** on the shared app filesystem (the UI
and async contexts share it), so the native side never touches it: it just
assigns an async-lane context to run the task and relays the completion event.
It never interprets either.

The payload file is **sealed with the app key** (Laravel's encrypter, so it is
encrypted and carries a MAC), bound to its task id and to a purpose prefix. The
runner unserializes what it reads, and `unserialize()` runs the code of whatever
classes the bytes name, so a file that doesn't open is dropped unread. That
covers a file planted in the spool, and an id handed to `AsyncTask.Dispatch`
by a web view page. An app with no key can't dispatch: `->failed()` fires at
the call site.

---

## Decisions (from design review)

1. **Any closure, with a copy of the `$this` it uses.** The work runs in a
   different interpreter, so what it takes along is serialized. A closure that
   does not use `$this` goes without it, and a static closure never has one. A
   closure that uses `$this` takes a copy of the object along and runs on that
   copy:

   ```php
   AsyncTask::dispatch(fn () => $this->buildReport())
       ->finished(fn (array $report) => $this->report = $report);
   ```

   `finished()` and `failed()` run on the UI thread, bound to the live
   component, exactly like Camera callbacks. That is the place to set the
   state of a screen. An assignment in the work itself is lost:

   ```php
   // The work runs on a copy of the screen, so this changes the copy and the screen never sees it.
   AsyncTask::dispatch(fn () => $this->report = Report::build());
   ```

   The copy is made when the work is serialized, which is when the task
   starts. It has what the screen holds then, also what was set after
   `dispatch()`. Each closure of `all()` has a copy of its own. Within one
   closure, the closures it captured share its copy.

   `AsyncTask::dispatch($this->buildReport(...))` works as well, for a public,
   a protected and a private method.

   **What goes along of a screen, or of a child component**: every property that
   the app's classes declare, with the private ones of a parent class, the ones
   of the app's traits and dynamic ones, plus the route params, the navigation
   data and the query. A `#[Computed]` value is computed again on the copy.

   **What stays behind** is everything the framework keeps on it: the router,
   the parent, the children, the listeners, the callbacks, the frames it
   published, a caught exception, and the error bag of `ValidatesInput`. The
   class that declares a property decides this, so one that the framework gets
   later stays behind too. A trait of the framework marks its properties with
   `#[StaysBehind]`. Any other object that is a `$this`, such as a service or a
   model, goes as it is.

   While the work is serialized, `NativeComponent::__serialize()` answers this
   state, so it holds for a screen however the work gets at it: through `$this`,
   a captured variable, a service that holds the screen, or a closure in a
   service. `ThisCopy` also makes a copy with that state before Laravel's
   serializer looks through the work. At any other time `serialize()` of a
   screen takes what PHP takes of any object.

   A model that the work captured goes as its identifier, as it does in a job,
   and the task loads it again.

   The copy has no router, no parent and no frame, so `navigate()`, `replace()`, `back()`, `exitToWeb()`, `dispatch()`,
   `emit()`, `setNavBar()` and `setTabBar()` throw a `LogicException` in the
   work: "navigate() cannot run here. The work of an async task runs on a copy
   of the screen, which reaches no other screen. Call it in finished() instead."
   A URL outside the app still opens the browser, as that takes no screen.

   **What a dispatch refuses**, with `InvalidArgumentException` from `start()`
   and `wait()`, or to `failed()` when the chain is let go of:

   - What `serialize()` refuses, with its reason: "Serialization of 'Generator'
     is not allowed. What the work takes along must survive serialize(). Pass
     it plain values, and load the rest inside the work." A closure in a
     property with the type `Closure` is refused too. In a property without
     that type it goes along. An object of an anonymous class is refused, also
     as the `$this` that the work uses, or that its `static::` needs.
   - Laravel's container, anywhere in what the work takes along: "$this->job->container
     is Laravel's container, so the copy would take the whole application
     along. Copy what it needs into variables first, and resolve a service
     inside the work instead." The path reads as the code does:
     `$service->app` for a captured variable, "Argument 2 of
     App\Tasks\BuildReport::dispatch()" for an argument of a task class.
   - A resource, such as an open file or a connection. `serialize()` writes one
     as `0` without a word, so the work would fail later, in the background
     context. The message names the variable or the argument that holds it, or
     says "$this holds a resource, such as an open file or a connection. Work
     that uses $this takes the whole object along. Copy what it needs into
     variables first."

   Code that puts the closure of a developer inside a closure of its own, and
   dispatches that, wraps it with `ThisCopy::sendable()` first. It refuses the
   same, and it gives the closure, bound to its copy, where the task runs.

2. **Screen scoping, with an opt-out.** By default a `finished()` callback is
   **dropped if the originating screen is no longer topmost** when the result
   arrives — firing a component-bound closure against the wrong live component is
   a footgun (see the id-collision rationale in `CallbackRegistry`). The
   originating screen is held as a **`WeakReference`, not an object id**: PHP
   recycles `spl_object_id`s, so a popped screen's id can be handed to the next
   component allocated and an id comparison would then deliver the callback to an
   unrelated screen. A weak reference to a freed component reads back as `null`,
   which never matches, so the completion is dropped as intended. But a
   component may own a UI element shared across screens (a layout chrome element,
   a mini-player) that should react regardless. For that, `->shared('alias')`
   flips delivery from a component-scoped closure to a **named global event**:
   the result is delivered as a native event named `alias`, handled by any active
   component via `#[On('alias')]` / `->on('alias', …)`. The developer picks it up
   however they like.

3. **`failed()` handler.** Errors serialize down to class + message (+ trace
   string) as an `AsyncTaskFailed` event carrying the same id. Async UI tasks
   default to **one attempt** — silent queue-style retries of a button action are
   surprising.

   **Every dispatch reaches one outcome.** A spinner that never stops is the
   worst failure mode this API can have, so the paths that could deliver
   *nothing* are all closed:

   - **A refused dispatch fails at the call site.** `AsyncTask.Dispatch` returns
     `success`, and PHP checks it. No executor running, no free slot, no bridge,
     or a Jump subprocess that wouldn't launch — the task never started, so
     `->failed()` fires immediately rather than the UI waiting on a result that
     was never coming.
   - **A non-encodable result fails as a task failure.** The result is put
     through its JSON round trip **in the background context**
     (`AsyncTaskRunner::normalizeResult()`), where a failure can still be
     reported as an ordinary `AsyncTaskFailed`. Left to `json_encode()` in the
     transport it would just return `false` and nothing would be delivered.
   - **A hung task times out.** Every dispatch carries a deadline (default 60s,
     `->timeout($seconds)`, `0` to disable) plus the exact completion to post if
     it passes. The native watchdog holds both and posts the pre-built failure
     event when the deadline expires, so native still never has to know how a
     failure event is shaped. The work itself is *not* killed on device — a PHP
     interpreter mid-task can't be interrupted safely — so the timeout unblocks
     the UI, and a late completion for a task already reported as failed is
     discarded (its callbacks are gone). Jump has no native watchdog, so the
     transport sweeps overdue subprocesses on each runloop tick instead.

   **A note on the event channel underneath it.** Until format v4,
   `nphp_element_post_event()` was a **single slot, not a queue** — it always
   wrote at offset 0 and set `event_count` to 1 as a flag, so a second post
   landing before PHP drained the first overwrote it silently. This lane was the
   first thing to post into that channel from several OS threads at once (four
   pool threads plus the watchdog), so it was the first thing to expose it:
   measured at 6 concurrent dispatches → 4–5 delivered, the watchdog's own
   timeout event included. **Format v4 made it a real FIFO**, so that bound is
   gone; the app-side handshake is 4 in both readers, and a stale `libphp.a`
   now fails loud rather than being quietly wrong.

   One residual, worth knowing rather than fearing: `nphp_element_post_event()`
   returns `1` queued / `0` dropped, and it drops when the queue is over its
   backlog cap — i.e. when PHP has stopped draining entirely. The general UI
   writer discards that result deliberately (a dropped tap is a dropped tap),
   but a completion is exactly the case that should care, since dropping one
   puts the task back to relying on the watchdog. `AsyncTask.Complete` does not
   check it yet — see the native follow-ups.

4. **Immediate, concurrent, no SQLite, not the queue worker.** Tasks must start
   *now*, not on a ≤3s `queue:work --once` poll, and a developer may run several
   at once. So async tasks get their **own lane** with a small pool of PHP
   contexts, independent of the single queue-worker thread and its SQLite
   `database` queue. Concurrency is bounded (see §Concurrency); excess tasks
   queue in native and log when they do.

   Nothing on this path touches SQLite — but only because the completion
   callbacks are registered with `NativeCallbacks::register(..., durable: false)`.
   Its default tier-2 copy is a cache write (SQLite-backed by default) on the UI
   thread; async tasks skip it deliberately, since the payload and scope metadata
   live in RAM and a temp file, so a process kill loses the whole task anyway and
   a durable callback would have nothing to survive to.

5. **Result size and shape.** The event channel has no hard cap now, but the
   result still round-trips as JSON — objects arrive at `finished()` as arrays.
   Return scalars/arrays; pass large blobs by file path or cache key. The fake
   runs the same normalization, so a test can't pass on a value a device would
   never deliver.

6. **Testing + Jump.**
   - **Testing:** `AsyncTask::fake()` runs the work **inline-synchronously** and
     records dispatches, so tests need no threads. Assertion helpers
     (`assertDispatched`, etc.).
   - **Jump (dev server):** there is no device async lane on the laptop, so the
     Jump fallback spawns a background `php artisan native:async:run` **subprocess**
     on the dev machine (payload handed off via a temp file under
     `storage/framework/async/`), and the subprocess delivers completion back
     through the existing Jump event path. (The "serialize the closure over the
     websocket and run it on the phone" option is noted as a future alternative —
     it would exercise the real device lane from Jump, at the cost of a
     websocket round-trip for the payload.)

7. **`dispatch` terminology, not a real queued Job.** `AsyncTask::dispatch()`
   reads familiarly to Laravel devs but is **not** a `ShouldQueue` job and does
   not pollute the standard queue. `AsyncTask` is an extensible base — a developer
   can subclass it (`class BuildReport extends AsyncTask`) and
   `BuildReport::dispatch($month)->finished(…)`.

8. **Internal vs. surface naming.** Internally we reuse the existing fluent
   `->then()` / `->catch()` vocabulary where it already exists; the public surface
   on `PendingAsyncTask` uses **`finished()` / `failed()`** for clearer intent.

### Parked for later

- **`await()` via Fibers.** A synchronous-looking `$result = $this->await(fn …)`
  that suspends the handler and resumes it on completion would layer cleanly on
  this exact task-id + event plumbing. Parked until we confirm Fiber support in
  the custom PHP binaries and work through handler re-entrancy.

---

## Concurrency

A bounded pool of async PHP contexts, booted on demand. None boot at launch:
each is a full Laravel boot with its own heap, and most apps run a task now and
then, if at all. Android's pool threads always booted their context on their
first task; iOS has done the same since #749, which boots slots one at a time
on a serial queue so two boots never race inside `ephemeral_embed_init()`. The
first dispatch boots one context (the task waits for it, so the first task pays
the boot), and another boots only while more tasks are waiting than contexts
are on their way, up to `config('nativephp.async.max_slots')` (default 2, env
`NATIVEPHP_ASYNC_MAX_SLOTS`). The C lane's `ASYNC_PHP_MAX_SLOTS` (4) stays the
hard ceiling. A context with no task for `nativephp.async.idle_timeout` seconds
(default 60, 0 keeps it) shuts down and frees its memory; the next task boots a
new one. Only an idle context is ever retired, never one running a task or still
booting. Both values reach native through `bundle_meta.json`, so they change
with a native build, not an OTA bundle.

A booted context is reused across tasks. Tasks beyond the pool size queue in
native FIFO; the native side `log()`s when a task waits so bounded concurrency
is never silent. Ordering across tasks is not
guaranteed — each `finished()` fires when its own task completes.

---

## Several tasks at once: `AsyncTask::all()`

```php
use Native\Mobile\AsyncTask;
use Native\Mobile\Exceptions\AsyncTaskException;

public function loadDashboard(): void
{
    $this->loading = true;

    AsyncTask::all([
        'users' => fn () => User::count(),
        'orders' => fn () => Order::where('paid', false)->count(),
    ])
        ->finished(function (array $counts) {
            $this->counts = $counts; // ['users' => 120, 'orders' => 3]
            $this->loading = false;
        })
        ->failed(function (AsyncTaskException $e) {
            $this->error = $e->getMessage();
            $this->loading = false;
        });
}
```

`AsyncTask::all()` runs each closure as a task of its own, side by side, and tells you once.

- `finished()` runs once, when every task has finished. It gets the results under the keys of the array, in the order of the array, whatever order the tasks finished in.
- `failed()` runs once, at the first task that fails, with the `AsyncTaskException` that task would give its own `failed()`. `finished()` does not run then, and the outcomes after the failure are dropped. The tasks that have not started yet are dropped. A task that has started runs to its end, since a task cannot be stopped, and its outcome is dropped.
- Each value must be a closure. Anything else throws `InvalidArgumentException` at `all()`, before any task starts. A closure that uses `$this` runs on a copy of it, as for a single task, and each closure has its own copy.
- Each closure goes on a line of its own, here and in a single `dispatch()`, because Laravel's serializer looks a closure up by its line, and reads two closures of the same shape on one line as the first of them.
- `->timeout($seconds)` is the deadline of each task, counted from its own dispatch. A task that passes it fails the group. `0` means no deadline.
- As many tasks run at once as for single tasks, which the `nativephp.async.max_slots` setting says. The others wait for a free background context.
- The work of every task is serialized before the first one starts. Work that cannot be serialized throws `InvalidArgumentException` from `start()`, or goes to `failed()` without `start()`, and no task of the group starts. The message names the key: "The async work under [orders] could not be serialized: Serialization of 'Generator' is not allowed. What the work takes along must survive serialize(). Pass it plain values, and load the rest inside the work."
- Work that takes a resource or Laravel's container along is refused the same way, and the message names what holds it: "The async work under [orders] could not be serialized: The captured variable $file holds a resource, such as an open file or a connection. A resource cannot leave this PHP. Open it inside the work instead."
- A task that native refuses at the dispatch fails the group at once, and the tasks after it never start.
- `->start()` starts the tasks in the order of the keys. `->ids()` gives the id of each task by its key, once the group has started.
- A group has no `shared()`.
- An empty array runs `finished([])` at once.
- The callbacks follow the rule of a single task. They run for the screen that started the group, and are dropped once it is no longer the live screen. A callback written in a child component sets that child's state while the child is mounted, and is dropped once it is gone. Any other closure is bound to the screen.
- A group has no `anyScreen()` either. The group itself has the outcomes of its tasks whichever screen is up, so a `wait()` on another screen has them all.
- The screen renders for a group once a callback of the app ran. An outcome that does not settle the group, one after its failure, and one whose screen or child has gone each leave the frame as it is, unless a component event still waits to be delivered.
- Under `AsyncTask::fake()` the tasks run inline, in the order of the keys, and each is recorded as a dispatch. The work of each passes the checks of a real dispatch first, so the fake refuses what the app refuses, in the same words. Work that uses `$this` runs on the copy that would go along, so an assignment in it is lost in a test too. Both hold for a single `dispatch()` as well.
- What a dispatch refuses is refused at every door in the same words: at a `dispatch()`, at each closure of `all()` and for the arguments of a task class. `start()` and `wait()` throw it, and a chain that is let go of gives it to `failed()`.

Without `failed()`, a failure leaves one line in the debug log: "async task group: a task failed and the group has no failed() to tell.", then the class and the first line of the message.

### `->wait()`

```php
public function refresh(): void
{
    $this->counts = AsyncTask::all([
        'users' => fn () => User::count(),
        'orders' => fn () => Order::count(),
    ])->wait();
}
```

`wait()` is on a group only. It starts the tasks if they have not started, blocks the handler until each has finished or one has failed, and gives back the results under their keys. A single `dispatch()` has no `wait()`. For one task whose result a handler needs, use `all()` with one key.

A group can start first and be waited for later in the same handler, with other work in between:

```php
$group = AsyncTask::all([
    'users' => fn () => User::count(),
    'orders' => fn () => Order::count(),
]);
$group->start();

$this->totals = Totals::load();

$counts = $group->wait();
```

- `finished()` or `failed()` runs inside the wait, before `wait()` returns, for the screen that started the group. This holds on another screen too, where the loop drops a callback.
- Once `failed()` took a failure, `wait()` gives back `null`. Without `failed()`, or when the loop dropped it, the failure is thrown.
- A group that was started on one screen can be waited for on another, and gives its results there.
- A group whose outcome came in an earlier handler, through the loop, gives that outcome again: the results, `null` after `failed()`, or the failure thrown. Its callbacks do not run a second time. A group with some of its results in waits for the rest only.
- A wait on a group whose `start()` threw throws the same at once. So does a second wait, after a first one that a hot reload or a shutdown stopped.
- At the deadline of a task, `failed()` runs with the timeout, and the wait ends. The work goes on.
- The wait itself gives up one second after the deadline of its tasks, and fails the group with the same timeout. With `timeout(0)` it waits until each task is done.
- Only a native screen waits: in a handler, `mount()`, a `#[Poll]` method or an `#[On]` listener. In a job, an async task or a web view inside a screen, `wait()` is refused with "Only the PHP that runs the screens can wait for async tasks. A job, an async task or a web view inside a screen cannot, so leave out wait() there and let finished() take the results." Where no screen runs, it is refused with "Only a native screen can wait for async tasks. No screen is running here, so leave out wait() and let finished() take the results." A refused wait starts no task, and `failed()` gets the reason.
- In a test of an app, the fake bridge of `Native::test()` runs no tasks. Without `AsyncTask::fake()`, `wait()` is refused there with "No async task runs on the fake bridge of a test, so wait() has nothing to wait for. Call AsyncTask::fake() in the test, and the tasks run inline." A test that scripts the events of the bridge itself sets `FakeBridge::$answersWaits`.
- A hot reload or a shutdown ends the wait at once. No callback runs, and `wait()` throws `AsyncTaskWaitStoppedException`, an `AsyncTaskException`, with "The app is closing or reloading." The error screen leaves that exception alone, so it ends the handler, and nothing is reported or painted. The loop then acts on the reload or the shutdown, as it does without a wait, and draws no frame before that.
- `wait()` needs no native call, so it needs no `php artisan native:install` either.

**The screens wait with it.** While the handler waits, the PHP of the screens does nothing else. Taps, `#[Poll]` methods and other events are handled once the handler returns. Use `wait()` for short work, or for work that is done sooner side by side than one piece after another. For longer work, leave out `wait()` and let `finished()` take the results.

**How the outcomes reach the wait.** `AsyncTaskTransport::wait($ids, $timeout)` reads the events of the screens with `nativephp_element_wait_event()`, as the loop does, and answers the outcomes of those tasks by id, in the order they came, up to the first failure. A failure is the `AsyncTaskException` that `failed()` would get. It runs no callback. The group takes what came back, keeps the results under their keys, and runs its own `finished()` or `failed()`.

The wait sets every other event aside: a tap, a native event, the outcome of another task. It puts them back on the router in the order they came, and the loop takes them before it reads a new event. A later wait reads them first too, by the same rule as a new event, so an outcome that came in before the wait began is not missed. A transition to another screen keeps the native events among them for the next screen, counts the system backs and drops the taps. A hot reload or a shutdown that stopped a wait is held apart, behind those events, and a transition keeps it.

Only a screen with a router can wait, since the router holds what was set aside. `NativeRouter` gives every screen of an app one. The standalone `NativeComponent::run()` has none, so `wait()` is refused there.

**`Concurrency`.** Laravel's `Concurrency::run()` is such a wait inside the app, see [`concurrency.md`](./concurrency.md).

**On the dev machine.** Under Jump, the `nativephp_element_wait_event()` stand-in turns the outcome file of each runner into an event, so the wait reads those as it reads any event.

---

## Native surface (two bridge functions + one lane)

The payload moves via a temp file, so native stays a dumb courier with just two
calls:

- `AsyncTask.Dispatch` `{id, timeout?, timeoutEvent?, timeoutPayload?}` → assign
  a booted async-lane context to run `native:async:run --id=<id>`. Returns
  immediately, with a `success` flag PHP acts on (see §3). The timeout trio is
  the watchdog contract: native holds the deadline and the pre-built completion
  to post if it passes, so it still never interprets a task or builds an event.
- `AsyncTask.Complete` `{id, event, payload}` → relay `sendNativeEvent(event,
  payload)` into the UI runloop (this is what wakes the C `wait_event`).

JavaScript in a web view can call both through `/_native/api/call`, so neither
trusts what it is sent:

- Dispatch refuses an `id` that is not a UUID, and so does the C lane before it
  splices the id into the PHP it evaluates. A quote in an id would otherwise
  end the string in that PHP and run whatever follows it.
- A timeout always posts under `AsyncTaskFailed`'s name, and with the task's own
  id in its payload. `timeoutEvent` is not read. PHP still sends it, for native
  projects installed before this.
- Complete answers only a call made on a thread of the async lane. A bridge
  call runs on the thread of the PHP that made it, and a page's call runs on
  another, so a page cannot post an event of its choosing to a native screen.
  PHP logs a warning when native refuses an outcome it reports.

`/_native/api/call` refuses the `AsyncTask.` prefix too. Updating the package
leaves an app's native project as it was installed, so this is the check that
an app gets without reinstalling it.

Both executors **stop synchronously**: `stop()` drains in-flight tasks and shuts
each context down before returning, because callers stop the pool immediately
before a persistent-runtime reboot and `php_embed_shutdown` frees Zend module
state a live async context still references. On iOS slots boot asynchronously, so
`stop()` waits out an in-flight boot rather than returning early, and every
`start()`/`stop()` bumps a generation counter: a boot that finishes after a stop
sees the new generation and shuts its own slot down instead of leaking it. An
idle-timeout shutdown checks the same generation, and runs on the slot's own
serial queue, so `stop()` waits for one already under way.

The lane also avoids `setenv()`. The single-threaded lanes set
`APP_RUNNING_IN_CONSOLE`/`PHP_SELF` that way, but this one runs several contexts
at once and `setenv`/`getenv` are neither thread-safe nor per-thread — pool
threads would clobber each other and the UI lane. The eval'd code sets the
per-thread `$_SERVER` entries instead, which is what Laravel's `Env` reads.

C lane `async_php_*` mirrors the queue-worker / webview lanes: a pool of
per-thread TSRM contexts that boot the persistent bootstrap once and run
`native:async:run` for tasks handed to them — concurrent, reused, and with no
coupling to the persistent runtime's request mutex. Android
(`AsyncTaskExecutor.kt`) pins each context to a pool thread; iOS
(`AsyncTaskExecutor.swift`) pins each C slot to a serial `DispatchQueue`. Both
give a task to a free context: Android's threads all take from one blocking
queue, and iOS hands a task to an idle slot or holds it in one shared FIFO until
a slot frees up. iOS must not pick a slot by turn — a slot's queue is serial, so
a task handed to a busy slot waits out whatever is running there while the
others sit idle.

Payload handoff via temp file (rather than a native RAM map keyed by id) keeps
the native surface minimal and truly persistence-free — no database, no queue. The
RAM-map alternative would avoid the disk write but needs a concurrent map plus
lifecycle on each platform; revisit only if temp-file IO shows up in profiling.

### Alternative considered — a userland `nativephp_post_event()`

Rather than routing completion through a bridge function
(`AsyncTask.Complete` → `sendNativeEvent`), the extension could expose a
`nativephp_post_event(type, name, payload)` PHP function that wraps
`nphp_element_post_event` directly. That is **cleaner and has zero native hop** —
the async context would post the wake event itself. We did **not** take it here
because the `nativephp` extension ships **prebuilt** with the runtime, so a new
extension function can't land from this repo; the bridge-function route is the
one shippable without a new PHP binary. Worth revisiting when the extension is
next rebuilt.
