<?php

namespace Tests\Support;

use GuzzleHttp\Client;
use Native\Mobile\Concerns\InstallsAndroid;
use Native\Mobile\Concerns\InstallsIos;
use Native\Mobile\Concerns\TracksInstallFailures;

/**
 * Runs the real binary installers outside InstallCommand, with the parts of
 * the console a test doesn't care about stubbed out.
 */
class BinariesInstaller
{
    use InstallsAndroid, InstallsIos, TracksInstallFailures;

    /** Downloads go through this when set, so a test can serve the archive. */
    public ?Client $client = null;

    public string $phpVersion = '8.4';

    public ?array $versionsManifest = null;

    public bool $forcing = true;

    public object $components;

    public function __construct()
    {
        $this->components = new class
        {
            public function task(string $title, callable $callback): mixed
            {
                return $callback();
            }

            public function twoColumnDetail(mixed ...$args): void {}

            public function warn(mixed ...$args): void {}
        };
    }

    public function option(string $key): mixed
    {
        return false;
    }

    public function installIos(): void
    {
        $this->iosPath = base_path('nativephp/ios');
        $this->installPHPIos();
    }

    public function installAndroid(): void
    {
        $this->installPHPAndroid();
    }

    public function createIos(): void
    {
        $this->iosPath = base_path('nativephp/ios');
        $this->createXcodeProject();
    }

    public function createAndroid(): void
    {
        $this->createAndroidStudioProject();
    }

    protected function binariesClient(): Client
    {
        return $this->client ?? new Client;
    }

    /** @return string[] */
    public function failures(): array
    {
        return $this->installFailures;
    }
}
