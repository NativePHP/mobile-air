<?php

namespace Native\Mobile\Edge\Elements;

use InvalidArgumentException;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Element;
use Native\Mobile\Icon\AndroidSymbol;
use Native\Mobile\Icon\Icon;
use Native\Mobile\Icon\IconResolver;
use Native\Mobile\Icon\IosSymbol;

class TopBarAction extends Element
{
    protected string $type = 'top_bar_action';

    protected array $props = [];

    /**
     * Platform icon overrides (`:ios-icon` / `:android-icon`, or the
     * `<icon>`-style `:ios` / `:android`) — enum case or raw string,
     * resolved against the shared `icon` fallback at serialization.
     */
    private IosSymbol|string|null $iosIcon = null;

    /** Screen-swap transition for the URL auto-navigate (see applyAttributes). */
    private ?string $urlTransition = null;

    private AndroidSymbol|string|null $androidIcon = null;

    public static function make(): static
    {
        return new static;
    }

    /**
     * The text a `badge` attribute shows: null for no badge (null, 0 or
     * ''), 999+ for counts above 999, otherwise the value as written.
     */
    public static function badgeText(int|string|null $value): ?string
    {
        return match (true) {
            $value === null, $value === 0, $value === '' => null,
            is_int($value) && $value < 0 => throw new InvalidArgumentException('A top bar action badge must not be negative.'),
            is_int($value) && $value > 999 => '999+',
            default => (string) $value,
        };
    }

    public function applyAttributes(array $attrs): void
    {
        if (isset($attrs['material-variant']) && ! isset($attrs['material_variant'])) {
            $attrs['material_variant'] = $attrs['material-variant'];
        }
        if (isset($attrs['show-label']) && ! isset($attrs['show_label'])) {
            $attrs['show_label'] = $attrs['show-label'];
        }
        if (isset($attrs['image-shape']) && ! isset($attrs['image_shape'])) {
            $attrs['image_shape'] = $attrs['image-shape'];
        }

        foreach (['id', 'icon', 'material_variant', 'label', 'url', 'event', 'image', 'image_shape', 'subtitle'] as $key) {
            if (isset($attrs[$key])) {
                $this->props[$key] = $attrs[$key];
            }
        }

        // Screen-swap transition for the auto-wired URL navigation
        // (e.g. `transition="slide_from_bottom"` for a modal-style push).
        if (isset($attrs['transition'])) {
            $this->urlTransition = (string) $attrs['transition'];
        }

        $this->iosIcon = $attrs['ios-icon'] ?? $attrs['iosIcon'] ?? $attrs['ios'] ?? $this->iosIcon;
        $this->androidIcon = $attrs['android-icon'] ?? $attrs['androidIcon'] ?? $attrs['android'] ?? $this->androidIcon;
        if (isset($attrs['destructive'])) {
            $this->props['destructive'] = (bool) $attrs['destructive'];
        }
        if (isset($attrs['show_label'])) {
            $this->props['show_label'] = (bool) $attrs['show_label'];
        }
        if (isset($attrs['disabled'])) {
            $this->props['disabled'] = (bool) $attrs['disabled'];
        }
        if (isset($attrs['divider'])) {
            $this->props['divider'] = (bool) $attrs['divider'];
        }
        if (isset($attrs['checked'])) {
            $this->props['checked'] = (bool) $attrs['checked'];
        }
        if (array_key_exists('badge', $attrs)) {
            $badge = $attrs['badge'];
            // A Blade attribute arrives as a string; treat a numeric one as a count.
            $badge = is_string($badge) && preg_match('/^-?\d+$/', $badge) ? (int) $badge : $badge;
            $badge = self::badgeText($badge);
            if ($badge === null) {
                unset($this->props['badge']);
            } else {
                $this->props['badge'] = $badge;
            }
        }
    }

    protected function resolveProps(CallbackRegistry $registry): array
    {
        $shared = $this->props['icon'] ?? null;
        if ($shared instanceof \BackedEnum) {
            $shared = (string) $shared->value;
        }
        $resolved = IconResolver::resolve($shared, $this->iosIcon, $this->androidIcon);
        if ($resolved['icon'] !== null) {
            $this->props['icon'] = $resolved['icon'];
            if ($resolved['variant'] !== null && ! isset($this->props['material_variant'])) {
                $this->props['material_variant'] = $resolved['variant'];
            }
        }
        // An explicit `material-variant` attr means nothing to a custom icon.
        if (Icon::isCustom($this->props['icon'] ?? null)) {
            unset($this->props['material_variant']);
        }

        if (! empty($this->props['url']) && $this->pressMethod === null) {
            $this->setNavigateConfig([
                'type' => 'navigate',
                'uri' => $this->props['url'],
                'data' => [],
                'transition' => $this->urlTransition ?? 'none',
            ]);
        }

        return $this->props;
    }
}
