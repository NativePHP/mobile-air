<?php

use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\System;
use Native\Mobile\Testing\FakeBridge;

/*
 * Android posts SHUTDOWN when its Activity is destroyed while the process
 * lives on, such as with a foreground service running. The session has to
 * end, whatever the depth of the stack: a session that carries on keeps its
 * native thread waiting, and that thread keeps the destroyed Activity alive.
 */

abstract class ShutdownScreen extends NativeComponent
{
    /** @var list<string> */
    public static array $log = [];

    public function render(): Element
    {
        self::$log[] = 'draw '.static::class;

        return Column::make();
    }

    public function unmount(): void
    {
        self::$log[] = 'unmount '.static::class;
    }
}

class ShutdownRootScreen extends ShutdownScreen {}

class ShutdownListScreen extends ShutdownScreen {}

class ShutdownMapScreen extends ShutdownScreen {}

/** Shuts the app down whenever a screen waits for its next event. */
class ShutdownBridge extends FakeBridge
{
    public function elementWaitEvent(int $timeoutMs): ?array
    {
        return $timeoutMs === 0 ? null : ['type' => NativeComponent::EVENT_SHUTDOWN];
    }
}

beforeEach(function () {
    NativeRouter::clearRoutes();
    NativeRouter::register('/root', ShutdownRootScreen::class);
    NativeRouter::register('/list', ShutdownListScreen::class);
    NativeRouter::register('/map', ShutdownMapScreen::class);

    ShutdownScreen::$log = [];
    System::rememberPlatform(null);
});

afterEach(function () {
    NativeRouter::clearRoutes();
    FakeBridge::disable();
});

it('ends the session on shutdown without resuming the screens below', function () {
    app()->instance(FakeBridge::class, new ShutdownBridge);

    $router = new NativeRouter;
    $router->preloadStack([['uri' => '/root'], ['uri' => '/list']]);
    $router->start(ShutdownMapScreen::class, [], '/map');

    expect(ShutdownScreen::$log)->toBe([
        'draw '.ShutdownMapScreen::class,
        'unmount '.ShutdownMapScreen::class,
        'unmount '.ShutdownListScreen::class,
        'unmount '.ShutdownRootScreen::class,
    ]);
});
