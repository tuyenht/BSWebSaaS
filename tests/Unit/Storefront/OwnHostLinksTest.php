<?php

use App\Modules\Shared\Support\OwnHostLinks;

const OWN_HOSTS = ['av1.baoson.net', 'ckanvinh.vn', 'www.ckanvinh.vn'];

it('turns an address on one of the hosts into a path', function (string $url, string $expected): void {
    expect(OwnHostLinks::relative($url, OWN_HOSTS))->toBe($expected);
})->with([
    'https path' => ['https://av1.baoson.net/tin-tuc/abc', '/tin-tuc/abc'],
    'http' => ['http://ckanvinh.vn/lien-he', '/lien-he'],
    'www twin' => ['https://www.ckanvinh.vn/gioi-thieu', '/gioi-thieu'],
    'upper case and trailing dot' => ['HTTPS://CKANVINH.VN./Tin-Tuc', '/Tin-Tuc'],
    'query and fragment kept' => ['https://ckanvinh.vn/a/b?x=1&y=2#top', '/a/b?x=1&y=2#top'],
    'bare host' => ['https://ckanvinh.vn', '/'],
    'bare host with query' => ['https://ckanvinh.vn?x=1', '/?x=1'],
    'bare host with fragment' => ['https://ckanvinh.vn#lien-he', '/#lien-he'],
]);

it('leaves every other address as it is', function (string $url): void {
    expect(OwnHostLinks::relative($url, OWN_HOSTS))->toBe($url);
})->with([
    'another host' => ['https://example.com/tin-tuc'],
    'a host that only ends like ours' => ['https://evil-ckanvinh.vn/x'],
    'a subdomain of ours' => ['https://blog.ckanvinh.vn/x'],
    'media host' => ['https://files.baoson.net/a/b.jpg'],
    'mailto' => ['mailto:a@ckanvinh.vn'],
    'tel' => ['tel:+84901234567'],
    'fragment' => ['#lien-he'],
    'relative path' => ['/tin-tuc'],
    'protocol relative' => ['//ckanvinh.vn/x'],
    'credentials' => ['https://ckanvinh.vn@example.com/x'],
    'port' => ['https://ckanvinh.vn:8443/x'],
    'path that would read as another host' => ['https://ckanvinh.vn//example.com/x'],
    'javascript' => ['javascript:alert(1)'],
]);

it('does nothing without hosts', function (): void {
    expect(OwnHostLinks::relative('https://ckanvinh.vn/a', []))->toBe('https://ckanvinh.vn/a');
});

it('rewrites links and pictures in a page and nothing else', function (): void {
    $html = '<head><link rel="canonical" href="https://ckanvinh.vn/a"><meta property="og:url" content="https://ckanvinh.vn/a"></head>'
        .'<a class="x" href="https://av1.baoson.net/tin-tuc/abc?x=1&amp;y=2#f">own</a>'
        .'<a href=\'https://www.ckanvinh.vn/\'>twin</a>'
        .'<a href="https://example.com/">other</a>'
        .'<a href="mailto:a@ckanvinh.vn">mail</a>'
        .'<img src="https://ckanvinh.vn/a.jpg" srcset="https://ckanvinh.vn/a-1.jpg 400w, https://files.baoson.net/b.jpg 800w" alt="a > b">'
        .'<img src="https://files.baoson.net/c.jpg">'
        .'<p>https://ckanvinh.vn/text stays</p>';

    $out = OwnHostLinks::rewrite($html, OWN_HOSTS);

    expect($out)->toContain('<a class="x" href="/tin-tuc/abc?x=1&amp;y=2#f">')
        ->and($out)->toContain("<a href='/'>")
        ->and($out)->toContain('<a href="https://example.com/">')
        ->and($out)->toContain('<a href="mailto:a@ckanvinh.vn">')
        ->and($out)->toContain('src="/a.jpg" srcset="/a-1.jpg 400w, https://files.baoson.net/b.jpg 800w" alt="a > b"')
        ->and($out)->toContain('<img src="https://files.baoson.net/c.jpg">')
        ->and($out)->toContain('<link rel="canonical" href="https://ckanvinh.vn/a">')
        ->and($out)->toContain('content="https://ckanvinh.vn/a"')
        ->and($out)->toContain('<p>https://ckanvinh.vn/text stays</p>');
});

it('leaves an address holding a tab or line break untouched, since the browser drops those and could read another host', function (string $url): void {
    expect(OwnHostLinks::relative($url, OWN_HOSTS))->toBe($url);
})->with([
    'line feed between the slashes' => ["https://ckanvinh.vn/\n/example.com/x"],
    'carriage return between the slashes' => ["https://ckanvinh.vn/\r/example.com/x"],
    'tab before a backslash' => ["https://ckanvinh.vn/\t\\example.com/x"],
    'line feed in a plain path' => ["https://ckanvinh.vn/tin-\ntuc"],
]);

it('leaves an encoded line break in a link untouched', function (): void {
    $html = '<a href="https://ckanvinh.vn/&#10;/example.com/x">x</a>';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))->toBe($html);
});

it('writes an ampersand back exactly as it was encoded', function (): void {
    $out = OwnHostLinks::rewrite('<a href="https://ckanvinh.vn/a?x=&amp;amp;y=&lt;b">x</a>', OWN_HOSTS);

    expect($out)->toBe('<a href="/a?x=&amp;amp;y=&lt;b">x</a>');
});

it('reads only whole attributes, never an address quoted inside another attribute', function (): void {
    $html = '<img alt="see src=\'https://ckanvinh.vn/p.jpg\'" src="https://files.baoson.net/c.jpg">'
        .'<a title="x href=\'https://ckanvinh.vn/a\'" href="https://ckanvinh.vn/b">x</a>';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))
        ->toBe('<img alt="see src=\'https://ckanvinh.vn/p.jpg\'" src="https://files.baoson.net/c.jpg">'
            .'<a title="x href=\'https://ckanvinh.vn/a\'" href="/b">x</a>');
});

it('keeps commas inside a srcset address with that address', function (): void {
    $html = '<img srcset="https://ckanvinh.vn/a.jpg?w=400,q=80 400w, https://ckanvinh.vn/b.jpg?w=800,q=80 800w,https://files.baoson.net/c.jpg?w=1,q=2 1200w">';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))
        ->toBe('<img srcset="/a.jpg?w=400,q=80 400w, /b.jpg?w=800,q=80 800w, https://files.baoson.net/c.jpg?w=1,q=2 1200w">');
});

it('leaves a srcset with no own address exactly as written', function (): void {
    $html = '<img src="https://ckanvinh.vn/a.jpg" srcset="https://files.baoson.net/a.jpg 1x,https://files.baoson.net/b.jpg 2x">';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))
        ->toBe('<img src="/a.jpg" srcset="https://files.baoson.net/a.jpg 1x,https://files.baoson.net/b.jpg 2x">');
});

it('returns a page that never names the host untouched', function (): void {
    $html = '<a href="https://example.com/">x</a>';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))->toBe($html);
});

it('leaves an unquoted address exactly as written', function (): void {
    $html = '<a href=https://ckanvinh.vn/p?a=b&c=d class=x>x</a>'
        .'<p title="<img src=https://ckanvinh.vn/x onerror=alert(1) >">t</p>';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))->toBe($html);
});

it('leaves an address with a broken byte exactly as written', function (): void {
    $html = "<a href=\"https://ckanvinh.vn/a\xff\">x</a>";

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))->toBe($html);
});

it('leaves a quoted value that runs past an outer attribute exactly as written', function (): void {
    $html = '<p title="<img src=\'https://ckanvinh.vn/x">it\'s fine</p><a title=" onmouseover=alert(1) x=">k</a>'
        .'<p title=\'<a href="https://ckanvinh.vn/y\'>it"s</p><b title=\' onclick=alert(1) \'>k</b>';

    expect(OwnHostLinks::rewrite($html, OWN_HOSTS))->toBe($html);
});
