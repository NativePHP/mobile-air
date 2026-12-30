<?php

use Native\Mobile\Support\Ios\XcodeProject;

function extensionFixture(): string
{
    return (string) file_get_contents(__DIR__.'/../../../Fixtures/xcode/extension.pbxproj');
}

it('finds the targets an archive of the app builds, following its dependencies', function () {
    $targets = (new XcodeProject(extensionFixture()))->targetsBuiltBy('NativePHP');

    expect(array_column($targets, 'name'))->toBe(['NativePHP', 'NativePHPLiveActivities'])
        ->and(array_column($targets, 'product_type'))->toBe([
            'com.apple.product-type.application',
            'com.apple.product-type.app-extension',
        ]);
});

it('reads build settings per configuration', function () {
    $targets = array_values((new XcodeProject(extensionFixture()))->targetsBuiltBy('NativePHP'));

    expect($targets[1]['configurations']['Release']['settings'])
        ->toMatchArray([
            'PRODUCT_BUNDLE_IDENTIFIER' => 'com.example.sunny.liveactivities',
            'CODE_SIGN_STYLE' => 'Automatic',
        ])
        ->and($targets[1]['configurations']['Release']['settings']['LD_RUNPATH_SEARCH_PATHS'])
        ->toBe(['$(inherited)', '@executable_path/Frameworks']);
});

it('returns no targets for a name that is not in the project', function () {
    expect((new XcodeProject(extensionFixture()))->targetsBuiltBy('Nope'))->toBe([]);
});

it('gives every configuration of a matching target the profile', function () {
    $project = new XcodeProject(extensionFixture());

    $changed = $project->assignProvisioningProfile('com.example.sunny.liveactivities', 'aaaa-bbbb');

    $targets = array_values($project->targetsBuiltBy('NativePHP'));

    expect($changed)->toBe(['NativePHPLiveActivities'])
        ->and($targets[1]['configurations']['Debug']['settings']['PROVISIONING_PROFILE_SPECIFIER'])->toBe('aaaa-bbbb')
        ->and($targets[1]['configurations']['Release']['settings']['PROVISIONING_PROFILE_SPECIFIER'])->toBe('aaaa-bbbb')
        ->and($targets[0]['configurations']['Release']['settings']['PROVISIONING_PROFILE_SPECIFIER'])
        ->toBe('11111111-2222-3333-4444-555555555555');
});

it('replaces a profile already on the target rather than adding a second', function () {
    $project = new XcodeProject(extensionFixture());

    $project->assignProvisioningProfile('com.example.sunny.liveactivities', 'first');
    $project->assignProvisioningProfile('com.example.sunny.liveactivities', 'second');

    expect(substr_count($project->contents(), 'PROVISIONING_PROFILE_SPECIFIER'))->toBe(4)
        ->and($project->contents())->not->toContain('"first"')
        ->and($project->contents())->toContain('PROVISIONING_PROFILE_SPECIFIER = "second";');
});

it('changes nothing for a bundle ID no target has', function () {
    $project = new XcodeProject(extensionFixture());

    expect($project->assignProvisioningProfile('com.example.other', 'aaaa'))->toBe([])
        ->and($project->contents())->toBe(extensionFixture());
});

it('leaves the rest of the file exactly as it was', function () {
    $project = new XcodeProject(extensionFixture());

    $project->assignProvisioningProfile('com.example.sunny.liveactivities', 'aaaa-bbbb');

    $withoutInsertedLines = preg_replace('/\n\t+PROVISIONING_PROFILE_SPECIFIER = "aaaa-bbbb";/', '', $project->contents());

    expect($withoutInsertedLines)->toBe(extensionFixture());
});

it('parses the Xcode project NativePHP ships', function () {
    $project = XcodeProject::fromFile(__DIR__.'/../../../../resources/xcode/NativePHP.xcodeproj/project.pbxproj');

    $targets = array_values($project->targetsBuiltBy('NativePHP'));

    expect($targets[0]['name'])->toBe('NativePHP')
        ->and($targets[0]['configurations']['Release']['settings']['CODE_SIGN_ENTITLEMENTS'])
        ->toBe('NativePHP/NativePHP.entitlements');
});
