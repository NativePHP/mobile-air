<?php

namespace Native\Mobile\Support;

class BundleExclusions
{
    /** Excluded at any depth, including inside vendor packages. */
    public const ANY_DEPTH = [
        '.git',
        '.github',
        '.claude',
        '.idea',
        '.vscode',
        'node_modules',
        'tests',
        '.DS_Store',
        '.gitignore',
        '.gitattributes',
        '.gitkeep',
        '.editorconfig',
    ];

    /** Project-root paths excluded during copy AND removed during cleanup. */
    public const PROJECT = [
        'nativephp',
        'output',
        'build',
        'dist',
        'artifacts',
        'storage/logs',
        'storage/framework',
        'storage/app/native-build',
        'public/storage',
        'database/database.sqlite',
        '*.js',
        '*.md',
        '*.xml',
        '*.zip',
        '.env.example',

        // What the app is signed and uploaded with. native:credentials keeps
        // it all in credentials/, and some apps have it in the root.
        'credentials',
        '*.jks',
        '*.keystore',
        '*.mobileprovision',
        '*.p12',
        '*.p8',
    ];

    /** Excluded during copy only — kept after composer install regenerates them. */
    public const COPY_ONLY = [
        'bootstrap/cache/*',
    ];

    /** Copied for composer install, removed during cleanup only. */
    public const CLEANUP_ONLY = [
        '*.lock',
        'artisan',
        'auth.json',
    ];

    /**
     * Working directories recreated after the exclusions above have run.
     *
     * Their contents are excluded on purpose, being compiled output and one
     * machine's sessions, but the directories themselves are not optional:
     * composer install runs package:discover in the copied tree, and that
     * boots Laravel.
     */
    public const REQUIRED_DIRECTORIES = [
        'bootstrap/cache',
        'storage/framework/cache',
        'storage/framework/sessions',
        'storage/framework/views',
        // The provider registers this as a view-finder location for every
        // app, and the device's view:cache throws when it is missing.
        // Only native:make-component creates it, so apps without a
        // scaffolded component must still ship the empty dir.
        'resources/views/native',
    ];

    /**
     * Non-runtime patterns matched only inside vendor packages, by file or
     * directory name at any depth. An app can ship any of them anyway by
     * listing the pattern in nativephp.cleanup_keep_vendor_files.
     */
    public const VENDOR_PATTERNS = [
        '*.md',
        'docs',
        '*.yml',
        '*.yaml',
        '*.neon',
        '*.neon.dist',

        // Dependency lock files a package keeps for its own development.
        // Composer and npm never read them from inside vendor/.
        'composer.lock',
        'package-lock.json',
        'yarn.lock',

        // Native plugin sources and prebuilt libraries. The plugin compilers
        // read them from the project's own vendor/ at build time and compile
        // them into the shell. PHP never loads them on the device.
        '*.swift',
        '*.kt',
        '*.kts',
        '*.java',
        '*.gradle',
        '*.m',
        '*.mm',
        '*.a',
        '*.aar',
        '*.jar',
        '*.xcframework',
    ];

    /**
     * Licence and notice files inside vendor packages. They always ship,
     * even when another vendor pattern (*.md) matches them, because most
     * package licences ask for their text to travel with the code. Matched
     * by file or directory name, like VENDOR_PATTERNS.
     */
    public const VENDOR_LICENSE_PATTERNS = [
        'LICENSE*',
        'LICENCE*',
        'COPYING*',
        'NOTICE*',
    ];

    /**
     * VENDOR_PATTERNS without the ones the app asked to keep.
     *
     * @return array<int, string>
     */
    public static function vendorPatterns(): array
    {
        $keep = function_exists('app') && app()->bound('config')
            ? (array) config('nativephp.cleanup_keep_vendor_files', [])
            : [];

        return array_values(array_diff(self::VENDOR_PATTERNS, $keep));
    }

    /** Specific vendor paths to exclude. */
    public const VENDOR_PATHS = [
        'vendor/nativephp/mobile/resources',
        'vendor/supernative/mobile/resources',
        'vendor/*/*/vendor',
        'vendor/endroid',
        'vendor/laravel/pint/builds',
        'vendor/livewire/livewire/src/Features/SupportFileUploads/browser_test_image_big.jpg',
    ];
}
