<?php

namespace Native\Mobile\Concerns;

use Illuminate\Support\Facades\File;

trait InstallsAppIcon
{
    public function installIosIcon()
    {
        $iconPath = public_path('icon.png');
        $directory = base_path('nativephp/ios/NativePHP/Assets.xcassets/AppIcon.appiconset');
        $hasIcon = File::exists($iconPath) && $this->validateIosIcon($iconPath);

        if ($hasIcon) {
            File::ensureDirectoryExists($directory);
            File::copy($iconPath, $directory.'/icon.png');
        }

        $variants = [];
        $removed = false;
        foreach (['dark', 'tinted'] as $appearance) {
            $filename = "icon-{$appearance}.png";
            $source = public_path($filename);
            $target = $directory.'/'.$filename;

            if ($hasIcon && File::exists($source) && $this->validateIosIcon($source, variant: true)) {
                File::copy($source, $target);
                $variants[$appearance] = $filename;
            } elseif (File::exists($target)) {
                File::delete($target);
                $removed = true;
            }
        }

        // Leave single-icon projects alone unless a previous build installed variants.
        if (! $variants && ! $removed) {
            return;
        }

        $catalog = File::json(__DIR__.'/../../resources/xcode/NativePHP/Assets.xcassets/AppIcon.appiconset/Contents.json');
        foreach ($variants as $appearance => $filename) {
            $catalog['images'][] = [
                ...$catalog['images'][0],
                'filename' => $filename,
                'appearances' => [['appearance' => 'luminosity', 'value' => $appearance]],
            ];
        }

        File::put($directory.'/Contents.json', json_encode($catalog, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function validateIosIcon(string $iconPath, bool $variant = false): bool
    {
        if (! $image = @imagecreatefrompng($iconPath)) {
            return false;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        // Appearance artwork can use transparency, but must fit the exact Xcode slot.
        if ($variant) {
            return $width === 1024 && $height === 1024;
        }

        if ($width !== $height) {
            imagedestroy($image);

            return false;
        }

        if ($width < 1024) {
            imagedestroy($image);

            return false;
        }

        $hasTransparency = false;

        if (imageistruecolor($image) && imagecolortransparent($image) == -1) {
            $samplePoints = [
                [0, 0], [$width - 1, 0], [0, $height - 1], [$width - 1, $height - 1],
                [$width / 2, $height / 2],
                [$width / 4, $height / 4], [$width * 3 / 4, $height * 3 / 4],
            ];

            foreach ($samplePoints as [$x, $y]) {
                $rgba = imagecolorat($image, (int) $x, (int) $y);
                $alpha = ($rgba & 0x7F000000) >> 24;

                if ($alpha > 0) {
                    $hasTransparency = true;
                    break;
                }
            }
        }

        if ($hasTransparency) {
            imagedestroy($image);

            return false;
        }

        imagedestroy($image);

        return true;
    }

    public function installAndroidIcon(): void
    {
        $this->logToFile('Installing Android icon...');
        $iconPath = public_path('icon.png');
        $resDir = base_path('nativephp/android/app/src/main/res/');
        $monochrome = public_path('icon-monochrome.png');
        $hasIcon = File::exists($iconPath);
        $hasMask = $hasIcon && File::exists($monochrome) && @imagecreatefrompng($monochrome) !== false;

        // Only manage our own Android 13 overrides. Leave custom launcher XML alone.
        $marker = '<!-- NativePHP themed icon -->';
        $installMask = false;
        foreach (['ic_launcher', 'ic_launcher_round'] as $name) {
            $source = $resDir."mipmap-anydpi-v26/{$name}.xml";
            $target = $resDir."mipmap-anydpi-v33/{$name}.xml";
            if (File::exists($target) && ! str_contains(File::get($target), $marker)) {
                continue;
            }

            $xml = $hasMask && File::exists($source) ? File::get($source) : '';
            if (! str_contains($xml, '</adaptive-icon>') || str_contains($xml, '<monochrome')) {
                File::delete($target);

                continue;
            }

            File::ensureDirectoryExists(dirname($target));
            $layer = '<monochrome android:drawable="@mipmap/nativephp_ic_launcher_monochrome"/>';
            File::put($target, str_replace('</adaptive-icon>', "    {$marker}\n    {$layer}\n</adaptive-icon>", $xml));
            $installMask = true;
        }

        if (! $installMask) {
            foreach (['png', 'webp'] as $extension) {
                File::delete(File::glob($resDir."mipmap-*/nativephp_ic_launcher_monochrome.{$extension}"));
            }
        }

        if (! $hasIcon) {
            $this->logToFile('  No icon.png found at public/icon.png, skipping');

            return;
        }

        $this->logToFile("  Source icon: $iconPath");

        $format = $this->androidImageFormat();

        $sizes = [
            'mipmap-mdpi' => 48,
            'mipmap-hdpi' => 72,
            'mipmap-xhdpi' => 96,
            'mipmap-xxhdpi' => 144,
            'mipmap-xxxhdpi' => 192,
        ];

        $adaptiveSizes = [
            'mipmap-mdpi' => 108,
            'mipmap-hdpi' => 162,
            'mipmap-xhdpi' => 216,
            'mipmap-xxhdpi' => 324,
            'mipmap-xxxhdpi' => 432,
        ];

        $targets = [
            'ic_launcher' => $iconPath,
            'ic_launcher_round' => $iconPath,
            'ic_launcher_foreground' => $iconPath,
        ];
        if ($installMask) {
            $targets['nativephp_ic_launcher_monochrome'] = $monochrome;
        }

        $this->logToFile('  Generating icon sizes: '.implode(', ', array_keys($sizes)));

        foreach ($sizes as $folder => $size) {
            $dstDir = $resDir.$folder;
            File::ensureDirectoryExists($dstDir);

            foreach ($targets as $basename => $source) {
                $dstPath = $dstDir.'/'.$basename.'.'.$format;

                // Drop any stale resource of the opposite extension so AAPT does
                // not see two entries for the same resource name.
                $stalePath = $dstDir.'/'.$basename.'.'.($format === 'png' ? 'webp' : 'png');
                if (File::exists($stalePath)) {
                    File::delete($stalePath);
                }

                $adaptive = in_array($basename, ['ic_launcher_foreground', 'nativephp_ic_launcher_monochrome'], true);
                $targetSize = $adaptive ? $adaptiveSizes[$folder] : $size;

                $this->resizeImage($source, $dstPath, $targetSize, $targetSize, $format, $adaptive);
            }
        }

        $this->logToFile('  Android icon installed');
    }

    /**
     * Output format for Android resource bitmaps (icons + splash).
     * WebP is significantly smaller than PNG at equivalent quality and is
     * supported natively by AAPT / Android since API 14 (lossless: API 18).
     */
    protected function androidImageFormat(): string
    {
        $format = strtolower((string) config('nativephp.android.image_format', 'png'));

        if ($format === 'webp' && ! function_exists('imagewebp')) {
            // GD compiled without WebP support: fall back to PNG rather than crash.
            return 'png';
        }

        return $format === 'webp' ? 'webp' : 'png';
    }

    private function resizeImage(string $src, string $dst, int $width, int $height, string $format = 'png', bool $adaptive = false): void
    {
        // Accept either PNG or WebP source images so users can supply either.
        $srcImage = $this->readImage($src);
        $srcWidth = imagesx($srcImage);
        $srcHeight = imagesy($srcImage);

        $resized = imagecreatetruecolor($width, $height);
        imagesavealpha($resized, true);
        $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
        imagefill($resized, 0, 0, $transparent);

        // Align the foreground and monochrome artwork on the same 108dp canvas.
        $scaleFactor = $adaptive ? 0.69 : 1.0;

        $srcRatio = $srcWidth / $srcHeight;
        $dstRatio = $width / $height;

        if ($srcRatio > $dstRatio) {
            $newWidth = (int) ($width * $scaleFactor);
            $newHeight = (int) (($width * $scaleFactor) / $srcRatio);
            $offsetX = (int) (($width - $newWidth) / 2);
            $offsetY = (int) (($height - $newHeight) / 2);
        } else {
            $newWidth = (int) (($height * $scaleFactor) * $srcRatio);
            $newHeight = (int) ($height * $scaleFactor);
            $offsetX = (int) (($width - $newWidth) / 2);
            $offsetY = (int) (($height - $newHeight) / 2);
        }

        imagecopyresampled(
            $resized, $srcImage,
            $offsetX, $offsetY, 0, 0,
            $newWidth, $newHeight,
            $srcWidth, $srcHeight
        );

        if ($format === 'webp') {
            // Lossless WebP: preserves alpha and stays visually identical to the
            // source. Roughly 60-90% smaller than an uncompressed PNG.
            imagewebp($resized, $dst, IMG_WEBP_LOSSLESS);
        } else {
            // Level 6 = zlib's default. Level 9 is only ~2% smaller but takes
            // ~20x longer on large splashes; level 0 wrote uncompressed PNGs
            // 5x larger. Lossless either way.
            imagepng($resized, $dst, 6);
        }

        imagedestroy($resized);
        imagedestroy($srcImage);
    }

    /**
     * Load a PNG or WebP source image with GD.
     */
    private function readImage(string $path)
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($ext === 'webp' && function_exists('imagecreatefromwebp')) {
            return imagecreatefromwebp($path);
        }

        return imagecreatefrompng($path);
    }
}
