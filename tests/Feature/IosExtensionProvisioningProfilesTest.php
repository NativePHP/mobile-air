<?php

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Facades\File;
use Native\Mobile\Commands\BuildIosAppCommand;
use Native\Mobile\Concerns\ManagesIosSigning;
use Native\Mobile\Support\Ios\ExtensionProvisioningProfiles;
use Native\Mobile\Support\Ios\XcodeProject;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

function fakeProfile(string $bundleId, string $uuid): string
{
    return <<<PLIST
    <?xml version="1.0" encoding="UTF-8"?>
    <plist version="1.0">
    <dict>
        <key>Entitlements</key>
        <dict>
            <key>application-identifier</key>
            <string>ABCDE12345.{$bundleId}</string>
        </dict>
        <key>Name</key>
        <string>Bifrost {$bundleId}</string>
        <key>UUID</key>
        <string>{$uuid}</string>
    </dict>
    </plist>
    PLIST;
}

beforeEach(function () {
    $this->workDir = sys_get_temp_dir().'/nativephp-extension-profiles-'.uniqid();
    $this->home = $this->workDir.'/home';
    $this->profiles = $this->workDir.'/profiles';
    File::ensureDirectoryExists($this->home);
    File::ensureDirectoryExists($this->profiles);

    $this->originalHome = $_SERVER['HOME'] ?? null;
    $_SERVER['HOME'] = $this->home;
    putenv("HOME={$this->home}");

    config(['nativephp.app_id' => 'com.example.sunny']);
    ExtensionProvisioningProfiles::forget();
});

afterEach(function () {
    $_SERVER['HOME'] = $this->originalHome;
    putenv('HOME='.$this->originalHome);
    putenv('IOS_TEAM_ID');
    putenv('NATIVEPHP_TEMP_KEYCHAIN_PATH');
    ExtensionProvisioningProfiles::forget();
    File::deleteDirectory($this->workDir);
});

function signingCommand(): object
{
    $command = new class extends Command
    {
        use ManagesIosSigning;

        public BufferedOutput $buffer;

        public function __construct()
        {
            parent::__construct();
            $this->buffer = new BufferedOutput;
            $this->output = new OutputStyle(new ArrayInput([]), $this->buffer);
            $this->components = new Factory($this->output);
        }

        public function install(?string $directory): bool
        {
            return $this->installExtensionProvisioningProfiles($directory);
        }
    };

    return $command;
}

it('installs extension profiles and records them by bundle ID', function () {
    File::put($this->profiles.'/live.mobileprovision', fakeProfile('com.example.sunny.liveactivities', 'UUID-LIVE'));

    expect(signingCommand()->install($this->profiles))->toBeTrue()
        ->and(ExtensionProvisioningProfiles::all())->toBe(['com.example.sunny.liveactivities' => 'UUID-LIVE'])
        ->and($this->home.'/Library/MobileDevice/Provisioning Profiles/UUID-LIVE.mobileprovision')->toBeFile();
});

it('skips the app\'s own profile so one directory can hold all of them', function () {
    File::put($this->profiles.'/app.mobileprovision', fakeProfile('com.example.sunny', 'UUID-APP'));
    File::put($this->profiles.'/live.mobileprovision', fakeProfile('com.example.sunny.liveactivities', 'UUID-LIVE'));

    expect(signingCommand()->install($this->profiles))->toBeTrue()
        ->and(ExtensionProvisioningProfiles::all())->toBe(['com.example.sunny.liveactivities' => 'UUID-LIVE']);
});

it('does nothing without a directory', function () {
    expect(signingCommand()->install(null))->toBeTrue()
        ->and(ExtensionProvisioningProfiles::all())->toBe([]);
});

it('refuses a directory that does not exist', function () {
    expect(signingCommand()->install($this->workDir.'/missing'))->toBeFalse();
});

it('refuses a profile for a bundle ID that is not an extension of the app', function () {
    File::put($this->profiles.'/other.mobileprovision', fakeProfile('com.example.other', 'UUID-OTHER'));

    expect(signingCommand()->install($this->profiles))->toBeFalse()
        ->and(ExtensionProvisioningProfiles::all())->toBe([]);
});

it('refuses two profiles for the same extension', function () {
    File::put($this->profiles.'/a.mobileprovision', fakeProfile('com.example.sunny.liveactivities', 'UUID-A'));
    File::put($this->profiles.'/b.mobileprovision', fakeProfile('com.example.sunny.liveactivities', 'UUID-B'));

    expect(signingCommand()->install($this->profiles))->toBeFalse();
});

it('refuses a file that is not a provisioning profile', function () {
    File::put($this->profiles.'/junk.mobileprovision', 'not a profile');

    expect(signingCommand()->install($this->profiles))->toBeFalse();
});

/**
 * @param  array<string, mixed>  $options
 * @return array{0: bool, 1: string}
 */
function configureExtensions(string $xcodeProjectPath, string $logPath, array $options = ['--release' => true]): array
{
    $command = new BuildIosAppCommand;
    $command->setLaravel(app());

    $buffer = new BufferedOutput;
    $input = new ArrayInput($options, $command->getDefinition());
    $output = new OutputStyle($input, $buffer);

    $set = fn (string $property, mixed $value) => (new ReflectionProperty(Command::class, $property))->setValue($command, $value);
    $set('input', $input);
    $set('output', $output);
    $set('components', new Factory($output));

    (new ReflectionProperty(BuildIosAppCommand::class, 'xcodeProjectPath'))->setValue($command, $xcodeProjectPath);
    (new ReflectionProperty(BuildIosAppCommand::class, 'logPath'))->setValue($command, $logPath);

    $result = (new ReflectionMethod(BuildIosAppCommand::class, 'configureExtensionProvisioningProfiles'))->invoke($command);

    return [$result, $buffer->fetch()];
}

function xcodeProjectCopy(string $dir): string
{
    File::ensureDirectoryExists($dir.'/NativePHP.xcodeproj');
    File::copy(__DIR__.'/../Fixtures/xcode/extension.pbxproj', $dir.'/NativePHP.xcodeproj/project.pbxproj');

    return $dir.'/NativePHP.xcodeproj';
}

it('gives the extension target its profile when the project is configured', function () {
    $xcodeProject = xcodeProjectCopy($this->workDir);
    ExtensionProvisioningProfiles::record(['com.example.sunny.liveactivities' => 'UUID-LIVE']);
    putenv('IOS_TEAM_ID=ABCDE12345');
    putenv('NATIVEPHP_TEMP_KEYCHAIN_PATH=/tmp/fake.keychain');

    [$result] = configureExtensions($xcodeProject, $this->workDir.'/build.log');

    $targets = array_values(XcodeProject::fromFile($xcodeProject.'/project.pbxproj')->targetsBuiltBy('NativePHP'));

    expect($result)->toBeTrue()
        ->and($targets[1]['configurations']['Release']['settings']['PROVISIONING_PROFILE_SPECIFIER'])->toBe('UUID-LIVE');
});

it('stops a manually signed archive when an extension has no profile', function () {
    $xcodeProject = xcodeProjectCopy($this->workDir);
    File::put($this->workDir.'/build.log', '');
    putenv('IOS_TEAM_ID=ABCDE12345');
    putenv('NATIVEPHP_TEMP_KEYCHAIN_PATH=/tmp/fake.keychain');

    [$result, $output] = configureExtensions($xcodeProject, $this->workDir.'/build.log');

    expect($result)->toBeFalse()
        ->and($output)->toContain('NativePHPLiveActivities: com.example.sunny.liveactivities')
        ->and($output)->toContain('--extension-profiles-path')
        ->and(File::get($this->workDir.'/build.log'))->toContain('com.example.sunny.liveactivities');
});

it('leaves a missing profile to Xcode when signing is automatic', function () {
    $xcodeProject = xcodeProjectCopy($this->workDir);

    [$result] = configureExtensions($xcodeProject, $this->workDir.'/build.log');

    expect($result)->toBeTrue();
});

it('does not check profiles for a simulator build', function () {
    $xcodeProject = xcodeProjectCopy($this->workDir);
    putenv('IOS_TEAM_ID=ABCDE12345');
    putenv('NATIVEPHP_TEMP_KEYCHAIN_PATH=/tmp/fake.keychain');

    [$result] = configureExtensions($xcodeProject, $this->workDir.'/build.log', ['--simulated' => true]);

    expect($result)->toBeTrue();
});
