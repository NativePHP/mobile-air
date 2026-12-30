<?php

use Illuminate\Support\Facades\Blade;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\ElementRegistry;
use Native\Mobile\Edge\Elements\TextInput;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\NativeTagPrecompiler;
use Native\Mobile\Testing\Native;
use Tests\Fixtures\Edge\ForwardingWrapper;
use Tests\Fixtures\Edge\WrappedFieldScreen;

// A Blade component hands its attributes to a native tag in its view
// with `{{ $attributes }}`, where they work the same as when they
// are on the native tag itself, so most tests compare the two.

beforeEach(function () {
    ElementRegistry::swap('text_input', TextInput::class);
    NativeTagPrecompiler::setActive(true);
    app('view')->addLocation(dirname(__DIR__, 2).'/Fixtures/views');
});

afterEach(function () {
    NativeTagPrecompiler::setActive(false);
    NativeElementCollector::reset();
});

/** What a piece of Blade on the screen is sent as, with each callback as what it calls. */
function sentFor(string $blade): array
{
    $registry = new CallbackRegistry;

    NativeElementCollector::reset();
    NativeElementCollector::setCallbacks($registry);
    NativeElementCollector::setOwner($screen = new WrappedFieldScreen);

    Blade::render($blade, ['name' => $screen->name, 'address' => $screen->address, 'i' => 1], deleteCachedView: true);

    return sentNode(NativeElementCollector::collect()->toArray($registry), array_flip($registry->expressions()));
}

function sentNode(array $node, array $calls): array
{
    unset($node['id'], $node['_hash']);

    foreach (['on_press', 'on_long_press'] as $event) {
        $node[$event] = $calls[$node[$event] ?? 0] ?? null;
    }

    foreach ($node['props'] ?? [] as $key => $value) {
        $node['props'][$key] = str_starts_with($key, 'on_') ? $calls[$value] ?? $value : $value;
    }

    $node['children'] = array_map(fn (array $child) => sentNode($child, $calls), $node['children'] ?? []);

    return $node;
}

/** What a `<x-wrapper>` with these attributes is sent as, when its view is this. */
function sentForwarded(string $view, string $attributes = ''): array
{
    ForwardingWrapper::views($view);

    return sentFor("<x-wrapper {$attributes} />");
}

it('hands on an attribute as if it was written on the native tag', function (string $tag, string $attributes) {
    expect(sentForwarded("<native:{$tag} {{ \$attributes }} />", $attributes))
        ->toEqual(sentFor("<native:{$tag} {$attributes} />"));
})->with([
    ['text-input', 'native:model="name"'],
    ['text-input', 'native:model.blur="name"'],
    ['text-input', 'native:model.debounce.150ms="name"'],
    ['text-input', 'native:model="address.city"'],
    ['text-input', '@model="name"'],
    ['text-input', 'native:model="name" @change="changed(\'a\', 2)"'],
    ['text-input', '@change="changed" native:model.blur="name"'],
    ['text-input', '@submit="save" @selectionChange="moved"'],
    ['text-input', 'class="p-4 md:p-8 dark:bg-black" placeholder="Write"'],
    ['text-input', 'disabled'],
    ['text-input', ':disabled="false" :placeholder="$name"'],
    ['text-input', 'placeholder="Tom & Jerry\'s"'],
    ['text-input', ':placeholder="\'Tom & \'.$name.\' <b>\'"'],
    ['text-input', 'placeholder="Mrs. {{ $name }}"'],
    ['pressable', '@press="open(\'{{ $name }}\')"'],
    ['pressable', '@tap="open" @longTap="more"'],
    ['pressable', "@navigate='/notes'"],
    ['pressable', '@navigate.fade="\'/notes/\'.$name, [\'id\' => $i]"'],
    ['pressable', '@navigate.back'],
    ['pressable', '@navigate(\'/notes\', [\'by\' => strtolower(trim($name))])'],
    ['pressable', '@navigate.replace(\'/notes\', [\'id\' => $i])'],
    ['pressable', 'native:key="save" @doubleTap="zoom"'],
    ['gesture-area', '@doubleTap.zoom="2" @zoomEnd="zoomed"'],
]);

it('types in a field that is a Blade component', function () {
    Native::test(WrappedFieldScreen::class)
        ->assertSee('Ada from Arnhem')
        ->input('name', 'Grace')
        ->assertSet('name', 'Grace')
        ->assertSet('heard', ['changed Grace, with Grace on the screen'])
        ->input('city', 'New York')
        ->assertSee('Grace from New York');
});

it('hands on what the methods of the bag leave in it', function (string $echo, string $same) {
    $attributes = 'native:model.blur="name" class="p-4" placeholder="Write"';

    expect(sentForwarded("<native:text-input {$echo} />", $attributes))->toEqual(sentFor("<native:text-input {$same} />"));
})->with([
    ["{{ \$attributes->class(['p-2', 'm-1' => 2 > 1]) }}", 'class="p-2 m-1 p-4" native:model.blur="name" placeholder="Write"'],
    ["{{ \$attributes->merge(['placeholder' => 'Search', 'a11y-label' => 'Tom & Jerry']) }}", 'a11y-label="Tom & Jerry" native:model.blur="name" class="p-4" placeholder="Write"'],
    ["{{ \$attributes->only('class') }}", 'class="p-4"'],
    ["{{ \$attributes->whereStartsWith('native:model') }}", 'native:model.blur="name"'],
    ['{!! $attributes !!}', 'native:model.blur="name" class="p-4" placeholder="Write"'],
    ["{{\n    \$attributes->except('placeholder')\n}}", 'native:model.blur="name" class="p-4"'],
    ["{{ \$attributes->only('class') }} {{ \$attributes->only(\"placeholder\") }}", 'class="p-4" placeholder="Write"'],
]);

it('hands on a part of the events by the names they were written with', function (string $echo, string $same) {
    expect(sentForwarded("<native:pressable {$echo} />", '@navigate.fade="\'/\'.$name" @longTap="more" class="p-1"'))
        ->toEqual(sentFor("<native:pressable {$same} />"));
})->with([
    ["{{ \$attributes->only('@navigate') }}", '@navigate.fade="\'/Ada\'"'],
    ["{{ \$attributes->except('@navigate') }}", '@longTap="more" class="p-1"'],
    ["{{ \$attributes->whereStartsWith('@') }}", '@navigate.fade="\'/Ada\'" @longTap="more"'],
]);

it('leaves the names in a method of the bag alone', function (string $name) {
    expect(sentForwarded("<native:pressable {{ \$attributes->whereDoesntStartWith('{$name}') }} />", 'class="p-1"'))
        ->toEqual(sentFor('<native:pressable class="p-1" />'));
})->with(['@navigate', '@navigate.', '@navigate.fade', 'native:poll', 'native:poll.', 'native:poll.2s', 'native:model', '@model', '@press']);

it('takes a route that PHP puts in the bag', function (string $merged, string $given, string $same) {
    expect(sentForwarded("<native:pressable {{ \$attributes->merge([{$merged}]) }} />", $given))
        ->toEqual(sentFor("<native:pressable {$same} />"));
})->with([
    ["'@navigate' => '/home'", '', "@navigate='/home'"],
    ["'@navigate.replace.fade' => '/home'", '', "@navigate.replace.fade='/home'"],
    ["'@navigate.back' => true", '', '@navigate.back'],
    ["'@navigate' => '/home'", "@navigate='/a'", "@navigate='/a'"],
    ["'@navigate' => null", '', ''],
    ["'@navigate' => false", '', ''],
    ["'@navigate' => str('/home')", '', "@navigate='/home'"],
]);

it('binds no model where the component is given none', function () {
    expect(sentForwarded('<native:text-input {{ $attributes }} />', ':native:model="null" placeholder="Name"'))
        ->toEqual(sentFor('<native:text-input placeholder="Name" />'));
});

it('lets the attributes of the component win, with its classes after those of the tag', function (string $view) {
    expect(sentForwarded($view, 'class="p-4" placeholder="Write"'))
        ->toEqual(sentFor('<native:text-input class="p-2 text-sm p-4" placeholder="Write" secure />'));
})->with([
    '<native:text-input class="p-2 text-sm" placeholder="Search" secure {{ $attributes }} />',
    '<native:text-input {{ $attributes }} class="p-2 text-sm" placeholder="Search" secure />',
]);

it('keeps the classes of the tag where the component is given none', function (string $attributes) {
    expect(sentForwarded('<native:text-input class="p-2" {{ $attributes }} />', $attributes))
        ->toEqual(sentFor('<native:text-input class="p-2" />'));
})->with(['', ':class="null"', ':class="false"', 'class=""']);

it('runs a model and a handler of a change together, wherever each is written', function (string $own, string $given, string $change) {
    $node = sentForwarded("@props(['name' => ''])<native:text-input {$own} {{ \$attributes }} />", $given);

    expect($node['props']['on_change'])->toBe($change);
})->with([
    'a handler of its own' => ['@change="count"', 'native:model="name"', "__syncPropertyThen('name', 'count')"],
    'a handler with quotes' => ['@change="count(\'a\\\\b\')"', 'native:model="name"', "__syncPropertyThen('name', 'count(\\'a\\\\\\\\b\\')')"],
    'a model of its own' => ['native:model="name"', '@change="count"', "__syncPropertyThen('name', 'count')"],
    'two handlers' => ['@change="count"', '@change="save"', 'save'],
    'two handlers and a model' => ['native:model="name" @change="count"', '@change="save"', "__syncPropertyThen('name', 'save')"],
]);

it('takes the sync mode along with the model', function () {
    expect(sentForwarded('@props(["name" => ""])<native:text-input native:model.debounce.100ms="name" {{ $attributes }} />', 'native:model.blur="name"'))
        ->toEqual(sentFor('<native:text-input native:model.blur="name" />'));
});

it('goes through one Blade component after another', function () {
    expect(sentForwarded("<x-field {{ \$attributes->class('m-2') }} />", 'native:model="name" @submit="save" class="p-4" :placeholder="\'A & B\'"'))
        ->toEqual(sentFor('<native:text-input class="p-2 m-2 p-4" native:model="name" @submit="save" :placeholder="\'A & B\'" />'));
});

it('hands on the attributes of a slot', function () {
    ForwardingWrapper::views('<native:column><native:text {{ $title->attributes->class("font-bold") }}>{{ $title }}</native:text></native:column>');

    expect(sentFor('<x-wrapper><x-slot:title class="text-sm">Notes</x-slot></x-wrapper>'))
        ->toEqual(sentFor('<native:column><native:text class="font-bold text-sm">Notes</native:text></native:column>'));
});

it('keeps what is between the tags', function (string $view, string $same) {
    expect(sentForwarded($view, 'class="p-4"'))->toEqual(sentFor($same));
})->with([
    ['<native:text {{ $attributes->class("m-1") }}>1 > 0</native:text>', '<native:text class="m-1 p-4">1 > 0</native:text>'],
    ['<row {{ $attributes }}><text>A</text></row>', '<row class="p-4"><text>A</text></row>'],
]);

it('polls at the pace of the component', function (string $poll, int $ms) {
    ForwardingWrapper::views('<native:column {{ $attributes }} />');
    NativeElementCollector::reset();

    Blade::render("<x-wrapper {$poll} />", deleteCachedView: true);

    expect(NativeElementCollector::takePollIntervals())->toBe([$ms]);
})->with([['native:poll', 2000], ['native:poll="1s"', 1000], ['native:poll.500ms', 500]]);

it('reads any other echo as the attributes in its text', function (string $echo, string $same) {
    expect(sentFor("<native:text-input {$echo} />"))->toEqual(sentFor("<native:text-input {$same} />"));
})->with([
    ["{{ \$i === 1 ? 'disabled' : '' }}", 'disabled'],
    ["{{ \$i === 1 ? '' : 'disabled' }}", ''],
    ['{{ null }}', ''],
    ["{!! 'placeholder=\"First name\" secure' !!}", 'placeholder="First name" secure'],
]);

it('binds to the property that an echo in its model makes', function (string $attributes, string $change) {
    $node = sentFor("@php(\$rows = [['name' => 'Ada'], ['name' => 'Grace']]) @php(\$row = ['id' => 1])<native:text-input {$attributes} />");

    expect($node['props']['value'])->toBe('Grace')
        ->and($node['props']['on_change'])->toBe($change);
})->with([
    ['native:model="rows.{{ $i }}.name"', "__syncProperty('rows.1.name')"],
    ['native:model="rows.{{ $row[\'id\'] }}.name"', "__syncProperty('rows.1.name')"],
    ['@model="rows.{{ $row[\'id\'] }}.name"', "__syncProperty('rows.1.name')"],
    ['native:model="rows.{{ $row["id"] }}.name"', "__syncProperty('rows.1.name')"],
    ['native:model=\'rows.{{ $row["id"] }}.name\'', "__syncProperty('rows.1.name')"],
    ['native:model="rows.{{ $row[\'id\'] }}.name" @change="save"', "__syncPropertyThen('rows.1.name', 'save')"],
]);

it('leaves a @navigate alone where Blade reads no tag', function (string $blade) {
    expect((new NativeTagPrecompiler)->bindNavigation($blade))->toBe($blade);
})->with([
    "{{-- <x-wrapper @navigate('/a', ['by' => strtolower(trim(\$v))]) /> the old @navigate( is gone --}}",
    '@php $s = "<x-wrapper @navigate.fade />"; @endphp',
    '@verbatim <x-wrapper @navigate.fade /> @endverbatim',
    '<x-wrapper placeholder="Use @navigate here" {{ $attributes->only(\'@navigate\') }}>@navigate.fade</x-wrapper>',
]);

it('leaves a view that is not native alone', function () {
    NativeTagPrecompiler::setActive(false);

    expect((new NativeTagPrecompiler)->bindNavigation("<x-wrapper @navigate='/a' />"))->toBe("<x-wrapper @navigate='/a' />");
});

it('still finds the end of a tag in a long template', function () {
    $row = '<native:row {{ $attributes->class(["p-1" => 2 > 1]) }}><native:text class="a">A</native:text></native:row>';

    expect(sentForwarded('<native:column>'.str_repeat($row, 300).'</native:column>')['children'])->toHaveCount(300);
});

it('compiles a long template that has a stray opening in a tag', function () {
    $compile = new NativeTagPrecompiler;
    $rest = str_repeat("<native:text>Hello there</native:text>\n", 4000);

    expect($compile('<native:row {{ $a >x</native:row>'.$rest))->toContain("::open('row'")->toEndWith("::textClose(); ?>\n");
});
