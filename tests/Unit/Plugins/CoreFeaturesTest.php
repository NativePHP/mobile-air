<?php

use Native\Mobile\Plugins\CoreFeatures;
use Native\Mobile\Plugins\Plugin;
use Native\Mobile\Plugins\PluginManifest;

it('switches a feature on for either name of its plugin', function (array $names, bool $enabled) {
    $plugins = collect($names)->map(fn (string $name) => new Plugin(
        name: $name,
        version: '1.0.0',
        path: '/tmp',
        manifest: new PluginManifest(['namespace' => 'Test']),
    ));

    expect(CoreFeatures::for($plugins))->toBe(['OTA' => $enabled]);
})->with([
    'nativephp' => [['nativephp/mobile-ota'], true],
    'supernative' => [['supernative/mobile-ota'], true],
    'neither' => [['nativephp/mobile-camera'], false],
]);
