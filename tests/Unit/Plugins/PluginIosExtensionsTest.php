<?php

use Native\Mobile\Plugins\Plugin;
use Native\Mobile\Plugins\PluginManifest;

function manifestWithExtensions(mixed $extensions): PluginManifest
{
    return new PluginManifest([
        'namespace' => 'LiveActivities',
        'ios' => ['min_version' => '18.0', 'extensions' => $extensions],
    ]);
}

it('gives each declared extension its bundle ID for the app', function () {
    $plugin = new Plugin('vos/nativephp-live-activities', '1.3.1', '/tmp', manifestWithExtensions([
        ['name' => 'Live Activities', 'bundle_id_suffix' => 'liveactivities', 'capabilities' => ['APP_GROUPS']],
        ['bundle_id_suffix' => 'widgets.home'],
    ]));

    expect($plugin->getIosExtensions('com.example.sunny'))->toBe([
        [
            'name' => 'Live Activities',
            'bundle_id_suffix' => 'liveactivities',
            'bundle_id' => 'com.example.sunny.liveactivities',
            'capabilities' => ['APP_GROUPS'],
        ],
        [
            'name' => 'widgets.home',
            'bundle_id_suffix' => 'widgets.home',
            'bundle_id' => 'com.example.sunny.widgets.home',
            'capabilities' => [],
        ],
    ]);
});

it('uses the configured app ID when none is given', function () {
    config(['nativephp.app_id' => 'com.example.config']);

    $plugin = new Plugin('a/b', '1.0.0', '/tmp', manifestWithExtensions([['bundle_id_suffix' => 'liveactivities']]));

    expect($plugin->getIosExtensions()[0]['bundle_id'])->toBe('com.example.config.liveactivities');
});

it('declares no extensions by default', function () {
    $plugin = new Plugin('a/b', '1.0.0', '/tmp', new PluginManifest(['namespace' => 'Plain']));

    expect($plugin->getIosExtensions('com.example.app'))->toBe([]);
});

it('keeps extensions declared in a manifest that has no other iOS keys', function () {
    $manifest = new PluginManifest([
        'namespace' => 'LiveActivities',
        'ios' => ['extensions' => [['bundle_id_suffix' => 'liveactivities']]],
    ]);

    expect($manifest->ios['extensions'])->toBe([['bundle_id_suffix' => 'liveactivities']]);
});

it('rejects an invalid extensions declaration', function (mixed $extensions, string $message) {
    expect(fn () => manifestWithExtensions($extensions))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not a list' => [['liveactivities' => ['bundle_id_suffix' => 'x']], 'must be a list'],
    'not an object' => [['liveactivities'], 'must be an object'],
    'missing suffix' => [[['name' => 'Live Activities']], 'bundle_id_suffix'],
    'suffix with spaces' => [[['bundle_id_suffix' => 'live activities']], 'bundle_id_suffix'],
    'suffix with a leading dot' => [[['bundle_id_suffix' => '.liveactivities']], 'bundle_id_suffix'],
    'duplicate suffix' => [[['bundle_id_suffix' => 'a'], ['bundle_id_suffix' => 'a']], 'more than once'],
    'name not a string' => [[['bundle_id_suffix' => 'a', 'name' => 5]], 'name'],
    'capabilities not a list' => [[['bundle_id_suffix' => 'a', 'capabilities' => 'APP_GROUPS']], 'capabilities'],
    'empty capability' => [[['bundle_id_suffix' => 'a', 'capabilities' => ['']]], 'capabilities'],
]);
