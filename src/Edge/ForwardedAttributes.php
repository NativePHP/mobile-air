<?php

namespace Native\Mobile\Edge;

use Illuminate\View\ComponentAttributeBag;

/**
 * The attributes that a Blade component hands to a native tag in its view:
 *
 *     <native:textarea class="p-4" {{ $attributes }} />
 *
 * Blade keeps the attributes as they are written on the component,
 * so here they get the names a native tag compiles to. They win
 * over what the tag has, as they do on a tag of Blade's, and
 * their classes come after the classes of the tag itself.
 */
final class ForwardedAttributes
{
    /**
     * The attributes of a native tag, with those it echoes over them.
     *
     * @internal Called by compiled views, for a tag that has an echo.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function over(array $attributes, mixed ...$echoes): array
    {
        foreach ($echoes as $echo) {
            foreach (self::read($echo) as $name => $value) {
                if ($name === 'class' && isset($attributes['class'])) {
                    $value = trim($attributes['class'].' '.$value);
                }

                $attributes = array_replace($attributes, self::compile($name, $value));
            }
        }

        return self::withModel($attributes);
    }

    /**
     * Blade escapes the strings of a bag for HTML, so they're decoded.
     * Any other echo has the attributes in its text, as it would in
     * HTML: `{{ $busy ? 'disabled' : '' }}` disables or doesn't.
     *
     * @return array<string, mixed>
     */
    private static function read(mixed $echo): array
    {
        if ($echo instanceof ComponentAttributeBag) {
            $attributes = $echo->getAttributes();
        } else {
            preg_match_all('/([^\s="\']+)(?:\s*=\s*(?|"([^"]*)"|\'([^\']*)\'))?/', (string) $echo, $matches, PREG_UNMATCHED_AS_NULL);

            $attributes = array_map(fn (?string $value) => $value ?? true, array_combine($matches[1], $matches[2]));
        }

        return array_map(fn (mixed $value) => is_string($value) ? htmlspecialchars_decode($value, ENT_QUOTES) : $value, $attributes);
    }

    /**
     * What one attribute is on a native tag.
     *
     * @return array<string, mixed>
     */
    private static function compile(string $name, mixed $value): array
    {
        // A name without an `@` or a colon is the same on a native tag.
        if (strpbrk($name, '@:') === false) {
            return [$name => $value];
        }

        [$directive, $modifiers] = array_pad(explode('.', $name, 2), 2, '');

        return match ($directive) {
            'native:model', '@model' => self::model((string) $value, $modifiers),
            'native:poll' => ['native-poll' => NativeTagPrecompiler::pollMs(is_string($value) ? $value : $modifiers)],
            '@navigate' => self::navigation($value, $modifiers),
            default => [NativeTagPrecompiler::compiledName($name) => $value],
        };
    }

    /**
     * A `@navigate` on a component's tag is bound to its route already.
     * One from PHP, as in `merge(['@navigate' => '/home'])`, is just
     * a route, so it's bound here with the modifiers in its name.
     *
     * @return array<string, mixed>
     */
    private static function navigation(mixed $route, string $modifiers): array
    {
        if ($route === null || $route === false) {
            return [];
        }

        if (! is_array($route)) {
            $navigation = NativeTagPrecompiler::navigation(explode('.', $modifiers));
            $route = NativeTagPrecompiler::nav(...$navigation, uri: $route === true ? '' : (string) $route);
        }

        return ['_navigate' => $route];
    }

    /**
     * What `native:model` is on the tag itself. The view of a Blade
     * component has none of the screen's variables, so its value
     * is read from the component that is rendering that view.
     *
     * @return array<string, mixed>
     */
    private static function model(string $path, string $modifiers): array
    {
        if ($path === '') {
            return [];
        }

        [$property, $key] = array_pad(explode('.', $path, 2), 2, null);
        [$syncMode, $debounceMs] = NativeTagPrecompiler::syncMode($modifiers);

        return [
            'native:model' => $path,
            'value' => data_get(NativeElementCollector::owner()?->{$property}, $key),
            'sync-mode' => $syncMode,
            'debounce-ms' => $debounceMs ?: null,
        ];
    }

    /**
     * Have the handler of a change write the model too, just as happens in
     * NativeTagPrecompiler::compileAttributes() for a tag with no echo.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function withModel(array $attributes): array
    {
        $model = $attributes['native:model'] ?? null;
        unset($attributes['native:model']);

        if ($model === null) {
            return $attributes;
        }

        $attributes['_change'] = isset($attributes['_change'])
            ? "__syncPropertyThen('{$model}', ".var_export((string) $attributes['_change'], true).')'
            : "__syncProperty('{$model}')";

        return $attributes;
    }
}
