<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Support\Str;
use Native\Mobile\Traits\CleansEnvFile;
use Tests\TestCase;

/**
 * The bundled .env must never carry the developer's encryption keys, as each
 * device generates its own, or what the app is signed and uploaded with.
 */
class CleansEnvFileTest extends TestCase
{
    /**
     * What the commands read from the environment that may ship. Everything
     * else they read has to be in $alwaysCleanedEnvKeys. If a new name brought
     * you here, add it below only if anyone may see its value.
     */
    private const MAY_SHIP = [
        // The app's own settings.
        'NATIVEPHP_*',
        'BIFROST_APP_ID',

        // Public: both are visible to anyone who has the app.
        'IOS_TEAM_ID',
        'APP_STORE_APP_NAME',

        // Paths on the developer's machine, and what its shell or CI sets.
        'ANDROID_EMULATOR',
        'ANDROID_HOME',
        'ANDROID_SDK_ROOT',
        'JAVA_HOME',
        'HOME',
        'LOCALAPPDATA',
        'USERNAME',
        'USERPROFILE',
        'SHELL_VERBOSITY',
        'CI',
        'GITHUB_ACTIONS',

        // The build sets these for its own later steps. Never in .env.
        'EXTRACTED_PROVISIONING_PROFILE_*',
        'API_PRIVATE_KEYS_DIR',

        // Gradle properties, not environment variables.
        'MYAPP_UPLOAD_*',

        // Laravel's, in the config's own list, which an app may change.
        'DB_PASSWORD',

        // An example in the plugin stub.
        'MY_API_KEY',
    ];

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'env');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    private function clean(string $contents): string
    {
        file_put_contents($this->path, $contents);

        (new class
        {
            use CleansEnvFile;

            public function run(string $path): void
            {
                $this->cleanEnvFile($path);
            }
        })->run($this->path);

        return file_get_contents($this->path);
    }

    public function test_app_keys_are_stripped_even_when_the_config_does_not_list_them(): void
    {
        config(['nativephp.cleanup_env_keys' => []]);

        $cleaned = $this->clean(implode("\n", [
            'APP_NAME=Test',
            'APP_KEY=base64:abc',
            'export APP_KEY=base64:def',
            ' APP_PREVIOUS_KEYS = base64:ghi',
            'APP_KEYBOARD=qwerty',
        ]));

        $this->assertSame("APP_NAME=Test\nAPP_KEYBOARD=qwerty", $cleaned);
    }

    public function test_credentials_are_stripped_however_the_line_is_written(): void
    {
        config(['nativephp.cleanup_env_keys' => []]);

        $cleaned = $this->clean(implode("\n", [
            'APP_NAME=Test',
            'ANDROID_KEYSTORE_PASSWORD=one',
            'export ANDROID_KEY_PASSWORD=two',
            ' FCM_SERVER_KEY = three',
            'APP_KEYBOARD=qwerty',
        ]));

        $this->assertSame("APP_NAME=Test\nAPP_KEYBOARD=qwerty", $cleaned);
    }

    public function test_configured_keys_are_still_stripped(): void
    {
        config(['nativephp.cleanup_env_keys' => ['AWS_*', '*_SECRET']]);

        $cleaned = $this->clean(implode("\n", [
            '# a comment',
            'AWS_BUCKET=one',
            'STRIPE_SECRET=two',
            'ANDROID_KEYSTORE_PASSWORD=three',
            'APP_URL=http://localhost',
        ]));

        $this->assertSame('APP_URL=http://localhost', $cleaned);
    }

    /**
     * Collected from the source, so a credential added to a command later
     * can't be forgotten here.
     */
    public function test_every_credential_the_commands_read_is_stripped(): void
    {
        $root = dirname(__DIR__, 2);
        $code = implode("\n", array_map(file_get_contents(...), [
            ...glob($root.'/src/Commands/*.php'),
            ...glob($root.'/src/Traits/*.php'),
            $root.'/config/nativephp.php',
        ]));

        // Names read or set directly, and names that sound like a credential
        // wherever they are, as some are read through a variable.
        preg_match_all('/\b(?:env|getenv|putenv)\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"=]/', $code, $read);
        preg_match_all('/[\'"]([A-Z][A-Z0-9_]*_(?:KEY|KEYSTORE|PASSWORD|SECRET|TOKEN|CERTIFICATE|PROFILE|CREDENTIAL)[A-Z0-9_]*)[\'"]/', $code, $named);

        $names = collect([...$read[1], ...$named[1]])
            ->unique()
            ->reject(fn (string $name) => Str::is(self::MAY_SHIP, $name))
            ->values();

        // The search still finds each kind of credential.
        foreach ([
            'ANDROID_KEYSTORE_PASSWORD',
            'APP_STORE_API_ISSUER_ID',
            'APP_STORE_API_KEY_PATH',
            'FCM_SERVER_KEY',
            'GOOGLE_SERVICE_ACCOUNT_KEY',
            'IOS_CERTIFICATE_P12_BASE64',
            'IOS_DISTRIBUTION_CERTIFICATE_PASSWORD',
            'IOS_DISTRIBUTION_PROVISIONING_PROFILE',
        ] as $name) {
            $this->assertContains($name, $names);
        }

        // As in an app that published its config before these were known.
        config(['nativephp.cleanup_env_keys' => []]);

        $cleaned = $this->clean("APP_NAME=Test\n".$names->map(fn (string $name) => "{$name}=\"secret\"")->join("\n"));

        $this->assertSame('APP_NAME=Test', $cleaned);
    }

    public function test_settings_that_only_look_like_credentials_are_kept(): void
    {
        config(['nativephp.cleanup_env_keys' => []]);

        $env = implode("\n", [
            'NATIVEPHP_APP_ID=com.example.app',
            'IOS_TEAM_ID=ABCDE12345',
            'APP_STORE_APP_NAME=Example',
            'APP_STORE_URL=https://example.com',
            'ANDROID_KEYBOARD=qwerty',
            'GOOGLE_MAPS_KEY=public',
        ]);

        $this->assertSame($env, $this->clean($env));
    }

    public function test_a_value_that_spans_lines_is_stripped_or_kept_as_a_whole(): void
    {
        config(['nativephp.cleanup_env_keys' => []]);

        $cleaned = $this->clean(implode("\r\n", [
            'APP_NAME=Test',
            'IOS_DISTRIBUTION_CERTIFICATE="MIIKfirst',
            'MIIKsecond',
            'MIIKlast=="',
            '',
            'PUBLIC_KEY="-----BEGIN PUBLIC KEY-----',
            '# not a comment',
            '',
            '-----END PUBLIC KEY-----"',
            'APP_URL=http://localhost',
        ]));

        $this->assertStringNotContainsString('MIIK', $cleaned);
        $this->assertSame([
            'APP_NAME' => 'Test',
            'PUBLIC_KEY' => "-----BEGIN PUBLIC KEY-----\n# not a comment\n\n-----END PUBLIC KEY-----",
            'APP_URL' => 'http://localhost',
        ], Dotenv::parse($cleaned));
    }
}
