<?php

use Illuminate\Support\Facades\Exceptions;
use Native\Mobile\Edge\Exceptions\UnreadableTagException;
use Native\Mobile\Edge\NativeTagPrecompiler;

beforeEach(function () {
    config()->set('app.debug', true);
    NativeTagPrecompiler::setActive(true);
    $this->precompiler = new NativeTagPrecompiler(['image', 'text', 'column', 'webview']);
});

afterEach(fn () => NativeTagPrecompiler::setActive(false));

it('reads an echo that has the quotes of its attribute in it', function (string $tag, string $value) {
    expect(($this->precompiler)($tag))
        ->toContain("::leaf('image', ['src' => ({$value}), 'class' => 'w-4'])")
        ->not->toContain('<native:', '<image');
})->with([
    'double quotes' => ['<native:image src="{{ asset("x.png") }}" class="w-4" />', 'asset("x.png")'],
    'double quotes and a slash' => ['<native:image src="{{ asset("img/x.png") }}" class="w-4" />', 'asset("img/x.png")'],
    'single quotes and a slash' => ["<native:image src='{{ asset('img/x.png') }}' class='w-4' />", "asset('img/x.png')"],
    'an unescaped echo' => ['<native:image src="{!! asset("img/x.png") !!}" class="w-4" />', 'asset("img/x.png")'],
    'a short tag' => ['<image src="{{ asset("img/x.png") }}" class="w-4" />', 'asset("img/x.png")'],
    'a > in the echo' => ['<image src="{{ $a > 1 ? "a/b" : "c" }}" class="w-4" />', '$a > 1 ? "a/b" : "c"'],
]);

it('reads such an echo in an event and beside text', function () {
    expect(($this->precompiler)('<column @press="open(\'{{ $r["id"] }}\', 1)"></column>'))
        ->toContain("'_press' => 'open(\\'' . (\$r[\"id\"]) . '\\', 1)'");
});

it('keeps braces that are no echo as text', function () {
    $compiled = ($this->precompiler)('<image alt="use {{ to open" /><image alt="{ a }" src="{{ $b["c"] }}" />');

    expect($compiled)
        ->toContain("['alt' => 'use {{ to open']")
        ->toContain("['alt' => '{ a }', 'src' => (\$b[\"c\"])]");
});

it('names a tag it can not read', function (string $tag) {
    expect(fn () => ($this->precompiler)("<column>{$tag}</column>"))
        ->toThrow(UnreadableTagException::class, $tag);
})->with([
    'quotes in a bound attribute' => '<image :src="asset("img/x.png")" />',
    'a quote left open' => '<image src="x.png />',
    'an event, as it was written' => '<native:image @press="open("a/b")" />',
]);

it('reports the tag and carries on when debug is off', function () {
    config()->set('app.debug', false);
    Exceptions::fake();

    expect(($this->precompiler)('<column><image :src="asset("img/x.png")" /></column>'))->toContain("::open('column'");

    Exceptions::assertReported(UnreadableTagException::class);
});

it('leaves the HTML of a webview alone', function () {
    expect(fn () => ($this->precompiler)('<webview><image src=a/b.png></webview>'))->not->toThrow(UnreadableTagException::class);
});

it('reads a long template', function () {
    $tags = str_repeat('<image src="{{ asset("img/x.png") }}" class="{{ $on ? "a" : "b" }} w-4" />'."\n", 3000);

    expect(substr_count(($this->precompiler)($tags), "::leaf('image'"))->toBe(3000);
});
