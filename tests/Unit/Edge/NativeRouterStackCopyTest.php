<?php

use Laravel\SerializableClosure\SerializableClosure;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;

/*
 * Serializing a job like dispatch(fn () => $this->save()) copies the screen
 * and its router while the screen runs, and writes through any reference
 * it meets. The live router's stack must keep the live screen on top.
 */

class StackCopyProbeScreen extends NativeComponent
{
    public ?NativeComponent $topAfterCopy = null;

    public function runLoop(): void
    {
        serialize(new SerializableClosure(fn () => $this));

        $this->topAfterCopy = $this->nativeRouter->topScreen();
    }
}

class StackCopyRouter extends NativeRouter
{
    public function run(NativeComponent $component): void
    {
        $component->setRouter($this);

        $this->stack = [['component' => $component, 'uri' => '/probe', 'params' => [], 'guarded' => true]];

        $this->loop();
    }

    public function topScreen(): NativeComponent
    {
        return $this->stack[count($this->stack) - 1]['component'];
    }
}

it('keeps the live screen on the stack while a job copies it', function () {
    (new StackCopyRouter)->run($screen = new StackCopyProbeScreen);

    expect($screen->topAfterCopy)->toBe($screen);
});
