<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\Layouts\Builders\Tab;
use Native\Mobile\Edge\Layouts\Builders\TabBar;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\TailwindParser;
use Native\Mobile\Testing\Native;
use Tests\Fixtures\Edge\ChromeColumnLayout;
use Tests\Fixtures\Edge\ChromeTabsLayout;
use Tests\Fixtures\Edge\TabBarStateScreen;

beforeEach(function () {
    app('view')->addLocation(__DIR__.'/../../Fixtures/views');
});

/** @return array<string, bool> active flag per tab id */
function activeTabs(TabBar $bar): array
{
    $active = [];
    foreach ($bar->getTabs() as $tab) {
        $active[$tab->getId()] = $tab->isActive();
    }

    return $active;
}

// ── Tab::active() ────────────────────────────────────

it('keeps an explicit Tab::active() when the URL matches another tab', function () {
    $bar = TabBar::make()
        ->add(Tab::link('Home', '/'))
        ->add(Tab::link('Inbox', '/inbox')->active())
        ->highlight('/');

    expect(activeTabs($bar))->toBe(['home' => false, 'inbox' => true])
        ->and($bar->tabElements()[1]->isActive())->toBeTrue();
});

it('keeps an explicit Tab::active() when no tab matches the URL', function () {
    $bar = TabBar::make()
        ->add(Tab::link('Home', '/'))
        ->add(Tab::link('Inbox', '/inbox')->active())
        ->highlight('/settings/profile');

    expect(activeTabs($bar))->toBe(['home' => false, 'inbox' => true]);
});

it('lets TabBarOptions::highlight() override an explicit Tab::active()', function () {
    $bar = TabBar::make()
        ->add(Tab::link('Home', '/'))
        ->add(Tab::link('Inbox', '/inbox')->active())
        ->highlight('/inbox', 'home');

    expect(activeTabs($bar))->toBe(['home' => true, 'inbox' => false]);
});

it('still URL-matches when no tab is explicitly active, even after an earlier highlight()', function () {
    // A layout may call highlight() itself; the framework's own call for
    // the real URL must still move the selection.
    $bar = TabBar::make()
        ->add(Tab::link('Home', '/'))
        ->add(Tab::link('Inbox', '/inbox'))
        ->highlight('/')
        ->highlight('/inbox/42');

    expect(activeTabs($bar))->toBe(['home' => false, 'inbox' => true]);
});

// ── setTabBar() ──────────────────────────────────────

it('applies setTabBar() state to the native tab chrome', function () {
    $component = Native::test(TabBarStateScreen::class, layout: ChromeTabsLayout::class);

    // Before: tabBarOptions()'s colour, no imperative state.
    expect($component->tree()['props']['active_color'])->toBe('#111111');

    $props = $component->call('restyle')->tree()['props'];

    expect($props['active_color'])->toBe('#FF0000')
        ->and($props['text_color'])->toBe('#00FF00')
        ->and($props['label_visibility'])->toBe('unlabeled')
        ->and($props['dark'])->toBeTrue()
        ->and($props['tab_highlight'])->toBe('detail');
});

it('hides the tab bar from setTabBar([\'hidden\' => true])', function () {
    Native::test(TabBarStateScreen::class, layout: ChromeTabsLayout::class)
        ->assertTabBarVisible()
        ->call('hideBar')
        ->assertTabBarHidden();
});

it('applies setTabBar() state to the custom-column tab bar', function () {
    Native::test(TabBarStateScreen::class, layout: ChromeColumnLayout::class)
        ->call('restyle')
        ->assertElement('bottom_nav', fn (array $n) => ($n['props']['active_color'] ?? null) === '#FF0000'
            && ($n['props']['label_visibility'] ?? null) === 'unlabeled');
});

// ── :dark merges per key ─────────────────────────────

it('merges a :dark array onto a bg-theme-* dark companion per key', function () {
    TailwindParser::setThemeResolver(fn (string $token) => $token === 'surface' ? '#FFFFFF' : null);
    TailwindParser::setThemeDarkResolver(fn (string $token) => $token === 'surface' ? '#111111' : null);

    try {
        $attrs = NativeElementCollector::resolveAttributes([
            'class' => 'bg-theme-surface',
            'dark' => ['color' => '#EEEEEE'],
        ]);

        expect($attrs['dark'])->toBe(['bg' => '#111111', 'color' => '#EEEEEE'])
            ->and(NativeElementCollector::buildDarkProps($attrs))->toMatchArray([
                'dark_bg_color' => '#111111',
                'dark_color' => '#EEEEEE',
            ]);

        // The explicit attribute still wins for a key both set.
        $attrs = NativeElementCollector::resolveAttributes([
            'class' => 'bg-theme-surface',
            'dark' => ['bg' => '#222222'],
        ]);

        expect($attrs['dark'])->toBe(['bg' => '#222222']);
    } finally {
        TailwindParser::setThemeResolver(null);
        TailwindParser::setThemeDarkResolver(null);
    }
});

// ── Text::bold() ─────────────────────────────────────

it('sends the same weight from bold() as from font-bold', function () {
    $bold = Text::make('Hi')->bold()->toArray(new CallbackRegistry)['props']['font_weight'];

    expect($bold)->toBe(6)
        ->and($bold)->toBe(TailwindParser::parse('font-bold')['fontWeight']);
});
