<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->appPath = sys_get_temp_dir().'/nativephp_validate_test_'.uniqid();
    app()->useAppPath($this->appPath);
});

afterEach(function () {
    File::deleteDirectory($this->appPath);
});

function writeNativeComponents(string $appPath, array $files): void
{
    foreach ($files as $relative => $code) {
        $path = "{$appPath}/NativeComponents/{$relative}";
        File::ensureDirectoryExists(dirname($path));
        File::put($path, "<?php\n\n{$code}\n");
    }
}

it('passes traits, interfaces, enums and abstract classes beside the screens', function () {
    writeNativeComponents($this->appPath, [
        'Concerns/ValidateSelectsRows.php' => 'namespace App\NativeComponents\Concerns; trait ValidateSelectsRows {}',
        'Contracts/ValidateHasTitle.php' => 'namespace App\NativeComponents\Contracts; interface ValidateHasTitle {}',
        'Enums/ValidateTab.php' => 'namespace App\NativeComponents\Enums; enum ValidateTab {}',
        'ValidateBaseScreen.php' => 'namespace App\NativeComponents; abstract class ValidateBaseScreen extends \Native\Mobile\Edge\NativeComponent {}',
    ]);

    $this->artisan('native:validate')
        ->doesntExpectOutputToContain('not found')
        ->doesntExpectOutputToContain('not registered')
        ->assertSuccessful();
});

it('still fails a class that does not extend NativeComponent', function () {
    writeNativeComponents($this->appPath, [
        'ValidateHelper.php' => 'namespace App\NativeComponents; class ValidateHelper {}',
    ]);

    $this->artisan('native:validate')
        ->expectsOutputToContain('Class does not extend NativeComponent')
        ->doesntExpectOutputToContain('not registered')
        ->assertFailed();
});
