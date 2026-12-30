<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\ViewException;
use Native\Mobile\Edge\ComponentRegistry;
use Native\Mobile\Testing\Native;
use Tests\Fixtures\Edge\PartialBadge;
use Tests\Fixtures\Edge\PartialCardChild;
use Tests\Fixtures\Edge\PartialsScreen;

beforeEach(function () {
    app('view')->addLocation(__DIR__.'/../../Fixtures/views');
    Blade::component(PartialBadge::class, 'partial-badge');

    ComponentRegistry::reset();
    ComponentRegistry::components(['partial-card-child' => PartialCardChild::class]);
});

afterEach(function () {
    ComponentRegistry::reset();
});

/** The screen, showing the given view. */
function partialsScreen(string $view)
{
    return Native::test(PartialsScreen::class, ['view' => $view]);
}

it('binds $this to the component in a partial and in a Blade component', function (string $view, string ...$texts) {
    $screen = partialsScreen($view);

    foreach ($texts as $text) {
        $screen->assertSee($text);
    }
})->with([
    'an @include' => ['partial-include', 'screen 0'],
    'an @include in an @include' => ['partial-include-in-include', 'screen 0'],
    'a Blade component and its slot' => ['partial-blade-component', 'Box screen 0', 'Slot screen 0'],
    'a Blade component with a class' => ['partial-class-component', 'red screen 0'],
]);

it('binds $this to the component that a tap in the partial calls', function () {
    partialsScreen('partial-nested')
        ->assertSee('card 0')
        ->assertSee('screen 0')
        ->tap('in-card')
        ->assertSee('card 1')
        ->assertSee('screen 0')
        ->tap('in-screen')
        ->assertSee('card 1')
        ->assertSee('screen 1');
});

it('hands a partial every variable it is passed, whatever its name', function () {
    partialsScreen('partial-passes-variables')->assertSee('a b');
});

it('puts the engine that was there back when the view is done', function (string $view) {
    $engine = app('view.engine.resolver')->resolve('blade');

    partialsScreen($view);

    expect(app('view.engine.resolver')->resolve('blade'))->toBe($engine);
})->with(['partial-include', 'partial-nested']);

it('puts the engine back when a partial fails, and names the partial', function () {
    $engine = app('view.engine.resolver')->resolve('blade');

    expect(fn () => partialsScreen('partial-includes-breaks'))
        ->toThrow(ViewException::class, 'nobody() (View: '.view('partial-breaks')->getPath().')')
        ->and(app('view.engine.resolver')->resolve('blade'))->toBe($engine);
});

it('leaves the views of a Livewire component in a native view to its engine', function () {
    $livewire = new class(app('blade.compiler')) extends CompilerEngine
    {
        protected function evaluatePath($__path, $__data): string
        {
            return 'Livewire';
        }
    };
    app('view.engine.resolver')->register('blade', fn () => $livewire);

    partialsScreen('partial-livewire')->assertSee('Livewire')->assertSee('screen 0');
});

it('leaves $this out of a view rendered outside a native one', function () {
    partialsScreen('partial-include');

    expect(fn () => view('partial-who')->render())->toThrow('Using $this when not in object context');
});
