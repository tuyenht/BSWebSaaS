<?php

declare(strict_types=1);

use App\Modules\Storefront\Support\RawQuery;
use Illuminate\Http\Request;

/** What a visitor's address asks goes along with a redirect inside the website, letter for letter. */
function carried(string $query, string $target, array $except = []): string
{
    return RawQuery::carriedTo(new Request(server: ['QUERY_STRING' => $query]), $target, $except);
}

it('carries the query over', function (string $query, string $target, string $expected): void {
    expect(carried($query, $target))->toBe($expected);
})->with([
    'nothing asked' => ['', '/moi', '/moi'],
    'only separators' => ['&&', '/moi', '/moi'],
    'an advert’s link' => ['utm_source=zalo&gclid=a%2Bb', '/moi', '/moi?utm_source=zalo&gclid=a%2Bb'],
    'its own spelling and order' => ['b=%c4%91&a=1+2&b=3&c', '/', '/?b=%c4%91&a=1+2&b=3&c'],
    'in front of the anchor' => ['a=1', '/moi#lien-he', '/moi?a=1#lien-he'],
    'behind the new address’s own' => ['a=1', '/moi?loai=x', '/moi?loai=x&a=1'],
    'what the new address asks stands' => ['loai=y&a=1&lo%61i=z&loai[]=t', '/moi?loai=x#t', '/moi?loai=x&a=1#t'],
    'nothing left to carry' => ['loai=y', '/moi?loai=x', '/moi?loai=x'],
    'an empty query on the new address' => ['a=1', '/moi?', '/moi?a=1'],
    'an address in a value stays a value' => ['u=//evil.example/x', '/moi', '/moi?u=//evil.example/x'],
]);

it('leaves the named keys behind', function (): void {
    expect(carried('page=3&utm_source=z&sau=x&pages=1', '/moi', ['page', 'sau']))->toBe('/moi?utm_source=z&pages=1');
});
