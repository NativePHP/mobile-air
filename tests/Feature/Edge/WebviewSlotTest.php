<?php

use Illuminate\Support\Facades\File;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\ElementRegistry;
use Native\Mobile\Edge\Elements\Button;
use Native\Mobile\Edge\Exceptions\UnknownElementException;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\NativeTagPrecompiler;
use Tests\Fixtures\Edge\SlotElement;

/**
 * The slot of a `<webview>` is HTML, and stays as it was written. HTML has
 * tags that are elements too, such as `<button>`, and those are not taken
 * out of it. The bare tags are read when the app boots, so the types a UI
 * plugin would bring are registered first, and the app boots again.
 */
beforeEach(function () {
    ElementRegistry::reset();
    ElementRegistry::register('button', Button::class, 'acme/ui');

    foreach (['webview', 'select', 'input', 'textarea'] as $type) {
        ElementRegistry::register($type, SlotElement::class, 'acme/ui');
    }

    $this->refreshApplication();

    NativeElementCollector::reset();
    NativeTagPrecompiler::setActive(true);

    $this->views = __DIR__.'/views';
    File::ensureDirectoryExists($this->views.'/components');
    app('view')->addLocation($this->views);
});

afterEach(function () {
    NativeTagPrecompiler::setActive(false);
    NativeElementCollector::reset();

    File::delete([...glob($this->views.'/webview-slot-*.php'), ...glob($this->views.'/components/webview-slot-*.php')]);
});

/** What Blade makes of a native template. */
function compileNativeBlade(string $blade): string
{
    return app('blade.compiler')->compileString($blade);
}

/** The types of a node and everything in it, depth first. */
function edgeTreeTypes(array $node): array
{
    return [$node['type'], ...array_merge([], ...array_map(edgeTreeTypes(...), $node['children'] ?? []))];
}

/** The HTML of the first webview a template draws. */
function webviewSlotHtml(string $blade, array $data = []): ?string
{
    $node = renderEdgeTree($blade, $data);

    while ($node['type'] !== 'webview') {
        $node = $node['children'][0];
    }

    return $node['props']['html'] ?? null;
}

dataset('webview tags', [
    'prefixed' => ['<native:webview>', '</native:webview>'],
    'bare' => ['<webview>', '</webview>'],
    'with attributes' => ['<native:webview title="1 > 0" :src="$n > 0 ? \'a\' : \'b\'">', '</native:webview>'],
    'over some lines' => ["<webview\n    title=\"a\"\n    :src=\"'b'\"\n>", "</webview\n>"],
    'with spaces' => ['< native : webview >', '</ native : webview >'],
    'opened with a prefix and closed without' => ['<native:webview>', '</webview>'],
]);

dataset('HTML', [
    'a button' => '<button type="submit" disabled>Save</button>',
    'a button that closes itself' => '<button/>',
    'text' => '<svg><text x="0">Hi</text></svg>',
    'a select' => '<select name="a"><option>A</option></select>',
    'an input' => '<input name="b"> <input name="c" />',
    'a textarea' => '<textarea rows="3">a</textarea>',
    'elements with no name in HTML' => '<row><column><spacer/></column></row>',
    'a closing tag alone' => '</button>',
    'a tag over some lines' => "<button\n  class=\"a\"\n  title='b'\n>\n  Save\n</button>",
    'a script' => "<script>if (a < b && c > d) { document.write('<button>' + \"<row>\") }</script>",
    'a comment' => '<!-- <button> it\'s --><p>a</p>',
    'an attribute of Alpine' => '<button @click="open = true" :class="{ a: open }" x-on:change="b">a</button>',
    'attributes that are events of an element' => '<button @press="a" @change="b" @tap=\'c\' @doubleTap.zoom="2" @anything-else="d">a</button>',
    'directives of an element' => '<input native:model="name" native:key="1" native:poll.2s @model="name">',
    'a word that is a directive of an element' => '<p>a@navigate.back or @navigate="/b"</p>',
]);

it('leaves the HTML in the slot of a webview as it was written', function (string $open, string $close, string $html) {
    $blade = "<native:column>{$open}{$html}{$close}</native:column>";

    expect(renderEdgeTree($blade, ['n' => 1])['children'])->toHaveCount(1)
        ->and(webviewSlotHtml($blade, ['n' => 1]))->toBe($html);
})->with('webview tags')->with('HTML');

it('keeps the attributes of a webview with tags of elements in its slot', function () {
    $node = renderEdgeTree('<native:webview src="a" title="b"><button title="c">Save</button></native:webview>');

    expect($node['props'])->toEqual(['src' => 'a', 'title' => 'b', 'html' => '<button title="c">Save</button>']);
});

it('has Blade compile what is in the slot', function (string $blade, string $html) {
    File::put($this->views.'/webview-slot-note.blade.php', '<em>{{ $note }}</em>');

    expect(webviewSlotHtml("<webview>{$blade}</webview>", ['name' => 'A & B', 'on' => true, 'list' => [1, 2]]))->toBe($html);
})->with([
    'an echo' => ['<button>{{ $name }}</button>', '<button>A &amp; B</button>'],
    'a raw echo' => ['<button>{!! $name !!}</button>', '<button>A & B</button>'],
    'an echo in an attribute' => ['<button title="{{ $name }}">a</button>', '<button title="A &amp; B">a</button>'],
    'an escaped echo' => ['<button>@{{ name }}</button>', '<button>{{ name }}</button>'],
    'an if' => ['@if ($on)<button>yes</button>@else<button>no</button>@endif', '<button>yes</button>'],
    'a loop' => ['@foreach ($list as $i)<button>{{ $i }}</button>@endforeach', '<button>1</button><button>2</button>'],
    'a directive in a tag' => ['<button @class([\'a\' => $on]) @disabled($on)>a</button>', '<button class="a" disabled>a</button>'],
    'a tag in an echo' => ['{!! $on ? "<button>" : "<row>" !!}', '<button>'],
    'PHP' => ['@php($b = "<button>")<?php $c = "<row>"; ?>{!! $b.$c !!}', '<button><row>'],
    'a view' => ['<button>@include("webview-slot-note", ["note" => "a"])</button>', '<button><em>a</em></button>'],
]);

it('has the components in the slot rendered', function () {
    File::put($this->views.'/components/webview-slot-card.blade.php', '<em>{{ $slot }}</em>');

    expect(webviewSlotHtml('<webview><button><x-webview-slot-card>a <b>b</b></x-webview-slot-card></button></webview>'))
        ->toBe('<button><em>a <b>b</b></em></button>');
});

it('still draws a prefixed tag in the slot as an element', function () {
    $node = renderEdgeTree('<column><webview><p>a</p><native:button @press="save" label="Save" /><button>b</button></webview></column>');

    expect(edgeTreeTypes($node))->toBe(['column', 'button', 'webview'])
        ->and($node['children'][0]['on_press'])->toBe((new CallbackRegistry)->register('save'))
        ->and($node['children'][1]['props']['html'])->toBe('<p>a</p><button>b</button>');
});

it('leaves the HTML around a prefixed tag in the slot as it was written, and in it', function () {
    $node = renderEdgeTree('<column><webview><button @click="a">a</button><native:row><button @click="b">b</button></native:row></webview></column>');

    expect(edgeTreeTypes($node))->toBe(['column', 'row', 'webview'])
        ->and($node['children'][1]['props']['html'])->toBe('<button @click="a">a</button><button @click="b">b</button>');
});

it('has the events and the directives of a prefixed tag in the slot compiled', function () {
    expect(compileNativeBlade('<webview><native:input native:model="name" @submit="save" /></webview>'))
        ->toContain("'value' => (\$name)", "'_change' => '__syncProperty(\'name\')'", "'_submit' => 'save'");
});

it('counts the blocks of Blade in the slot, so what they draw has a place of its own', function () {
    expect(compileNativeBlade('<webview>@if ($on)<native:button />@endif</webview>'))
        ->toContain('openBlock()', 'blockSegment(0)', 'closeBlock()');
});

it('prefers the html of a webview to its slot', function () {
    expect(webviewSlotHtml('<webview html="a"><button>b</button></webview>'))->toBe('a');
});

it('has no slot in a webview that closes itself', function (string $webview) {
    expect(edgeTreeTypes(renderEdgeTree("<column>{$webview}<button>Save</button><webview></webview></column>")))
        ->toBe(['column', 'webview', 'button', 'webview']);
})->with(['<webview />', '<webview/>', '<webview src="a" />', '<native:webview src="a" />', '<webview title="a > b" />', "<webview\n    src=\"a\"\n/>"]);

it('compiles the tags before, between and after two webviews', function () {
    $node = renderEdgeTree('<column><button/><webview><button/></webview><button/><native:webview><row/></native:webview><button/></column>');

    expect(edgeTreeTypes($node))->toBe(['column', 'button', 'webview', 'button', 'webview', 'button'])
        ->and(array_column(array_column($node['children'], 'props'), 'html'))->toBe(['<button/>', '<row/>']);
});

it('compiles the tags in what is no webview', function (string $tag) {
    expect(compileNativeBlade("<{$tag}><native:button /><button /></{$tag}>"))
        ->toContain("leaf('button'")
        ->not->toContain('<button');
})->with(['native:webview-like', 'native:webviewer', 'webview2', 'my-webview', 'WebView']);

it('goes by the tag, also when no element has it', function () {
    $precompile = new NativeTagPrecompiler(['button']);

    expect($precompile('<webview><button/></webview><button/>'))
        ->toContain('<webview><button/></webview>', "leaf('button'")
        ->and($precompile('<native:webview><button/></native:webview>'))->toContain('<button/>');
});

it('leaves a view alone that is not a native one', function () {
    NativeTagPrecompiler::setActive(false);

    $blade = '<webview><button @click="a">a</button></webview>';

    expect(compileNativeBlade($blade))->toBe($blade);
});

// ── Tags that do not pair up ────────────────────────
//
// Every other tag is compiled by itself, and a closing one closes
// the element opened last. The slot of a webview ends that way.

it('takes a webview in the slot of another as HTML', function (string $html) {
    $node = renderEdgeTree("<column><webview>{$html}</webview><button/></column>");

    expect(edgeTreeTypes($node))->toBe(['column', 'webview', 'button'])
        ->and($node['children'][0]['props']['html'])->toBe($html);
})->with([
    'one with a slot' => '<p>a</p><webview><button/></webview><button/>',
    'some of them' => '<webview><webview></webview><button/></webview><webview><button/></webview>',
    'one that closes itself' => '<webview src="a" /><button/>',
    'a tag that begins like it' => '<webview-item><button/><webview2>',
]);

it('draws a prefixed webview in the slot of another, with its slot as it was written', function () {
    $node = renderEdgeTree('<column><webview><native:webview><button/></native:webview></webview><button/></column>');

    expect(edgeTreeTypes($node))->toBe(['column', 'webview', 'webview', 'button'])
        ->and($node['children'][0]['props']['html'])->toBe('<button/>');
});

it('compiles the tags after a webview that is never closed', function () {
    expect(compileNativeBlade('<column><webview><button/></column>'))
        ->toContain("leaf('button'")
        ->not->toContain('<button');
});

it('keeps the slot of a webview after one that is never closed', function () {
    expect(compileNativeBlade('<column><webview><button label="a"/><webview><button label="b"/></webview></column>'))
        ->toContain("leaf('button', ['label' => 'a'])", '<button label="b"/>');
});

it('compiles the tags before a closing webview that closes nothing', function () {
    expect(compileNativeBlade('<column><button label="a"/></webview><button label="b"/></column>'))
        ->toContain("leaf('button', ['label' => 'a'])", "leaf('button', ['label' => 'b'])");
});

// ── A closing tag that is not meant as one ──────────
//
// Blade takes its comments and its raw blocks out first. In PHP and
// in an attribute any other closing tag counts, so does this one.

it('sees no tag of a webview in what Blade took out of the template', function (string $blade) {
    expect(edgeTreeTypes(renderEdgeTree("<column>{$blade}</column>")))->toBe(['column', 'webview'])
        ->and(webviewSlotHtml("<column>{$blade}</column>"))->toContain('<button>after</button>');
})->with([
    'a comment' => '<webview>{{-- </webview> --}}<button>after</button></webview>',
    'verbatim' => '<webview>@verbatim</webview>@endverbatim<button>after</button></webview>',
    'raw PHP' => '<webview>@php $a = "</webview>"; @endphp<button>after</button></webview>',
    'a comment that opens one' => '<webview>{{-- <webview> --}}<button>after</button></webview>',
]);

it('compiles no tag in what is verbatim, in a slot or not', function () {
    expect(webviewSlotHtml('<webview>@verbatim<button>{{ a }}</button>@endverbatim</webview>'))->toBe('<button>{{ a }}</button>')
        ->and(compileNativeBlade('<column>@verbatim<webview><button>{{ a }}</button></webview>@endverbatim</column>'))
        ->toContain('<webview><button>{{ a }}</button></webview>');
});

it('closes a webview at the first closing tag in PHP or in an attribute, as any other element', function (string $inside) {
    $webview = compileNativeBlade("<column><webview>{$inside}<button>after</button></webview></column>");
    $button = compileNativeBlade('<column><button>'.str_replace('webview', 'button', $inside).'<webview>after</webview></button></column>');

    expect($webview)->toContain("leaf('button'")->not->toContain('<button>after')
        ->and(substr_count($webview, "leaf('webview'"))->toBe(2)
        ->and(substr_count($button, "leaf('button'"))->toBe(2);
})->with([
    'PHP' => '<?php echo "</webview>"; ?>',
    'an echo' => '{{ "</webview>" }}',
    'an attribute' => '<a title="</webview>">a</a>',
    'a comment of HTML' => '<!-- </webview> -->',
]);

// ── Lines ───────────────────────────────────────────

it('has the lines of a slot with tags that are no elements', function (string $blade) {
    $lines = fn (string $blade) => substr_count(compileNativeBlade($blade), "\n");

    expect($lines($blade))->toBe($lines(str_replace('button', 'b', $blade)));
})->with([
    'a tag over some lines' => "<column>\n<webview>\n<button\n  class=\"a\"\n>\n{{ 1 }}\n</button>\n</webview>\n<text>a</text>\n</column>",
    'around a prefixed tag' => "<column>\n<webview>\n<button>\n</button>\n<native:row>\n<button>\n</button>\n</native:row>\n</webview>\n</column>",
    'nothing but lines' => "<column>\n<webview>\n\n</webview>\n<webview>\n@if (true)\n<button>\n</button>\n@endif\n</webview>\n</column>",
]);

it('names the line of an error in the slot and after it', function (string $blade, int $line) {
    $path = $this->views.'/webview-slot-lines.php';
    File::put($path, compileNativeBlade($blade));

    $level = ob_get_level();
    ob_start();

    try {
        (static fn () => require $path)();
        $this->fail('nothing was wrong');
    } catch (ErrorException $e) {
        expect($e->getMessage())->toContain('Undefined variable $missing')->and($e->getLine())->toBe($line);
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
})->with([
    'in the slot' => ["<column>\n<webview>\n<button\n  class=\"a\"\n>\n{{ \$missing }}\n</button>\n</webview>\n</column>", 6],
    'after it' => ["<column>\n<webview>\n<button>\na\n</button>\n</webview>\n<text>\n{{ \$missing }}\n</text>\n</column>", 8],
]);

// ── Unknown tags ────────────────────────────────────

it('reports an unknown tag before and after the slot of a webview, and none in it', function (string $blade, bool $reported) {
    config()->set('app.debug', true);

    $compile = fn () => compileNativeBlade($blade);

    $reported
        ? expect($compile)->toThrow(UnknownElementException::class, '<my-widget>')
        : expect($compile)->not->toThrow(UnknownElementException::class);
})->with([
    'in it' => ['<column><webview><my-widget></my-widget></webview></column>', false],
    'in it, after another webview' => ['<column><webview><webview></webview><my-widget></my-widget></webview></column>', false],
    'in it, around a prefixed tag' => ['<column><webview><native:row><my-widget /></native:row></webview></column>', false],
    'before it' => ['<column><my-widget /><webview></webview></column>', true],
    'after it' => ['<column><webview></webview><my-widget /></column>', true],
]);
