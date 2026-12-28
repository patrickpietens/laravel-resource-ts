<?php

use ResourceTs\Support\TypeSyntax;

it('splits only top-level unions', function (string $type, array $expected) {
    expect(TypeSyntax::splitUnion($type))->toBe($expected);
})->with([
    ['string|null', ['string', 'null']],
    ['Array<string | null> | number', ['Array<string | null>', 'number']],
    ["'a|b' | 'c'", ["'a|b'", "'c'"]],
    ['() => string | null', ['() => string | null']],
    ['{ a: () => void } | null', ['{ a: () => void }', 'null']],
]);

it('lists referenced types but not property names or strings', function () {
    expect(TypeSyntax::references('{ Post: User; name?: "Account" } | Tag[]'))->toBe(['User', 'Tag']);
});
