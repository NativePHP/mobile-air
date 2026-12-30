<?php

namespace Tests\Unit\Concerns;

use Illuminate\Support\Facades\File;
use Native\Mobile\Support\InstalledBinaries;
use Native\Mobile\Support\InstalledTemplate;
use Tests\Support\BinariesInstaller;
use Tests\TestCase;

class InstallsRecordTemplateTest extends TestCase
{
    protected string $projectPath;

    protected BinariesInstaller $installer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectPath = sys_get_temp_dir().'/nativephp_install_template_test_'.uniqid();
        File::ensureDirectoryExists($this->projectPath.'/nativephp/ios');
        File::ensureDirectoryExists($this->projectPath.'/nativephp/android');
        app()->setBasePath($this->projectPath);

        $this->installer = new BinariesInstaller;
        $this->installer->forcing = false;
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->projectPath);

        parent::tearDown();
    }

    public function test_creating_the_xcode_project_records_the_template(): void
    {
        $this->vendorTemplate('xcode', 'NativePHP.xcodeproj/project.pbxproj');

        $this->installer->createIos();

        $this->assertFileExists($this->projectPath.'/nativephp/ios/NativePHP.xcodeproj/project.pbxproj');
        $this->assertSame(InstalledTemplate::expected(), InstalledTemplate::read($this->projectPath.'/nativephp/ios'));
    }

    public function test_creating_the_android_project_records_the_template(): void
    {
        $this->vendorTemplate('androidstudio', 'settings.gradle.kts');

        $this->installer->createAndroid();

        $this->assertFileExists($this->projectPath.'/nativephp/android/settings.gradle.kts');
        $this->assertSame(InstalledTemplate::expected(), InstalledTemplate::read($this->projectPath.'/nativephp/android'));
    }

    /**
     * `--no-force --skip-php` copies the template and nothing else, so the
     * binaries record must stay as it was.
     */
    public function test_copying_the_template_leaves_the_binaries_record_alone(): void
    {
        $this->vendorTemplate('androidstudio', 'settings.gradle.kts');
        File::put($this->projectPath.'/nativephp/android/'.InstalledBinaries::FILE, '{"release": "3.1.0"}');

        $this->installer->createAndroid();

        $this->assertSame(
            ['release' => '3.1.0', 'branch' => 'main'],
            InstalledBinaries::read($this->projectPath.'/nativephp/android')
        );
    }

    public function test_a_failed_copy_leaves_no_record(): void
    {
        $this->writeTemplate('ios', '4.9.0');
        $this->writeTemplate('android', '4.9.0');

        // Nothing in vendor to copy from.
        $this->installer->createIos();

        try {
            $this->installer->createAndroid();
            $this->fail('Copying a missing Android template should throw.');
        } catch (\RuntimeException) {
        }

        $this->assertNull(InstalledTemplate::read($this->projectPath.'/nativephp/ios'));
        $this->assertNull(InstalledTemplate::read($this->projectPath.'/nativephp/android'));
    }

    private function vendorTemplate(string $template, string $file): void
    {
        $path = $this->projectPath.'/vendor/nativephp/mobile/resources/'.$template.'/'.$file;

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $file);
    }

    private function writeTemplate(string $platform, string $version): void
    {
        File::put(
            $this->projectPath.'/nativephp/'.$platform.'/'.InstalledTemplate::FILE,
            json_encode(['version' => $version, 'reference' => null])
        );
    }
}
