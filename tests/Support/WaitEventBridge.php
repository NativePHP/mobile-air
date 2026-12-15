<?php

namespace Tests\Support;

use Closure;
use LogicException;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Testing\FakeBridge;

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
