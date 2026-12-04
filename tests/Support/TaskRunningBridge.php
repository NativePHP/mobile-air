<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Native\Mobile\Edge\NativeComponent;
use WeakReference;

/**
 * A bridge that runs the tasks it took. Once its script is done, a wait
 * reads the outcome of each of them, in the order of the dispatches.
 */
class TaskRunningBridge extends WaitEventBridge
{
    private int $next = 0;

    public function elementWaitEvent(int $timeoutMs): ?array
    {
        return $this->script === [] ? $this->outcome($this->next++) : parent::elementWaitEvent($timeoutMs);
    }

    /** Run the task of the dispatch at $index, in a PHP with no screen, and answer its outcome as native posts it. */
    public function outcome(int $index): array
    {
        $screen = NativeComponent::active();
        NativeComponent::restoreActive(null);

        Artisan::call('native:async:run', ['--id' => $this->dispatched($index)]);

        NativeComponent::restoreActive($screen === null ? null : WeakReference::create($screen));

        return ['type' => 20] + last($this->callsTo('AsyncTask.Complete'))['params'];
    }
}
