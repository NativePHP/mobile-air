<?php

use Illuminate\Support\Facades\Artisan;
use Native\Mobile\Edge\CoreRenderers;
use Native\Mobile\Edge\ElementRegistry;

/**
 * The Boost guidelines and skills in resources/boost are read by coding agents
 * as fact. These tests fail when they name an element tag, an artisan command
 * or a command flag that doesn't exist, so a rename or removal can't leave
 * them quietly wrong.
 */

/**
 * Element types nativephp/mobile-ui registers (its nativephp.json). It isn't a
 * dependency of this package, so its list is kept here; update it when
 * mobile-ui adds or removes an element.
 */
const MOBILE_UI_TYPES = [
    'accordion', 'accordion_content', 'accordion_header', 'activity_indicator', 'background_layer', 'badge',
    'bare_text_input', 'bottom_nav', 'bottom_nav_item', 'bottom_sheet', 'button', 'button_group', 'canvas',
    'carousel', 'checkbox', 'chip', 'circle', 'column', 'date_picker', 'divider', 'emoji_picker',
    'filled_text_input', 'floating_overlay', 'gesture_area', 'icon', 'image', 'lazy_grid', 'lazy_stack', 'line',
    'list', 'list_item', 'list_placeholder', 'list_section', 'modal', 'native_drawer', 'outlined_text_input',
    'pager', 'pager_header', 'pager_overlay', 'popover', 'pressable', 'progress_bar', 'radio', 'radio_group',
    'rect', 'refreshable', 'row', 'scroll_view', 'select', 'sheet_pane', 'side_nav', 'side_nav_group',
    'side_nav_header', 'side_nav_item', 'slider', 'spacer', 'stack', 'sticky_header', 'tab', 'tab_row', 'text',
    'toggle', 'top_bar', 'top_bar_action', 'virtual_list', 'webview',
];

/** Tags the guidance uses as examples of an app's own nested components, or as placeholders. */
const EXAMPLE_COMPONENT_TAGS = ['user-card', 'my-widget', 'kebab-name'];

/** Commands the guidance names that come from a plugin, not this package. */
const PLUGIN_COMMANDS = ['native:font', 'native-ui:generate-icons'];

/** `native:` Blade attributes, which share the prefix with commands. */
const NATIVE_BLADE_ATTRIBUTES = ['native:model', 'native:poll', 'native:key'];

function boostFiles(): array
{
    $root = dirname(__DIR__, 2).'/resources/boost';
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (in_array($file->getExtension(), ['md', 'php'], true)) {
            $files[substr($file->getPathname(), strlen($root) + 1)] = file_get_contents($file->getPathname());
        }
    }

    return $files;
}

it('only names element tags that exist', function () {
    $known = array_merge(MOBILE_UI_TYPES, CoreRenderers::types(), array_keys(ElementRegistry::all()));
    $unknown = [];

    foreach (boostFiles() as $path => $content) {
        preg_match_all('/<native:([a-z][a-z0-9-]*)/', $content, $matches);

        foreach (array_unique($matches[1]) as $tag) {
            if (in_array($tag, EXAMPLE_COMPONENT_TAGS, true)) {
                continue;
            }

            if (! in_array(str_replace('-', '_', $tag), $known, true)) {
                $unknown[] = "{$path}: <native:{$tag}>";
            }
        }
    }

    expect($unknown)->toBe([]);
});

it('only names artisan commands and flags that exist', function () {
    $commands = Artisan::all();
    $problems = [];
    $checked = 0;

    $check = function (string $path, string $name, string $rest) use ($commands, &$problems, &$checked) {
        if (in_array($name, PLUGIN_COMMANDS, true)) {
            return;
        }

        $checked++;

        if (! isset($commands[$name])) {
            $problems[] = "{$path}: {$name} (no such command)";

            return;
        }

        $definition = $commands[$name]->getDefinition();
        $application = $commands[$name]->getApplication()?->getDefinition();

        preg_match_all('/(?<![\w-])--([a-z][a-z0-9-]*)/', $rest, $flags);

        foreach ($flags[1] as $flag) {
            if (! $definition->hasOption($flag) && ! $application?->hasOption($flag)) {
                $problems[] = "{$path}: {$name} --{$flag} (no such option)";
            }
        }
    };

    foreach (boostFiles() as $path => $content) {
        // `php artisan x:y …`: the command runs to the end of its code span or line.
        preg_match_all('/php artisan ([a-z][a-z0-9-]*:[a-z0-9:-]+)([^`\n]*)/', $content, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $name, $rest]) {
            $check($path, $name, $rest);
        }

        // A bare command in a code span, like `native:tail <os> --fatals`. A Blade attribute (`native:model.blur`,
        // `native:poll="5s"`) shares the prefix and is skipped.
        preg_match_all('/`(native:[a-z][a-z0-9:-]*[a-z0-9])([^`]*)`/', $content, $bare, PREG_SET_ORDER);

        foreach ($bare as [, $name, $rest]) {
            if (in_array($name, NATIVE_BLADE_ATTRIBUTES, true) || preg_match('/^[.=]/', $rest)) {
                continue;
            }

            $check($path, $name, $rest);
        }
    }

    expect(array_values(array_unique($problems)))->toBe([])
        ->and($checked)->toBeGreaterThan(20);
});
