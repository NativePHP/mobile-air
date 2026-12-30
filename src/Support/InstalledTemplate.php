<?php

namespace Native\Mobile\Support;

use Composer\InstalledVersions;

/**
 * Which version of nativephp/mobile the native project in nativephp/ios or
 * nativephp/android was copied from.
 *
 * Kept apart from {@see InstalledBinaries}: `native:install --no-force --skip-php`
 * copies the template again but leaves the binaries and their record alone.
 */
class InstalledTemplate
{
    public const FILE = '.nativephp-template.json';

    public static function expected(): ?array
    {
        if (! InstalledVersions::isInstalled('nativephp/mobile')) {
            return null;
        }

        return [
            'version' => (string) InstalledVersions::getPrettyVersion('nativephp/mobile'),
            'reference' => InstalledVersions::getReference('nativephp/mobile'),
        ];
    }

    public static function record(string $platformPath): void
    {
        $expected = self::expected();

        if ($expected === null || ! is_dir($platformPath)) {
            return;
        }

        file_put_contents(
            self::path($platformPath),
            json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
        );
    }

    public static function forget(string $platformPath): void
    {
        $file = self::path($platformPath);

        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Null for every project installed before this record existed.
     */
    public static function read(string $platformPath): ?array
    {
        $file = self::path($platformPath);

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        if (! is_array($data) || ! is_string($data['version'] ?? null) || $data['version'] === '') {
            return null;
        }

        $reference = $data['reference'] ?? null;

        return [
            'version' => $data['version'],
            'reference' => is_string($reference) && $reference !== '' ? $reference : null,
        ];
    }

    /**
     * `4.10.0`, or `dev-main (d35a9c4)` for a branch, whose version stays put
     * from commit to commit.
     */
    public static function describe(array $template): string
    {
        $version = $template['version'];
        $isBranch = str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');

        return $isBranch && $template['reference'] !== null
            ? $version.' ('.substr($template['reference'], 0, 7).')'
            : $version;
    }

    private static function path(string $platformPath): string
    {
        return rtrim($platformPath, '/\\').DIRECTORY_SEPARATOR.self::FILE;
    }
}
