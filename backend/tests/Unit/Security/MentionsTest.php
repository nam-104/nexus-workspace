<?php

use App\Shared\Security\Sanitization\Mentions;
use App\Shared\Security\Sanitization\SafeMarkdown;
use Tests\Support\XssPayloads;

// Task P3-06, step 6.4: @{user id} in a typed text, and the name in its place in the HTML.

const MEN_ANN = '0198a1c2-0000-7000-8000-00000000000a';
const MEN_BOB = '0198a1c2-0000-7000-8000-00000000000b';

/** @param  array<string, string>  $names */
function menHtml(string $markdown, array $names): string
{
    return trim(Mentions::fill((new SafeMarkdown)->toHtml($markdown), $names));
}

function menTag(string $id, string $name): string
{
    return '<bdi class="mention" data-user-id="'.$id.'">@'.$name.'</bdi>';
}

it('finds the people of a text once each, in its order and in small letters', function () {
    $text = '@{'.MEN_BOB.'} and @{'.strtoupper(MEN_ANN).'}, again @{'.MEN_BOB.'}';

    expect(Mentions::in($text))->toBe([MEN_BOB, MEN_ANN])
        ->and(Mentions::in('@ann a@b.test @{ann} @{} @ {'.MEN_ANN.'} @{'.MEN_ANN.' } {'.MEN_ANN.'} @{'.substr(MEN_ANN, 1).'}'))->toBe([]);
})->group('sec');

it('puts the name in wherever the mark stands, whatever Markdown is around it', function (string $before, string $after) {
    $html = menHtml($before.'@{'.MEN_ANN.'}'.$after, [MEN_ANN => 'Ann']);

    expect($html)->toContain(menTag(MEN_ANN, 'Ann'))->and($html)->not->toContain('{');
})->with([
    'alone' => ['', ''],
    'touching words' => ['hi', 'there'],
    'strong' => ['**', '**'],
    'emphasis' => ['_', '_'],
    'list' => ['- ', ''],
    'quote' => ['> ', ''],
    'code' => ['`', '`'],
    'words of a link' => ['[', '](https://a.test)'],
    'brackets' => ['(', ')'],
    'behind an address' => ['https://a.test/x?y=1', ''],
    'behind an address without http' => ['www.a.test/', '/z'],
    'behind the address of a mail' => ['m@n.test', ''],
    'behind a link' => ['[x](https://a.test)', ''],
    'two lines' => ["a\n", "\nb"],
])->group('sec');

it('writes no name inside a tag', function () {
    $html = menHtml('[x](https://a.test/@{'.MEN_ANN.'}) https://a.test/?q=@{'.MEN_ANN.'}', [MEN_ANN => 'A" onclick="x']);
    preg_match_all('/<a [^>]*>/', $html, $links);

    expect($links[0])->toHaveCount(2)->and(preg_match('/onclick|mention/', implode('', $links[0])))->toBe(0);

    // SafeMarkdown writes { in an address as %7B today; fill does not count on it.
    $tag = '<a href="https://a.test/@{'.MEN_ANN.'}">';
    expect(Mentions::fill($tag.'x</a>', [MEN_ANN => 'Ann']))->toBe($tag.'x</a>');
})->group('sec');

it('leaves the address of a link whole when it holds a mark', function (string $link) {
    expect(menHtml($link, [MEN_ANN => 'Ann']))->toContain('href="https://a.test/&#64;%7B'.MEN_ANN.'%7D"');
})->with([
    'in brackets' => ['[x](https://a.test/@{'.MEN_ANN.'})'],
    'in brackets, after a space' => ['[x]( https://a.test/@{'.MEN_ANN.'} )'],
    'in both kinds' => ['[x](<https://a.test/@{'.MEN_ANN.'}>)'],
    'in angle brackets' => ['<https://a.test/@{'.MEN_ANN.'}>'],
])->group('sec');

it('shows a name as text, whatever it holds', function (string $name) {
    $html = menHtml('@{'.MEN_ANN.'}', [MEN_ANN => $name]);
    preg_match('~^<p><bdi class="mention" data-user-id="'.MEN_ANN.'">@([^<>]*+)</bdi></p>$~D', $html, $found);

    expect(html_entity_decode($found[1] ?? 'not as text', ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($name);
})->with([
    'tag' => ['<script>alert(1)</script>'],
    'quotes' => ['"\' onmouseover=x'],
    'entity' => ['&lt;b&gt; &amp;'],
    'replacement signs' => ['$0 \\0 ${1}'],
    'a mark' => ['@{'.MEN_BOB.'}'],
    'Vietnamese' => ['Đào Thị Ánh'],
])->group('sec');

it('leaves the mark of somebody it is given no name for, and lets nobody type the element', function () {
    expect(menHtml('@{'.MEN_BOB.'} @{'.MEN_ANN.'}', [MEN_ANN => 'Ann']))->toBe('<p>&#64;{'.MEN_BOB.'} '.menTag(MEN_ANN, 'Ann').'</p>')
        ->and(menHtml(menTag(MEN_ANN, 'Boss'), [MEN_ANN => 'Ann']))->not->toContain('<bdi');
})->group('sec');

it('changes nothing in the HTML of a text without marks', function () {
    foreach (XssPayloads::all() as $payload) {
        $html = (new SafeMarkdown)->toHtml($payload);
        expect(Mentions::fill($html, [MEN_ANN => 'Ann']))->toBe($html);
    }
})->group('sec');
