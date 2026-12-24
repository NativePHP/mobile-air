<?php

namespace Tests\Fixtures\Edge;

use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Testing\FakeBridge;

class ScriptedEventBridge extends FakeBridge
{
    /** @param list<array|\Closure|null> $events A closure runs first, and its wait then wakes the loop with no event, as an idle wake. */
    public function __construct(private array $events) {}

    public function elementWaitEvent(int $timeoutMs): ?array
    {
        if ($this->events === []) {
            return ['type' => NativeComponent::EVENT_SHUTDOWN];
        }

        $next = array_shift($this->events);

        if ($next instanceof \Closure) {
            $next();

            return null;
        }

        return $next;
    }
}
