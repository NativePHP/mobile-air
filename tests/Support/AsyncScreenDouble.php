<?php

namespace Tests\Support;

use Native\Mobile\Edge\NativeComponent;
use ReflectionMethod;

/**
 * Minimal component double that lets a test drive the native-event path and
 * observe state mutations from async completion callbacks.
 */
class AsyncScreenDouble extends NativeComponent
{
    public mixed $result = null;

    public ?string $error = null;

    public mixed $sharedResult = null;

    public function fireEvent(array $event): void
    {
        $this->dispatchNativeEvent($event);
    }

    /** Run the #[On] reflection scan the runloop normally performs on entry. */
    public function bootListeners(): static
    {
        $scan = new ReflectionMethod(NativeComponent::class, 'registerNativeEventListeners');
        $scan->setAccessible(true);
        $scan->invoke($this);

        return $this;
    }

    /**
     * Mount the given components as the children
     * of this screen as its render would, for
     * the binding rule to find them there.
     */
    public function withChildren(NativeComponent ...$children): static
    {
        $this->nativeChildComponents = $children;

        return $this;
    }
}
