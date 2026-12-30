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
 * What the app is signed and uploaded with must never be in the bundle, nor
 * the developer's APP_KEY.
 *
 * rsync and zip run for real, so the assertions reflect what a build would
 * ship. Only composer is faked.
 */
class SigningCredentialsTest extends TestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs rsync and zip.');
        }

        $this->root = realpath(sys_get_temp_dir()).'/nativephp_signing_test_'.uniqid();
        File::ensureDirectoryExists($this->root);
        app()->setBasePath($this->root);

        config(['nativephp.cleanup_exclude_files' => []]);

        $this->makeLaravelApp();

        Process::fake([
            'composer *' => Process::result(),
            "'composer' *" => Process::result(),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            File::deleteDirectory($this->root);
        }

        parent::tearDown();
    }

    public function test_android_signing_credentials_never_ship(): void
    {
        File::ensureDirectoryExists($this->root.'/nativephp/android/app/src/main/assets');

        (new SigningCredentialsAndroidBuilder)->testPrepareLaravelBundle();

        $this->assertNoSigningCredentials($this->root.'/nativephp/android/app/src/main/assets/laravel_bundle.zip');
    }

    public function test_ios_signing_credentials_never_ship(): void
    {
        File::ensureDirectoryExists($this->root.'/nativephp/ios/NativePHP');

        (new SigningCredentialsIosProbe)->bundle();

        $this->assertNoSigningCredentials($this->root.'/nativephp/ios/NativePHP/app.zip');
    }

    protected function makeLaravelApp(): void
    {
        $env = "APP_NAME=Test\nAPP_KEY=leaked\nANDROID_KEYSTORE_PASSWORD=leaked\nIOS_DISTRIBUTION_CERTIFICATE_PASSWORD=leaked\n";

        foreach ([
            '.env' => $env,
            '.env.production' => $env,
            'app/credentials/Login.php' => '<?php',
            'app/release-fixture.bin' => random_bytes(2048),
            'credentials/app-release-key.jks' => 'leaked',
            'credentials/dist.p12' => 'leaked',
            'credentials/ios-private-key.key' => 'leaked',
            'credentials/play-service-account.json' => 'leaked',
            'app.mobileprovision' => 'leaked',
            'AuthKey_ABC.p8' => 'leaked',
            'dist.p12' => 'leaked',
            'upload.jks' => 'leaked',
            'upload.keystore' => 'leaked',
        ] as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->root.'/'.$path));
            File::put($this->root.'/'.$path, $contents);
        }
    }

    protected function assertNoSigningCredentials(string $bundle): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($bundle));

        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        $this->assertSame([], array_keys(array_filter($files, fn ($contents) => str_contains((string) $contents, 'leaked'))));
        $this->assertStringContainsString('APP_NAME=Test', $files['.env']);
        $this->assertStringContainsString('APP_NAME=Test', $files['.env.production']);

        // Only the folder in the project root is left out, and the project
        // itself keeps everything.
        $this->assertArrayHasKey('app/credentials/Login.php', $files);
        $this->assertFileExists($this->root.'/credentials/dist.p12');
        $this->assertFileExists($this->root.'/upload.jks');
    }
}

class SigningCredentialsAndroidBuilder
{
    use PlatformFileOperations, PreparesBuild {
        prepareLaravelBundle as public testPrepareLaravelBundle;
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

class SigningCredentialsIosProbe extends BuildIosAppCommand
{
    public function bundle(): void
    {
        $this->input = new ArrayInput([], $this->getDefinition());
        $this->output = new OutputStyle($this->input, new BufferedOutput);
        $this->components = new Factory($this->output);

        foreach ([
            'logPath' => base_path('nativephp/ios-build.log'),
            'containerPath' => base_path('nativephp/ios/NativePHP/'),
            'appPath' => base_path('nativephp/ios/laravel/'),
            'verbose' => false,
        ] as $property => $value) {
            (new \ReflectionProperty(BuildIosAppCommand::class, $property))->setValue($this, $value);
        }

        (new \ReflectionMethod(BuildIosAppCommand::class, 'bundleLaravelApp'))->invoke($this);
    }
}
