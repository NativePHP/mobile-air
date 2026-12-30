<?php

namespace Native\Mobile\Support;

use Composer\InstalledVersions;

/**
 * The Composer names this package is published under. NativePHP is becoming
 * SuperNative, so an app has it in vendor/nativephp/mobile or in
 * vendor/supernative/mobile.
 */
class MobilePackage
{
    /**
     * The new name comes first: supernative/mobile replaces nativephp/mobile,
     * and Composer reports a replaced package as installed too.
     *
     * @var list<string>
     */
    public const NAMES = ['supernative/mobile', 'nativephp/mobile'];

    /** @var list<string> */
    public const VENDORS = ['supernative', 'nativephp'];

    /**
     * The name this app has the package installed under.
     */
    public static function name(): string
    {
        foreach (self::NAMES as $name) {
            if (InstalledVersions::isInstalled($name)) {
                return $name;
            }
        }

        return 'nativephp/mobile';
    }

    /**
     * Where the package lives in the app, relative to the project root.
     */
    public static function vendorPath(string $path = ''): string
    {
        return 'vendor/'.self::name().($path === '' ? '' : '/'.$path);
    }

    /**
     * Whether a package is one of ours.
     */
    public static function isFirstParty(string $package): bool
    {
        return in_array(strstr($package, '/', true), self::VENDORS, true);
    }
}
