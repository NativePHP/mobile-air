<?php

namespace Native\Mobile\Support\Ios;

/**
 * The provisioning profiles installed for app extension targets, keyed by the
 * extension's bundle ID.
 *
 * `native:package` installs them and `native:build` (called from it, in the
 * same process) assigns them to targets, so they travel in the environment the
 * same way the main app's EXTRACTED_PROVISIONING_PROFILE_UUID does.
 */
class ExtensionProvisioningProfiles
{
    public const ENV = 'EXTRACTED_EXTENSION_PROVISIONING_PROFILES';

    /**
     * Where to find extension profiles: a directory of .mobileprovision files.
     */
    public const PATH_ENV = 'IOS_EXTENSION_PROVISIONING_PROFILES_PATH';

    /**
     * @param  array<string, string>  $profiles  Profile UUID keyed by bundle ID.
     */
    public static function record(array $profiles): void
    {
        putenv(self::ENV.'='.json_encode($profiles));
    }

    public static function forget(): void
    {
        putenv(self::ENV);
    }

    /**
     * @return array<string, string> Profile UUID keyed by bundle ID.
     */
    public static function all(): array
    {
        $json = getenv(self::ENV);

        if (! is_string($json) || $json === '') {
            return [];
        }

        $profiles = json_decode($json, true);

        return is_array($profiles) ? array_filter($profiles, 'is_string') : [];
    }
}
