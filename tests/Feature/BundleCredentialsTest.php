<?php

namespace Tests\Feature;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Native\Mobile\Commands\BuildIosAppCommand;
use Native\Mobile\Traits\PlatformFileOperations;
use Native\Mobile\Traits\PreparesBuild;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;
use ZipArchive;

/**
 * What the app is signed and uploaded with never ends up in the bundle.
 *
 * rsync and zip run for real, so this looks at what a build would ship. Only
 * composer is faked.
 */
class BundleCredentialsTest extends TestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs rsync and zip.');
        }

        $this->root = realpath(sys_get_temp_dir()).'/nativephp_bundle_credentials_test_'.uniqid();
        File::ensureDirectoryExists($this->root);
        app()->setBasePath($this->root);

        config([
            'nativephp.cleanup_env_keys' => [],
            'nativephp.cleanup_exclude_files' => ['storage/logs/laravel.log'],
        ]);

        $this->makeLaravelApp();

        Process::fake([
            'composer *' => Process::result(),
            "'composer' *" => Process::result(),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_android_signing_credentials_never_ship(): void
    {
        (new BundleCredentialsAndroidBuilder)->bundle();

        $this->assertNoSigningCredentials('nativephp/android/app/src/main/assets/laravel_bundle.zip');
    }

    public function test_ios_signing_credentials_never_ship(): void
    {
        $command = new BuildIosAppCommand;
        $command->setLaravel($this->app);

        $input = new ArrayInput([], $command->getDefinition());
        $output = new OutputStyle($input, new BufferedOutput);

        foreach ([
            'input' => $input,
            'output' => $output,
            'components' => new Factory($output),
            'basePath' => $this->root.'/nativephp/ios',
            'logPath' => $this->root.'/nativephp/ios-build.log',
            'containerPath' => $this->root.'/nativephp/ios/NativePHP/',
            'appPath' => $this->root.'/nativephp/ios/laravel/',
            'verbose' => false,
        ] as $property => $value) {
            (new \ReflectionProperty($command, $property))->setValue($command, $value);
        }

        (new \ReflectionMethod($command, 'bundleLaravelApp'))->invoke($command);

        $this->assertNoSigningCredentials('nativephp/ios/NativePHP/app.zip');
    }

    protected function assertNoSigningCredentials(string $bundle): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->root.'/'.$bundle));

        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        $this->assertSame([], array_keys(array_filter($files, fn ($contents) => str_contains((string) $contents, 'leaked'))));
        $this->assertStringContainsString('APP_NAME=Test', $files['.env']);
        $this->assertStringContainsString('APP_NAME=Test', $files['.env.production']);

        // Only the folder in the project root is left out.
        $this->assertArrayHasKey('app/credentials/Login.php', $files);
    }

    protected function makeLaravelApp(): void
    {
        $env = "APP_NAME=Test\nANDROID_KEYSTORE_PASSWORD=leaked\nIOS_DISTRIBUTION_CERTIFICATE_PASSWORD=leaked\n";

        $this->createDirectoryStructure($this->root, [
            '.env' => $env,
            '.env.production' => $env,
            'app/credentials/Login.php' => '<?php',
            'app/release-fixture.bin' => random_bytes(2048),
            'composer.json' => '{}',
            'nativephp/android/app/src/main/assets/.keep' => '',
            'nativephp/ios/NativePHP/.keep' => '',
            'vendor/autoload.php' => '<?php',
            'credentials/app-release-key.jks' => 'leaked',
            'credentials/dist.p12' => 'leaked',
            'credentials/ios-private-key.key' => 'leaked',
            'credentials/play-service-account.json' => 'leaked',
            'app.mobileprovision' => 'leaked',
            'AuthKey_ABC.p8' => 'leaked',
            'dist.p12' => 'leaked',
            'upload.jks' => 'leaked',
            'upload.keystore' => 'leaked',
        ]);
    }
}

class BundleCredentialsAndroidBuilder
{
    use PlatformFileOperations, PreparesBuild {
        prepareLaravelBundle as public bundle;
    }

    public object $components;

    public function __construct()
    {
        $this->components = new class
        {
            public function task(string $title, callable $callback): mixed
            {
                return $callback();
            }

            public function twoColumnDetail(...$args): void {}

            public function warn(...$args): void {}
        };
    }

    protected function logToFile(string $message): void {}

    protected function detectCurrentAppId(): ?string
    {
        return null;
    }

    protected function updateAppId(string $oldAppId, string $newAppId): void {}

    protected function updateLocalProperties(): void {}

    protected function updateVersionConfiguration(): void {}

    protected function updateAppDisplayName(): void {}

    protected function updateDeepLinkConfiguration(): void {}

    protected function updatePermissions(): void {}

    protected function updateIcuConfiguration(): void {}

    protected function updateFirebaseConfiguration(): void {}
}
