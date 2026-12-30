<?php

use Composer\InstalledVersions;
use Native\Mobile\Support\MobilePackage;

/** Pretend these packages are installed, then put Composer's own data back. */
function withInstalled(array $versions, Closure $callback): mixed
{
    // Composer reads vendor/composer/installed.php as well as what reload() is
    // given, unless it's told there are no vendor folders to look in.
    $canGetVendors = new ReflectionProperty(InstalledVersions::class, 'canGetVendors');
    $original = InstalledVersions::getAllRawData()[0];

    $canGetVendors->setValue(null, false);
    InstalledVersions::reload(['root' => $original['root'], 'versions' => $versions]);

    try {
        return $callback();
    } finally {
        InstalledVersions::reload($original);
        $canGetVendors->setValue(null, null);
    }
}

it('finds the package under nativephp/mobile', function () {
    withInstalled(['nativephp/mobile' => ['pretty_version' => '4.10.2', 'dev_requirement' => false]], function () {
        expect(MobilePackage::name())->toBe('nativephp/mobile')
            ->and(MobilePackage::vendorPath('resources/xcode'))->toBe('vendor/nativephp/mobile/resources/xcode');
    });
});

it('prefers supernative/mobile, which also reports nativephp/mobile as installed', function () {
    withInstalled([
        'nativephp/mobile' => ['dev_requirement' => false, 'replaced' => ['5.0.0']],
        'supernative/mobile' => ['pretty_version' => '5.0.0', 'dev_requirement' => false],
    ], function () {
        expect(MobilePackage::name())->toBe('supernative/mobile')
            ->and(MobilePackage::vendorPath())->toBe('vendor/supernative/mobile');
    });
});

it('knows which packages are first party', function (string $package, bool $expected) {
    expect(MobilePackage::isFirstParty($package))->toBe($expected);
})->with([
    ['nativephp/mobile-camera', true],
    ['supernative/mobile-camera', true],
    ['nativephp-fan/camera', false],
    ['camera', false],
]);
