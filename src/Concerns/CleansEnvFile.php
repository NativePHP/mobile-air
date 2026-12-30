<?php

namespace Native\Mobile\Concerns;

use Dotenv\Parser\Lines;

trait CleansEnvFile
{
    /**
     * Removed whatever the app's config says. Each device generates its own
     * encryption key, so the developer's must never ship in the bundle. The
     * rest is what the app is signed and uploaded with. Only the build
     * commands read it, in the developer's terminal.
     */
    protected array $alwaysCleanedEnvKeys = [
        'APP_KEY',
        'APP_PREVIOUS_KEYS',
        'ANDROID_KEYSTORE_*',
        'ANDROID_KEY_*',
        'APP_STORE_API_*',
        'FCM_SERVER_KEY',
        'GOOGLE_SERVICE_ACCOUNT_KEY',
        'IOS_*CERTIFICATE*',
        'IOS_*PROVISIONING_PROFILE*',
    ];

    /**
     * Clean the .env in a staged app, and any .env.production or the like
     * next to it. Those ship too, though the device only reads .env.
     */
    protected function cleanEnvFiles(string $directory): void
    {
        $directory = rtrim($directory, '/\\');

        foreach (scandir($directory) ?: [] as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;

            if (($name === '.env' || str_starts_with($name, '.env.')) && is_file($path)) {
                $this->cleanEnvFile($path);
            }
        }
    }

    protected function cleanEnvFile(string $path): void
    {
        $cleanUpKeys = array_merge(
            config('nativephp.cleanup_env_keys', []),
            $this->alwaysCleanedEnvKeys,
        );

        // Lines is what Laravel's own .env loader uses. It drops comments and
        // keeps a quoted value that spans lines, such as a base64 certificate,
        // in one piece, so none of it is left behind when its key is removed.
        $contents = collect(Lines::process(preg_split('/\r\n|\n|\r/', file_get_contents($path))))
            ->reject(function (string $entry) use ($cleanUpKeys) {
                $key = str($entry)->before('=')->replaceMatches('/^\s*(export\s+)?/', '')->trim();

                return $key->is($cleanUpKeys);
            })
            ->join("\n");

        file_put_contents($path, $contents);
    }
}
