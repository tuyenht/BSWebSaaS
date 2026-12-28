// The pure checks of the live SEO audit (scripts/storefront/seo-audit.mjs), without a network:
// `node --test tests/js/seo-audit.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { codedAddress, entryFilePaths, fewLinksTo, linkedPages, listedItems, losesQuery, mainWords, staysBehindFile, firstImageLazy, hreflangIssues, mixedContent, pageFacts, placeholderHits, sitemapIssues, validHreflang } from '../../scripts/storefront/seo-audit.mjs';

const page = (url, alternates, canonical = url) => ({ url, canonical, alternates: alternates.map(([lang, href]) => ({ lang, href })) });
const A = 'https://x.test/';
const B = 'https://x.test/en';

test('hreflang: a full mesh with x-default is clean', () => {
    const set = [['vi', A], ['en', B], ['x-default', A]];
    const r = hreflangIssues([page(A, set), page(B, set)]);
    assert.deepEqual(r, { noSelf: [], noReturn: [], badCode: [], noXDefault: [] });
});

test('hreflang: missing self link, missing return link, bad code, no x-default', () => {
    const r = hreflangIssues([
        page(A, [['en', B], ['fr', 'https://x.test/fr']]),
        page(B, [['en', B]]),
    ]);
    assert.deepEqual(r.noSelf, [A]);
    assert.deepEqual(r.noReturn, [A]);
    assert.deepEqual(r.noXDefault, [A]);
    const bad = hreflangIssues([page(A, [['english', A]])]);
    assert.deepEqual(bad.badCode, [A]);
});

test('hreflang: trailing slash does not break the self or return match', () => {
    const r = hreflangIssues([page(`${B}/`, [['en', B], ['vi', A]], `${B}/`), page(A, [['vi', A], ['en', `${B}/`]])]);
    assert.deepEqual(r.noSelf, []);
    assert.deepEqual(r.noReturn, []);
});

test('hreflang: codes', () => {
    for (const c of ['vi', 'en-US', 'zh-Hant-TW', 'x-default']) {
        assert.ok(validHreflang(c), c);
    }
    for (const c of ['english', 'en_US', '', 'e']) {
        assert.ok(!validHreflang(c), c);
    }
});

const xml = (n, lastmod) => Array.from({ length: n }, (_, i) => ({ loc: `https://x.test/p${i}`, lastmod: lastmod(i) }));

test('sitemap: a clean file', () => {
    const r = sitemapIssues([{ url: 's', bytes: 100, entries: xml(12, (i) => `2026-01-${String(i + 1).padStart(2, '0')}`) }], 'x.test', Date.parse('2026-06-01'));
    assert.deepEqual(r, { tooMany: [], tooBig: [], duplicates: [], otherHost: [], futureLastmod: [], uniformLastmod: false });
});

test('sitemap: limits, duplicates, other host, future and uniform lastmod', () => {
    const entries = [...xml(10, () => '2026-01-01'), { loc: 'https://x.test/p1/', lastmod: '2026-01-01' }, { loc: 'https://evil.test/a', lastmod: '2099-01-01' }];
    const r = sitemapIssues([{ url: 's', bytes: 51 * 1024 * 1024, entries }], 'x.test', Date.parse('2026-06-01'));
    assert.deepEqual(r.tooBig, ['s']);
    assert.deepEqual(r.duplicates, ['https://x.test/p1/']);
    assert.deepEqual(r.otherHost, ['https://evil.test/a']);
    assert.deepEqual(r.futureLastmod, ['https://evil.test/a']);
    assert.equal(r.uniformLastmod, false); // the 2099 value differs
    const same = sitemapIssues([{ url: 's', bytes: 1, entries: xml(10, () => '2026-01-01') }], 'x.test', Date.parse('2026-06-01'));
    assert.equal(same.uniformLastmod, true);
    const few = sitemapIssues([{ url: 's', bytes: 1, entries: xml(9, () => '2026-01-01') }], 'x.test', Date.parse('2026-06-01'));
    assert.equal(few.uniformLastmod, false);
    const many = sitemapIssues([{ url: 's', bytes: 1, entries: xml(50001, () => '') }], 'x.test');
    assert.deepEqual(many.tooMany, ['s']);
});

test('placeholder text: found in visible text only', () => {
    assert.deepEqual(placeholderHits('<body><p>Lorem ipsum dolor</p><p>Price: NaN</p></body>'), ['lorem ipsum', 'NaN']);
    assert.deepEqual(placeholderHits('<body><p>Hello {{ name }}</p><p>TODO fix</p><p>undefined</p></body>'), ['TODO', '{{', 'undefined']);
    assert.deepEqual(placeholderHits('<head><title>TODO</title></head><body><script>var a = undefined; {{x}}</script><!-- TODO --><p>Fine</p></body>'), []);
    assert.deepEqual(placeholderHits('<body><pre><code>{{ name }}</code></pre><p>Read <code>NaN</code> docs</p></body>'), []);
});

test('first content image: lazy is flagged', () => {
    assert.equal(firstImageLazy('<header><img src="logo.png"></header><main><img src="a.jpg" loading="lazy"></main>'), true);
    assert.equal(firstImageLazy('<main><img src="a.jpg" loading="eager"><img src="b.jpg" loading="lazy"></main>'), false);
    assert.equal(firstImageLazy('<p>no images</p>'), false);
    assert.equal(firstImageLazy('<main><p>text only</p></main><footer><img src="logo.png" loading="lazy"></footer>'), false);
});

test('mixed content: only resources on an https page', () => {
    const h = '<img src="http://a.test/x.png"><a href="http://b.test/">l</a><link rel="stylesheet" href="http://c.test/s.css"><script src="https://d.test/j.js"></script>';
    assert.deepEqual(mixedContent(h, 'https://x.test/'), ['http://a.test/x.png', 'http://c.test/s.css']);
    assert.deepEqual(mixedContent(h, 'http://x.test/'), []);
});

test('page facts: duplicates, og, viewport, long title, alternates', () => {
    const h = `<html><head><title>${'T'.repeat(61)}</title>
<link rel="canonical" href="/a"><link rel="canonical" href="/b">
<meta name="description" content="one"><meta name="description" content="two">
<meta property="og:title" content="t"><link rel="alternate" hreflang="en" href="/en">
</head><body><main></main></body></html>`;
    const f = pageFacts(h, 'https://x.test/a');
    assert.equal(f.canonicalCount, 2);
    assert.equal(f.descriptionCount, 2);
    assert.deepEqual(f.ogMissing, ['og:image', 'og:url']);
    assert.equal(f.viewport, false);
    assert.equal(f.titleLong, true);
    assert.deepEqual(f.alternates, [{ lang: 'en', href: 'https://x.test/en' }]);
});

test('a malformed canonical or hreflang href is reported, never thrown', () => {
    const f = pageFacts('<html lang="vi"><head><link rel="canonical" href="http://[x"><link rel="alternate" hreflang="en" href="http://[y"></head><body></body></html>', 'https://a.test/p');
    assert.equal(f.canonicalHref, '');
    assert.equal(f.badHref, 2);
    assert.deepEqual(f.alternates, []);
});

test('mixed content ignores comments and URLs inside inline script text', () => {
    assert.deepEqual(mixedContent('<!-- <img src="http://a/x.png"> --><script>document.write(\'<script src="http://a/y.js">\')</script><img src="http://a/z.png">', 'https://s.test/'), ['http://a/z.png']);
});

test('one page, one address: the front page and one page are asked for behind every file a server may start', () => {
    assert.deepEqual(entryFilePaths('/do-ga'), [
        '/index.php', '/index.php/do-ga', '/index%2Ephp', '/index%2Ephp/do-ga',
        '/frankenphp-worker.php', '/frankenphp-worker.php/do-ga', '/frankenphp-worker%2Ephp', '/frankenphp-worker%2Ephp/do-ga',
    ]);
    // a site with nothing but a front page
    assert.deepEqual(entryFilePaths(undefined), ['/index.php', '/index%2Ephp', '/frankenphp-worker.php', '/frankenphp-worker%2Ephp']);
    // the encoded names reach the server as they are written
    assert.equal(new URL('https://x.test/index%2Ephp/do-ga').pathname, '/index%2Ephp/do-ga');
});

test('an address behind the server\'s file may lead to the page or be missing, nothing else', () => {
    const at = 'https://x.test/index%2Ephp/do-ga';
    for (const [status, location] of [[301, '/do-ga'], [308, 'https://x.test/'], [301, '/giam-50%'], [404, null], [410, null]]) {
        assert.equal(staysBehindFile(status, location, at), false, `${status} ${location}`);
    }
    for (const [status, location] of [[200, null], [500, null], [503, null], [301, '/index%2Ephp/do-ga'], [301, '/index.php'], [301, '/%69ndex.php/giam-50%'], [302, 'https://x.test/frankenphp-worker.php/do-ga'], [301, null]]) {
        assert.equal(staysBehindFile(status, location, at), true, `${status} ${location}`);
    }
});

test('a list page names its members; one with none counts 0, any other page is no list', () => {
    const page = (graph) => `<head><script type="application/ld+json">${JSON.stringify({ '@context': 'https://schema.org', '@graph': graph })}</script></head>`;
    const items = [{ '@type': 'ListItem', position: 1, name: 'A', url: 'https://x.test/a' }, { '@type': 'ListItem', position: 2, name: 'B', url: 'https://x.test/b' }];
    const crumbs = { '@type': 'BreadcrumbList', itemListElement: items };

    assert.equal(listedItems(page([crumbs, { '@type': 'CollectionPage', mainEntity: { '@type': 'ItemList', itemListElement: items } }])), 2);
    assert.equal(listedItems(page([crumbs, { '@type': 'CollectionPage' }])), 0);
    assert.equal(listedItems(page([crumbs, { '@type': 'WebPage' }])), null);
    assert.equal(listedItems('<script type="application/ld+json">{broken</script>'), null);
    assert.equal(listedItems('<p>no data</p>'), null);
});

test('the words of a page are the ones in its main part', () => {
    assert.equal(mainWords('<body><header>Trang chủ</header><main><h1>Đồ gá &amp; khuôn</h1><p>Chưa có bài viết.</p><script>var a = 1;</script></main><footer>Liên hệ</footer></body>'), 7);
    assert.equal(mainWords('<body><p>no main</p></body>'), 0);
});

test('a page few others link to is named', () => {
    const links = linkedPages('<a href="/tin?x=1#a">Tin</a><a href="https://x.test/tin">Tin</a><a href="https://y.test/khac">Khác</a><a href="/">Trang chủ</a><a href="mailto:a@x.test">Thư</a><a href="//">hỏng</a>', A);
    assert.deepEqual(links, ['/tin']);
    const pages = ['', 'a', 'b', 'c', 'tin'].map((path) => ({ url: A + path, links: path === 'tin' ? [] : links }));
    pages[1].links = ['/tin', '/b'];
    assert.deepEqual(fewLinksTo(pages), ['/', '/a', '/b', '/c']);
    assert.deepEqual(fewLinksTo(pages, 1), ['/', '/a', '/c']);
});

test('the redirect is tried on a page of the default language, never on another language\'s home', () => {
    const pages = [{ url: '/', lang: 'vi' }, { url: '/en', lang: 'en' }, { url: '/en/news', lang: 'en' }, { url: '/tin', lang: 'vi' }];
    assert.equal(codedAddress(pages), '/vi/tin?utm_source=seo-audit');
    assert.equal(codedAddress(pages.slice(0, 3)), '');
});

test('a redirect keeps the query of the address, or it is named', () => {
    const at = 'https://x.test/vi/tin?utm_source=zalo';
    for (const [status, location] of [[301, '/tin?utm_source=zalo'], [301, 'https://y.test/tin'], [200, null], [404, null], [301, null]]) {
        assert.equal(losesQuery(status, location, at, 'utm_source'), false, `${status} ${location}`);
    }
    for (const location of ['/tin', 'https://x.test/tin?page=2']) {
        assert.equal(losesQuery(301, location, at, 'utm_source'), true, location);
    }
});
