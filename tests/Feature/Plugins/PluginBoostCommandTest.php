<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Blade;

/**
 * Laravel Boost renders a plugin's guidelines file as Blade, so these tests
 * read the generated file the same way before asserting on it.
 */
function renderedGuidelines(string $pluginPath): string
{
    return Blade::render(file_get_contents($pluginPath.'/resources/boost/guidelines/core.blade.php'));
}

beforeEach(function () {
    $this->pluginPath = sys_get_temp_dir().'/boost-plugin-'.uniqid();
    (new Filesystem)->ensureDirectoryExists($this->pluginPath.'/src/Facades');
    file_put_contents($this->pluginPath.'/src/Facades/HapticPad.php', '<?php');
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->pluginPath);
});

it('writes guidelines from composer.json metadata, without crashing on a bridge function with no description', function () {
    file_put_contents($this->pluginPath.'/composer.json', json_encode([
        'name' => 'acme/haptic-pad',
        'description' => 'Haptic patterns for NativePHP apps',
        'type' => 'nativephp-plugin',
        'autoload' => ['psr-4' => ['Acme\\HapticPad\\' => 'src/']],
    ]));

    // The manifest follows the docs: no name or description, and a bridge
    // function without a description.
    file_put_contents($this->pluginPath.'/nativephp.json', json_encode([
        'namespace' => 'HapticPad',
        'bridge_functions' => [
            ['name' => 'HapticPad.Play', 'ios' => 'HapticPadFunctions.Play', 'android' => 'com.acme.HapticPadFunctions.Play'],
        ],
        'events' => ['Acme\\HapticPad\\Events\\PatternFinished'],
    ]));

    $this->artisan('native:plugin:boost', ['plugin' => $this->pluginPath])->assertSuccessful();

    $guidelines = renderedGuidelines($this->pluginPath);

    expect($guidelines)
        ->toContain('## acme/haptic-pad')
        ->toContain('Haptic patterns for NativePHP apps')
        ->toContain('composer require acme/haptic-pad')
        ->toContain('php artisan native:plugin:register acme/haptic-pad')
        ->toMatch('/^- `HapticPad::play\(\)`$/m')
        ->toMatch('/^use Native\\\\Mobile\\\\Attributes\\\\On;$/m')
        ->toMatch('/^use Acme\\\\HapticPad\\\\Events\\\\PatternFinished;$/m')
        ->toMatch('/^#\[On\(PatternFinished::class\)\]$/m')
        ->not->toContain('OnNative');
});

it('falls back to the manifest for name and description when there is no composer.json', function () {
    file_put_contents($this->pluginPath.'/nativephp.json', json_encode([
        'name' => 'acme/legacy-pad',
        'description' => 'An older manifest',
        'namespace' => 'HapticPad',
        'bridge_functions' => [
            ['name' => 'HapticPad.Play', 'description' => 'Plays a pattern'],
        ],
    ]));

    $this->artisan('native:plugin:boost', ['plugin' => $this->pluginPath])->assertSuccessful();

    expect(renderedGuidelines($this->pluginPath))
        ->toContain('## acme/legacy-pad')
        ->toContain('An older manifest')
        ->toContain('- `HapticPad::play()`: Plays a pattern');
});

it('keeps Blade syntax in plugin descriptions literal', function () {
    file_put_contents($this->pluginPath.'/composer.json', json_encode([
        'name' => 'acme/haptic-pad',
        'description' => 'Use @foreach loops and {{ $vars }} freely, mail support@acme.test',
    ]));
    file_put_contents($this->pluginPath.'/nativephp.json', json_encode([
        'namespace' => 'HapticPad',
        'bridge_functions' => [
            ['name' => 'HapticPad.Play', 'description' => 'Runs @if needed'],
        ],
    ]));

    $this->artisan('native:plugin:boost', ['plugin' => $this->pluginPath])->assertSuccessful();

    expect(renderedGuidelines($this->pluginPath))
        ->toContain('Use @foreach loops and {{ $vars }} freely, mail support@acme.test')
        ->toContain('- `HapticPad::play()`: Runs @if needed');
});

it('scaffolds guidelines and a README that use the NativeComponent #[On] form', function () {
    $path = sys_get_temp_dir().'/boost-scaffold-'.uniqid();

    try {
        $this->artisan('native:plugin:create', [
            'name' => 'acme/haptic-pad',
            '--namespace' => 'HapticPad',
            '--path' => $path,
            '--with-boost' => true,
        ])
            ->expectsQuestion('What type of plugin are you creating?', 'system')
            ->expectsQuestion('Describe your plugin briefly', 'Haptics with @foreach and {{ braces }}')
            ->expectsConfirmation('Install AI agents for plugin development?', 'no')
            ->assertSuccessful();

        expect(renderedGuidelines($path))
            ->toContain('Haptics with @foreach and {{ braces }}')
            ->toContain('php artisan native:plugin:register acme/haptic-pad')
            ->toMatch('/^use Acme\\\\HapticPad\\\\Events\\\\HapticPadCompleted;$/m')
            ->toMatch('/^#\[On\(HapticPadCompleted::class\)\]$/m')
            ->not->toContain('OnNative');

        expect(file_get_contents($path.'/README.md'))
            ->toContain('php artisan native:plugin:register acme/haptic-pad')
            ->toContain('use Native\Mobile\Attributes\On;')
            ->toContain('#[On(HapticPadCompleted::class)]')
            ->not->toContain('Livewire');
    } finally {
        (new Filesystem)->deleteDirectory($path);
    }
});
