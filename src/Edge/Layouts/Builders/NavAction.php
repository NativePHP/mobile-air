<?php

namespace Native\Mobile\Edge\Layouts\Builders;

use InvalidArgumentException;
use Native\Mobile\Concerns\HasPlatformIcon;
use Native\Mobile\Edge\Elements\TopBarAction;

/**
 * Fluent builder for a top-bar action (right-side icon buttons).
 *
 * Usage:
 *   NavAction::make('save')->icon('save')->press('save');
 *
 *   NavAction::make('mute')
 *       ->icon(ios: Ios::BellSlash, android: Android::NotificationsOff)
 *       ->press('mute');
 */
class NavAction
{
    use HasPlatformIcon;

    private string $id;

    private ?string $label = null;

    private ?string $a11yLabel = null;

    private ?string $url = null;

    private ?string $image = null;

    private ?string $imageShape = null;

    private ?string $subtitle = null;

    private ?string $event = null;

    private ?string $press = null;

    private bool $destructive = false;

    private bool $disabled = false;

    private bool $checked = false;

    private ?string $badge = null;

    /**
     * Marks this action as a visual divider rather than a tappable row.
     * Use [divider] to construct one — when set, the renderer emits a
     * separator line in place of a `Button` / `DropdownMenuItem`. All
     * other props (icon, label, press, …) are ignored on a divider.
     */
    private bool $isDivider = false;

    /** @var NavAction[] — sub-items rendered as a SwiftUI `Menu` when set. */
    private array $items = [];

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    public static function make(string $id): self
    {
        return new self($id);
    }

    /**
     * Visual divider for use inside `items()`.
     *
     *   NavAction::make('more')->items([
     *       NavAction::make('mute')->...,
     *       NavAction::divider(),
     *       NavAction::make('delete')->destructive()->...,
     *   ])
     *
     * Renders as `Divider()` (iOS Menu) / `HorizontalDivider()` (Compose
     * DropdownMenu). The id is just a sentinel — never seen by users.
     */
    public static function divider(): self
    {
        $div = new self('divider');
        $div->isDivider = true;

        return $div;
    }

    /**
     * Show a remote image (e.g. the signed-in user's avatar) in a small
     * circle instead of the icon. The icon still shows while the image
     * loads and if it fails, so set one too. Empty strings are ignored, so
     * `->image($user->avatarUrl ?? '')` falls back to the icon cleanly.
     * `imageShape('rounded')` cuts it to a rounded square instead.
     */
    public function image(?string $url): self
    {
        $this->image = ($url === null || trim($url) === '') ? null : $url;

        return $this;
    }

    /**
     * The shape an `image()` is cut to: `circle` (the default) or
     * `rounded`, a square with rounded corners, for things like an
     * organisation's logo that shouldn't be cropped to a circle.
     *
     *   NavAction::make('acme')->label('Acme')->icon('building')
     *       ->image($org->logoUrl)->imageShape('rounded');
     *
     * mobile-ui's `:menu`, `:context-menu` and `:trailing-menu` rows draw
     * it; the top bar's own buttons and menus don't yet.
     */
    public function imageShape(string $shape): self
    {
        if (! in_array($shape, ['circle', 'rounded'], true)) {
            throw new InvalidArgumentException("Image shape must be 'circle' or 'rounded', not '{$shape}'.");
        }

        $this->imageShape = $shape;

        return $this;
    }

    /**
     * A second, smaller line under the label of a menu row, such as an
     * account's handle under its name. mobile-ui's `:menu`,
     * `:context-menu` and `:trailing-menu` rows draw it; the top bar's own
     * buttons and menus don't yet. Null or an empty string clears it.
     */
    public function subtitle(?string $subtitle): self
    {
        $this->subtitle = ($subtitle === null || $subtitle === '') ? null : $subtitle;

        return $this;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * Screen-reader label for icon-only actions (wire key `a11y_label`).
     * Icon-only top-bar buttons are otherwise unlabeled for VoiceOver /
     * TalkBack — set this whenever no visible `label()` is given.
     */
    public function a11yLabel(string $label): self
    {
        $this->a11yLabel = $label;

        return $this;
    }

    public function url(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function event(string $event): self
    {
        $this->event = $event;

        return $this;
    }

    public function press(string $method): self
    {
        $this->press = $method;

        return $this;
    }

    /**
     * Mark a menu item as destructive — iOS renders the label in red
     * via `Button(role: .destructive)`. Use for "Delete", "Block",
     * "Clear history" style entries.
     */
    public function destructive(bool $value = true): self
    {
        $this->destructive = $value;

        return $this;
    }

    /**
     * Grey the action out and ignore taps — for actions that are sometimes
     * unavailable (undo with nothing to undo, save with no changes).
     * Attributes are reactive, so `->disabled(! $this->canUndo)` updates
     * live as the screen's state changes.
     */
    public function disabled(bool $value = true): self
    {
        $this->disabled = $value;

        return $this;
    }

    /**
     * Show a tick beside a menu item, for the option a menu has picked or
     * a setting that is on. Attributes are reactive, so
     * `->checked($this->postAs === 'acme')` follows the screen's state.
     *
     *   NavAction::make('show_done')->label('Show completed')
     *       ->checked($this->showDone)->press('toggleDone');
     *
     * mobile-ui's `:menu`, `:context-menu` and `:trailing-menu` rows draw
     * it; the top bar's own menus don't yet.
     */
    public function checked(bool $value = true): self
    {
        $this->checked = $value;

        return $this;
    }

    /**
     * A count or short text, such as 3 or 'New', on the action's icon:
     * a system badge on the toolbar item (iOS 27+, a drawn one before) and a Material 3
     * `BadgedBox` (Android). Null, 0 and '' show no badge; counts above
     * 999 show 999+. VoiceOver and TalkBack read it after the action's
     * label, so a label that names the exact count still helps past 999.
     *
     *   NavAction::make('messages')->icon('message')
     *       ->badge($unread)->a11yLabel("Messages, {$unread} unread");
     */
    public function badge(int|string|null $value): self
    {
        $this->badge = TopBarAction::badgeText($value);

        return $this;
    }

    /**
     * Attach sub-items so this action renders as a pull-down menu instead
     * of a plain button. Tapping the bar's icon reveals a SwiftUI `Menu`
     * (iOS) / Compose `DropdownMenu` (Android) of these items. Each
     * sub-item is itself a `NavAction` — so it carries `label()`, `icon()`,
     * `press()` like a top-level action.
     *
     *   NavAction::make('more')
     *       ->icon('ellipsis')
     *       ->items([
     *           NavAction::make('mute')->label('Mute')->icon('bell.slash')->press('mute'),
     *           NavAction::make('block')->label('Block')->icon('hand.raised')->press('block'),
     *       ]);
     *
     * @param  NavAction[]  $items
     */
    public function items(array $items): self
    {
        $this->items = $items;

        return $this;
    }

    /**
     * Build the underlying Element.
     */
    public function toElement(): TopBarAction
    {
        $action = TopBarAction::make();

        $attrs = ['id' => $this->id];

        // Divider sentinel — strip everything else so the renderer just
        // sees `divider: true` and emits a separator line, no row.
        if ($this->isDivider) {
            $attrs['divider'] = true;
            $action->applyAttributes($attrs);

            return $action;
        }

        if (($icon = $this->resolvedIcon()) !== null) {
            $attrs['icon'] = $icon;
            if (($variant = $this->resolvedMaterialVariant()) !== null) {
                $attrs['material_variant'] = $variant;
            }
        }
        if ($this->label !== null) {
            $attrs['label'] = $this->label;
        }
        if ($this->url !== null) {
            $attrs['url'] = $this->url;
        }
        if ($this->image !== null) {
            $attrs['image'] = $this->image;
        }
        if ($this->imageShape !== null) {
            $attrs['image_shape'] = $this->imageShape;
        }
        if ($this->subtitle !== null) {
            $attrs['subtitle'] = $this->subtitle;
        }
        if ($this->event !== null) {
            $attrs['event'] = $this->event;
        }
        if ($this->destructive) {
            $attrs['destructive'] = true;
        }
        if ($this->disabled) {
            $attrs['disabled'] = true;
        }
        if ($this->checked) {
            $attrs['checked'] = true;
        }
        if ($this->badge !== null) {
            $attrs['badge'] = $this->badge;
        }

        $action->applyAttributes($attrs);

        if ($this->a11yLabel !== null) {
            $action->a11yLabel($this->a11yLabel);
        }

        if ($this->press !== null) {
            $action->onPress($this->press);
        }

        // Sub-items become child TopBarAction elements. The renderer
        // reads them and substitutes a `Menu` for the trailing button
        // when this list is non-empty.
        foreach ($this->items as $item) {
            $action->addChild($item->toElement());
        }

        return $action;
    }
}
