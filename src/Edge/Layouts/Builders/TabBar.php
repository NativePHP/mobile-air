<?php

namespace Native\Mobile\Edge\Layouts\Builders;

use InvalidArgumentException;
use Native\Mobile\Edge\Elements\BottomBar;
use Native\Mobile\Edge\Elements\BottomNav;
use Native\Mobile\Edge\Elements\BottomNavItem;
use Native\Mobile\Edge\NativeRouter;

/**
 * Fluent builder for the bottom tab bar.
 *
 * Layouts return a TabBar from their tabBar() method:
 *
 *   public function tabBar(NativeComponent $screen): ?TabBar
 *   {
 *       return TabBar::make()
 *           ->add(Tab::link('Home',    '/',        icon: 'home'))
 *           ->add(Tab::link('Browse',  '/browse',  icon: 'search'))
 *           ->add(Tab::link('Profile', '/profile', icon: 'person'));
 *   }
 *
 * The framework converts this to an Elements\BottomNav. Tab items
 * already auto-wire navigation from their `url` attribute via
 * BottomNavItem::resolveProps().
 */
class TabBar
{
    public const MAX_PRESENTATION_IDENTIFIER_LENGTH = 128;

    public const MAX_PRESENTATION_CONFIGURATION_BYTES = 16384;

    public const MAX_PRESENTATION_CONFIGURATION_DEPTH = 8;

    /** @var Tab[] */
    private array $tabs = [];

    /**
     * Pre-built `bottom_nav_item` elements adopted from an inline
     * `<native:bottom-nav>` (see {@see fromElement}). Kept as elements
     * so collector-wired callbacks (`@tap` press handlers, `:url`
     * navigation) survive. Emitted after the builder tabs by
     * {@see tabElements}.
     *
     * @var BottomNavItem[]
     */
    private array $prebuiltTabElements = [];

    private ?string $activeColor = null;

    private ?string $textColor = null;

    private ?string $font = null;

    private ?string $backgroundColor = null;

    private ?string $labelVisibility = null;

    private ?int $labelMaxLines = null;

    private ?float $labelMinScale = null;

    private bool $dark = false;

    private bool $minimizeOnScroll = false;

    private ?string $edgeBlur = null;

    private bool $hideOnPush = true;

    private ?string $presentationIdentifier = null;

    private ?string $presentationConfiguration = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * Reconstruct a TabBar builder from a collected `bottom_nav` element —
     * the bridge that lets an inline `<native:bottom-nav>` in a screen's
     * blade drive the SAME native-chrome path (NativeRootTabs props) the
     * layout builders feed, instead of being drawn as an in-tree element.
     *
     * Maps the element's snake_case props back onto builder state and
     * adopts its `bottom_nav_item` children as pre-built elements
     * (preserving collector-wired callbacks / navigate configs).
     */
    public static function fromElement(BottomNav $element): self
    {
        $bar = new self;
        $props = $element->getRawProps();

        $bar->dark = (bool) ($props['dark'] ?? false);
        $bar->labelVisibility = $props['label_visibility'] ?? null;
        $bar->labelMaxLines = $props['label_max_lines'] ?? null;
        $bar->labelMinScale = $props['label_min_scale'] ?? null;
        $bar->activeColor = $props['active_color'] ?? null;
        $bar->backgroundColor = $props['background_color'] ?? null;
        $bar->textColor = $props['text_color'] ?? null;
        $bar->font = $props['font_name'] ?? null;
        $bar->minimizeOnScroll = (bool) ($props['minimize_on_scroll'] ?? false);
        $bar->edgeBlur = $props['edge_blur'] ?? null;
        $bar->hideOnPush = (bool) ($props['hide_on_push'] ?? true);
        $bar->presentationIdentifier = $props['tab_presentation_id'] ?? null;
        $bar->presentationConfiguration = $props['tab_presentation_configuration'] ?? null;

        foreach ($element->getChildren() as $child) {
            if ($child instanceof BottomNavItem) {
                $bar->prebuiltTabElements[] = $child;
            }
        }

        return $bar;
    }

    public function add(Tab $tab): self
    {
        $this->tabs[] = $tab;

        return $this;
    }

    /**
     * Add a tab that is already an element, after the builder tabs. For
     * callers that wire the element's callbacks themselves.
     */
    public function tabElement(BottomNavItem $item): self
    {
        $this->prebuiltTabElements[] = $item;

        return $this;
    }

    public function activeColor(string $color): self
    {
        $this->activeColor = $color;

        return $this;
    }

    /**
     * Explicit bar background color. Overrides whatever bg `dark()` would
     * pick. Hex strings (e.g. `#0F172A`).
     */
    public function backgroundColor(string $color): self
    {
        $this->backgroundColor = $color;

        return $this;
    }

    /**
     * Color for inactive tab icons + labels. Overrides the gray defaults
     * picked by `dark()`. Active tabs continue to use `activeColor()`.
     *
     * Android: fully honored. iOS: the unselected-item tint is only
     * settable via `UITabBarAppearance`, which iOS 26 ignores for Liquid
     * Glass tab bars — so on iOS 26 inactive tabs keep the system color
     * and this is effectively a no-op.
     */
    public function textColor(string $color): self
    {
        $this->textColor = $color;

        return $this;
    }

    /**
     * Render tab labels in a custom font — a resources/fonts/ file token
     * (e.g. `Inter-Bold`). Overrides the layout's `$font` and the theme's
     * app-wide `font-family` default.
     */
    public function font(string $name): self
    {
        $this->font = $name;

        return $this;
    }

    /**
     * Layout-wide default (from NativeLayout::$font) — applies only when no
     * explicit ->font() was set on this bar.
     */
    public function defaultFont(?string $name): self
    {
        if ($this->font === null && $name !== null) {
            $this->font = $name;
        }

        return $this;
    }

    /**
     * One of "labeled" (default), "selected" (only active shows label),
     * or "unlabeled" (icons only).
     */
    public function labelVisibility(string $mode): self
    {
        $this->labelVisibility = $mode;

        return $this;
    }

    /**
     * Android only. The most lines a label may wrap onto, between words: 1 by default.
     */
    public function labelMaxLines(int $lines): self
    {
        $this->labelMaxLines = max(1, $lines);

        return $this;
    }

    /**
     * Android only. How far labels may shrink together to fit before they're
     * cut off, as a share of their size: 0.3 by default, and 1 never shrinks.
     * Android never shrinks them below 0.1.
     */
    public function labelMinScale(float $scale): self
    {
        $this->labelMinScale = max(0.0, min(1.0, $scale));

        return $this;
    }

    public function dark(bool $dark = true): self
    {
        $this->dark = $dark;

        return $this;
    }

    /**
     * iOS 26+ only. When the user scrolls content down, the tab bar
     * shrinks to a pill and the bottom accessory (if any) moves inline
     * with the active tab — Apple's Music / Podcasts pattern. Tapping a
     * tab or scrolling back to the top re-expands the bar.
     */
    public function minimizeOnScroll(bool $value = true): self
    {
        $this->minimizeOnScroll = $value;

        return $this;
    }

    /**
     * iOS 26+ only. The blur under the tab bar at each tab's root: "soft"
     * (the default, a gradual progressive blur from just above the bar to
     * the bottom of the screen, drawn in place of the system's faint soft
     * edge), "hard" (the system's opaque
     * fade) or "none". It covers whichever page of a pager is showing.
     */
    public function edgeBlur(string $style): self
    {
        $this->edgeBlur = BottomBar::edgeBlurStyle($style)
            ?? throw new InvalidArgumentException('A tab bar\'s edge blur is "soft", "hard" or "none".');

        return $this;
    }

    /**
     * Whether the bar hides on screens pushed inside a tab (a detail screen
     * opened from a tab's root). By default the bar hides on pushed screens
     * on both iOS and Android, and only false is sent to the renderers:
     *
     *   TabBar::make()->hideOnPush(false)   // keep the bar on pushed screens
     *   TabBar::make()->hideOnPush()        // hide it on pushed screens
     *
     * Inline: `<native:bottom-nav :hide-on-push="false">`. A single screen
     * can still override this with `tabBarOptions()->hidden()` (hide) or
     * `->hidden(false)` (keep).
     */
    public function hideOnPush(bool $hide = true): self
    {
        $this->hideOnPush = $hide;

        return $this;
    }

    /**
     * Select a plugin-provided native tab-bar presentation for this layout.
     *
     * NativePHP continues to own the root tabs, selection, callbacks, and
     * navigation stacks. The identifier only selects a registered visual
     * presenter; the bounded JSON configuration contains presenter-specific
     * design tokens.
     */
    public function presentation(string $identifier, array $configuration = []): self
    {
        if (
            strlen($identifier) > self::MAX_PRESENTATION_IDENTIFIER_LENGTH
            || preg_match('/\A[a-z0-9]+(?:[._-][a-z0-9]+)*(?::[a-z0-9]+(?:[._-][a-z0-9]+)*)?\z/', $identifier) !== 1
        ) {
            throw new InvalidArgumentException('Tab presentation identifiers must be lowercase, at most 128 bytes, and use letters, numbers, dots, dashes, underscores, and at most one namespace colon.');
        }

        if ($configuration !== [] && array_is_list($configuration)) {
            throw new InvalidArgumentException('Tab presentation configuration must be a JSON object, not a top-level list.');
        }

        try {
            $json = $configuration === [] ? '{}' : json_encode(
                $configuration,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                self::MAX_PRESENTATION_CONFIGURATION_DEPTH
            );
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Tab presentation configuration must contain bounded, JSON-compatible values: '.$exception->getMessage(), previous: $exception);
        }

        self::assertConfigurationValues($configuration);

        if (strlen($json) > self::MAX_PRESENTATION_CONFIGURATION_BYTES) {
            throw new InvalidArgumentException('Tab presentation configuration may not exceed 16384 encoded bytes.');
        }

        $this->presentationIdentifier = $identifier;
        $this->presentationConfiguration = $json;

        return $this;
    }

    private static function assertConfigurationValues(array $configuration): void
    {
        array_walk_recursive($configuration, static function (mixed $value): void {
            if (is_object($value) || is_resource($value)) {
                throw new InvalidArgumentException('Tab presentation configuration may contain only JSON scalar values, arrays, and null.');
            }

            if (is_float($value) && ! is_finite($value)) {
                throw new InvalidArgumentException('Tab presentation configuration may not contain non-finite numbers.');
            }
        });
    }

    /**
     * Mark the tab that "owns" the current URL as active. Uses
     * longest-prefix matching so a pushed sub-route (e.g.
     * `/syncup-native/chat/123` under a `/syncup-native` Chats tab)
     * still highlights the right tab even when it's not the tab's
     * exact URL — letting native chrome route the pushed level
     * through that tab's NavigationStack instead of replacing the
     * whole layout.
     *
     * Tab URLs that are an exact match OR a prefix of `currentUrl`
     * (where the next char is `/`) are candidates; the longest
     * matching tab wins. This is a superset of the previous
     * exact-match behavior.
     */
    public function highlight(?string $currentUrl, ?string $tabId = null): self
    {
        if ($tabId !== null && $tabId !== '') {
            $matched = null;
            foreach ([...$this->tabs, ...$this->prebuiltTabElements] as $tab) {
                if ($matched === null && $tab->getId() === $tabId) {
                    $matched = $tab;
                }
            }
            if ($matched !== null) {
                foreach ([...$this->tabs, ...$this->prebuiltTabElements] as $tab) {
                    $tab->setActive($tab === $matched);
                }

                return $this;
            }
        }

        if ($currentUrl === null || $currentUrl === '') {
            return $this;
        }

        // Respect an explicit choice: a builder tab marked `->active()`, or
        // an inline `<native:bottom-nav>` item the blade marks `active` —
        // the dev decided, so don't second-guess with URL matching.
        $explicit = array_filter($this->tabs, fn (Tab $tab) => $tab->isExplicitlyActive());
        if ($explicit !== []) {
            foreach ($this->tabs as $tab) {
                $tab->setActive($tab->isExplicitlyActive());
            }

            return $this;
        }
        foreach ($this->prebuiltTabElements as $item) {
            if ($item->isActive()) {
                return $this;
            }
        }

        // Longest-prefix match across builder tabs AND prebuilt inline
        // items, uniformly. A screen opened with a query string still
        // belongs to the tab for its path, but a tab whose own URL has a
        // query matches the full URL, and being longer, wins.
        $bestTab = null;
        $bestLen = -1;
        $currentPath = NativeRouter::pathOf($currentUrl);

        foreach ([...$this->tabs, ...$this->prebuiltTabElements] as $tab) {
            $tab->setActive(false);

            $tabUrl = $tab->getUrl();
            if ($tabUrl === '') {
                continue;
            }

            $isExact = $tabUrl === $currentUrl || $tabUrl === $currentPath;
            $isPrefix = str_starts_with($currentPath, $tabUrl.'/');

            if (($isExact || $isPrefix) && strlen($tabUrl) > $bestLen) {
                $bestTab = $tab;
                $bestLen = strlen($tabUrl);
            }
        }

        if ($bestTab !== null) {
            $bestTab->setActive(true);
        }

        return $this;
    }

    /**
     * Apply imperative state from a screen's $this->setTabBar([...]) call.
     * Keys mirror the builder methods; a null value is ignored. The
     * per-screen keys `hidden` and `highlight` are folded into the
     * screen's TabBarOptions by NativeComponent instead.
     */
    public function mergeState(array $state): self
    {
        if (isset($state['activeColor'])) {
            $this->activeColor = $state['activeColor'];
        }
        if (isset($state['backgroundColor'])) {
            $this->backgroundColor = $state['backgroundColor'];
        }
        if (isset($state['textColor'])) {
            $this->textColor = $state['textColor'];
        }
        if (isset($state['font'])) {
            $this->font = $state['font'];
        }
        if (isset($state['labelVisibility'])) {
            $this->labelVisibility = $state['labelVisibility'];
        }
        if (isset($state['labelMaxLines'])) {
            $this->labelMaxLines((int) $state['labelMaxLines']);
        }
        if (isset($state['labelMinScale'])) {
            $this->labelMinScale((float) $state['labelMinScale']);
        }
        if (isset($state['dark'])) {
            $this->dark = (bool) $state['dark'];
        }
        if (isset($state['minimizeOnScroll'])) {
            $this->minimizeOnScroll = (bool) $state['minimizeOnScroll'];
        }
        if (isset($state['edgeBlur'])) {
            $this->edgeBlur($state['edgeBlur']);
        }
        if (isset($state['hideOnPush'])) {
            $this->hideOnPush = (bool) $state['hideOnPush'];
        }

        return $this;
    }

    /**
     * Serialize the bar's declarative config as an attrs dict suitable
     * for `NativeRootTabs::applyAttributes()` (camelCase keys: `dark`,
     * `activeColor`, `backgroundColor`, `textColor`, `labelVisibility`).
     * Used by the native-chrome rollout path in
     * `NativeComponent::wrapWithNativeChrome()`.
     */
    public function toRootProps(): array
    {
        $attrs = [];
        if ($this->dark) {
            $attrs['dark'] = true;
        }
        if ($this->labelVisibility !== null) {
            $attrs['labelVisibility'] = $this->labelVisibility;
        }
        if ($this->labelMaxLines !== null) {
            $attrs['labelMaxLines'] = $this->labelMaxLines;
        }
        if ($this->labelMinScale !== null) {
            $attrs['labelMinScale'] = $this->labelMinScale;
        }
        if ($this->activeColor !== null) {
            $attrs['activeColor'] = $this->activeColor;
        }
        if ($this->backgroundColor !== null) {
            $attrs['backgroundColor'] = $this->backgroundColor;
        }
        if ($this->textColor !== null) {
            $attrs['textColor'] = $this->textColor;
        }
        if ($this->font !== null) {
            $attrs['fontName'] = $this->font;
        }
        if ($this->minimizeOnScroll) {
            $attrs['minimizeOnScroll'] = true;
        }
        if ($this->edgeBlur !== null) {
            $attrs['edgeBlur'] = $this->edgeBlur;
        }
        if (! $this->hideOnPush) {
            $attrs['hideOnPush'] = false;
        }
        if ($this->presentationIdentifier !== null) {
            $attrs['tabPresentationId'] = $this->presentationIdentifier;
            $attrs['tabPresentationConfiguration'] = $this->presentationConfiguration;
        }

        return $attrs;
    }

    /** @return Tab[] */
    public function getTabs(): array
    {
        return $this->tabs;
    }

    /**
     * Every tab as a ready-to-attach `bottom_nav_item` element —
     * builder-declared tabs first, then any pre-built elements adopted
     * from an inline `<native:bottom-nav>`. This is what the chrome
     * wrapper attaches to the native root (injecting the search corpus
     * into search-role items along the way), so both sources compose
     * uniformly.
     *
     * @return BottomNavItem[]
     */
    public function tabElements(): array
    {
        return [
            ...array_map(fn (Tab $tab) => $tab->toElement(), $this->tabs),
            ...$this->prebuiltTabElements,
        ];
    }

    public function toElement(): BottomNav
    {
        $nav = BottomNav::make();

        $attrs = [];
        if ($this->dark) {
            $attrs['dark'] = true;
        }
        if ($this->labelVisibility !== null) {
            $attrs['labelVisibility'] = $this->labelVisibility;
        }
        if ($this->labelMaxLines !== null) {
            $attrs['labelMaxLines'] = $this->labelMaxLines;
        }
        if ($this->labelMinScale !== null) {
            $attrs['labelMinScale'] = $this->labelMinScale;
        }
        if ($this->activeColor !== null) {
            $attrs['activeColor'] = $this->activeColor;
        }
        if ($this->backgroundColor !== null) {
            $attrs['backgroundColor'] = $this->backgroundColor;
        }
        if ($this->textColor !== null) {
            $attrs['textColor'] = $this->textColor;
        }
        if ($this->font !== null) {
            $attrs['fontName'] = $this->font;
        }
        if ($this->minimizeOnScroll) {
            $attrs['minimizeOnScroll'] = true;
        }
        if ($this->edgeBlur !== null) {
            $attrs['edgeBlur'] = $this->edgeBlur;
        }
        if (! $this->hideOnPush) {
            $attrs['hideOnPush'] = false;
        }
        if ($this->presentationIdentifier !== null) {
            $attrs['tabPresentationId'] = $this->presentationIdentifier;
            $attrs['tabPresentationConfiguration'] = $this->presentationConfiguration;
        }

        $nav->applyAttributes($attrs);

        foreach ($this->tabElements() as $item) {
            $nav->addChild($item);
        }

        return $nav;
    }
}
