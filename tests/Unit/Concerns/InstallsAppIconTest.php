<?php

namespace Tests\Unit\Concerns;

use Illuminate\Support\Facades\File;
use Native\Mobile\Concerns\InstallsAppIcon;
use Orchestra\Testbench\TestCase;

class InstallsAppIconTest extends TestCase
{
    use InstallsAppIcon;

    private string $projectPath;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectPath = sys_get_temp_dir().'/nativephp_icon_'.uniqid();
        app()->setBasePath($this->projectPath);
        File::ensureDirectoryExists(public_path());
        $this->directory = base_path('nativephp/ios/NativePHP/Assets.xcassets/AppIcon.appiconset');
        File::copyDirectory(__DIR__.'/../../../resources/xcode/NativePHP/Assets.xcassets/AppIcon.appiconset', $this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->projectPath);

        parent::tearDown();
    }

    public function test_it_installs_appearances_and_removes_stale_artwork_on_rebuild(): void
    {
        $manifest = $this->directory.'/Contents.json';
        $original = File::json($manifest);
        imagepng(imagecreatetruecolor(1024, 1024), public_path('icon.png'));
        $dark = imagecreatetruecolor(1024, 1024);
        imagealphablending($dark, false);
        imagesavealpha($dark, true);
        imagesetpixel($dark, 0, 0, imagecolorallocatealpha($dark, 255, 255, 255, 80));
        imagepng($dark, public_path('icon-dark.png'));
        imagepng(imagecreatetruecolor(1024, 1024), public_path('icon-tinted.png'));

        $this->installIosIcon();

        $images = File::json($manifest)['images'];
        $this->assertSame($original['images'][0], $images[0]);
        $this->assertFileEquals(public_path('icon.png'), $this->directory.'/icon.png');
        foreach ([1 => 'dark', 2 => 'tinted'] as $index => $appearance) {
            $filename = "icon-{$appearance}.png";
            $this->assertSame($filename, $images[$index]['filename']);
            $this->assertSame([['appearance' => 'luminosity', 'value' => $appearance]], $images[$index]['appearances']);
            $this->assertFileEquals(public_path($filename), $this->directory.'/'.$filename);
        }

        File::delete(public_path('icon-tinted.png'));
        $this->installIosIcon();
        $this->assertSame(['icon.png', 'icon-dark.png'], array_column(File::json($manifest)['images'], 'filename'));
        $this->assertFileDoesNotExist($this->directory.'/icon-tinted.png');

        imagepng(imagecreatetruecolor(1024, 512), public_path('icon-dark.png'));
        $this->installIosIcon();
        $this->assertSame($original, File::json($manifest));
        $this->assertFileDoesNotExist($this->directory.'/icon-dark.png');
    }

    public function test_it_keeps_the_template_without_a_valid_default_and_preserves_single_icon_builds(): void
    {
        $manifest = $this->directory.'/Contents.json';
        $original = File::get($manifest);
        $icon = File::get($this->directory.'/icon.png');
        imagepng(imagecreatetruecolor(1024, 1024), public_path('icon-dark.png'));
        $this->installIosIcon();
        $this->assertSame($icon, File::get($this->directory.'/icon.png'));
        $this->assertFileDoesNotExist($this->directory.'/icon-dark.png');

        File::move(public_path('icon-dark.png'), public_path('icon.png'));
        $this->installIosIcon();
        $this->assertSame($original, File::get($manifest));
        $this->assertFileEquals(public_path('icon.png'), $this->directory.'/icon.png');
    }
}
