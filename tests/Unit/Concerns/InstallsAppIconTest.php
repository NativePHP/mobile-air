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

    private function logToFile(string $message): void {}

    public function test_android_themed_icons_use_the_mask_and_revert_to_the_original_launchers(): void
    {
        $res = base_path('nativephp/android/app/src/main/res');
        $templates = __DIR__.'/../../../resources/androidstudio/app/src/main/res/mipmap-anydpi-v26';
        File::copyDirectory($templates, $res.'/mipmap-anydpi-v26');
        imagepng(imagecreatetruecolor(128, 128), public_path('icon.png'));
        $mask = imagecreatetruecolor(128, 128);
        imagealphablending($mask, false);
        imagesavealpha($mask, true);
        imagefilledrectangle($mask, 0, 0, 63, 127, imagecolorallocatealpha($mask, 0, 0, 0, 127));
        imagepng($mask, public_path('icon-monochrome.png'));

        $this->installAndroidIcon();

        foreach (['ic_launcher', 'ic_launcher_round'] as $name) {
            $xml = simplexml_load_file($res."/mipmap-anydpi-v33/{$name}.xml");
            $this->assertSame('@mipmap/nativephp_ic_launcher_monochrome', (string) $xml->monochrome->attributes('android', true)->drawable);
            $this->assertFileEquals($templates."/{$name}.xml", $res."/mipmap-anydpi-v26/{$name}.xml");
        }
        foreach (['mdpi' => 108, 'hdpi' => 162, 'xhdpi' => 216, 'xxhdpi' => 324, 'xxxhdpi' => 432] as $density => $size) {
            $image = imagecreatefrompng($res."/mipmap-{$density}/nativephp_ic_launcher_monochrome.png");
            $this->assertSame([$size, $size], [imagesx($image), imagesy($image)]);
            $this->assertSame(127, imagecolorat($image, $size / 3, $size / 2) >> 24);
            $this->assertSame(0, imagecolorat($image, $size * 2 / 3, $size / 2) >> 24);
        }

        File::delete(public_path('icon-monochrome.png'));
        $this->installAndroidIcon();
        $this->assertSame([], File::glob($res.'/mipmap-anydpi-v33/ic_launcher*.xml'));
        $this->assertSame([], File::glob($res.'/mipmap-*/nativephp_ic_launcher_monochrome.*'));
        $this->assertFileExists($res.'/mipmap-mdpi/ic_launcher.png');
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
