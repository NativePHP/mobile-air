<?php

namespace Tests\Unit\Support;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\File;
use Native\Mobile\Support\InstalledTemplate;
use Tests\TestCase;

class InstalledTemplateTest extends TestCase
{
    protected string $platformPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformPath = sys_get_temp_dir().'/nativephp_installed_template_test_'.uniqid();
        File::ensureDirectoryExists($this->platformPath);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->platformPath);

        parent::tearDown();
    }

    public function test_it_records_the_version_of_nativephp_mobile_doing_the_install(): void
    {
        InstalledTemplate::record($this->platformPath);

        $this->assertSame(
            [
                'version' => InstalledVersions::getPrettyVersion('nativephp/mobile'),
                'reference' => InstalledVersions::getReference('nativephp/mobile'),
            ],
            InstalledTemplate::read($this->platformPath)
        );
        $this->assertSame(InstalledTemplate::expected(), InstalledTemplate::read($this->platformPath));
    }

    public function test_nothing_is_recorded_for_a_project_that_was_never_installed(): void
    {
        $this->assertNull(InstalledTemplate::read($this->platformPath));
    }

    public function test_forget_removes_the_record(): void
    {
        InstalledTemplate::record($this->platformPath);

        InstalledTemplate::forget($this->platformPath);

        $this->assertFileDoesNotExist($this->platformPath.'/'.InstalledTemplate::FILE);
    }

    public function test_a_record_it_cannot_read_counts_as_no_record(): void
    {
        $file = $this->platformPath.'/'.InstalledTemplate::FILE;

        foreach (['{"version": nope', '[]', '{"version": ""}', '{"version": 4}', '"4.9.0"'] as $contents) {
            File::put($file, $contents);

            $this->assertNull(InstalledTemplate::read($this->platformPath), "Read a version from: {$contents}");
        }
    }

    public function test_a_record_without_a_reference_still_has_its_version(): void
    {
        File::put($this->platformPath.'/'.InstalledTemplate::FILE, '{"version": "4.9.0"}');

        $this->assertSame(['version' => '4.9.0', 'reference' => null], InstalledTemplate::read($this->platformPath));
    }

    public function test_nothing_is_written_when_the_platform_project_does_not_exist(): void
    {
        $missing = $this->platformPath.'/missing';

        InstalledTemplate::record($missing);

        $this->assertDirectoryDoesNotExist($missing);
    }

    public function test_describe_names_the_commit_only_for_a_branch(): void
    {
        $reference = 'd35a9c4fedabe5b34cdd40cfe5b6a365b3c60081';

        $this->assertSame('4.9.0', InstalledTemplate::describe(['version' => '4.9.0', 'reference' => $reference]));
        $this->assertSame('dev-main (d35a9c4)', InstalledTemplate::describe(['version' => 'dev-main', 'reference' => $reference]));
        $this->assertSame('4.x-dev (d35a9c4)', InstalledTemplate::describe(['version' => '4.x-dev', 'reference' => $reference]));
        $this->assertSame('dev-main', InstalledTemplate::describe(['version' => 'dev-main', 'reference' => null]));
    }
}
