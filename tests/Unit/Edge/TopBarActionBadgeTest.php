<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\TopBarAction;
use Native\Mobile\Edge\Layouts\Builders\NavAction;

/**
 * The opt-in `badge` prop on top-bar actions: a count or short text on the
 * action's icon, such as unread messages. Unset, null, 0 and '' show none.
 */
it('builds a badge through the NavAction fluent API', function (int|string|null $value, ?string $expected) {
    $props = NavAction::make('messages')->icon('message')->badge($value)
        ->toElement()->toArray(new CallbackRegistry)['props'];

    if ($expected === null) {
        expect($props)->not->toHaveKey('badge');
    } else {
        expect($props['badge'])->toBe($expected);
    }
})->with([
    [3, '3'],
    [999, '999'],
    [1000, '999+'],
    [1500, '999+'],
    ['New', 'New'],
    [0, null],
    ['', null],
    [null, null],
]);

it('omits badge when never set', function () {
    $props = NavAction::make('messages')->icon('message')
        ->toElement()->toArray(new CallbackRegistry)['props'];

    expect($props)->not->toHaveKey('badge');
});

it('treats a numeric Blade badge attribute as a count', function (string $value, ?string $expected) {
    $action = TopBarAction::make();
    $action->applyAttributes(['id' => 'messages', 'icon' => 'message', 'badge' => $value]);
    $props = $action->toArray(new CallbackRegistry)['props'];

    if ($expected === null) {
        expect($props)->not->toHaveKey('badge');
    } else {
        expect($props['badge'])->toBe($expected);
    }
})->with([
    ['5', '5'],
    ['2000', '999+'],
    ['0', null],
    ['', null],
    ['New', 'New'],
]);

it('rejects a negative badge', function (int|string $value) {
    $action = TopBarAction::make();
    $action->applyAttributes(['id' => 'messages', 'badge' => $value]);
})->with([-1, '-3'])->throws(InvalidArgumentException::class);
