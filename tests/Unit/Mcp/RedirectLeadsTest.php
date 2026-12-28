<?php

declare(strict_types=1);

use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Cms\Routing\RedirectRules;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Support\ImportedItems;
use App\Modules\Import\Support\SiteAddresses;
use App\Modules\Mcp\Support\RedirectRound;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Theming\StorefrontSettings;

/*
 * Where a typed redirect takes a visitor. The website is a.test, Vietnamese first, English public, Japanese not yet;
 * the old website is cu.example.
 */

/** What a visitor opens and where they are led, or null when the import refuses the redirect. */
function mcpRdrLed(string $from, string $to): ?string
{
    $current = new CurrentSite;
    $current->setId(1);
    $locales = new SiteLocale($current);
    (new ReflectionProperty(SiteLocale::class, 'memo'))->setValue($locales, [1 => ['default' => 'vi', 'enabled' => ['vi', 'en', 'ja'], 'public' => ['vi', 'en'], 'all' => ['vi', 'en', 'ja']]]);
    $book = new RedirectBook($locales, (new ReflectionClass(RedirectRules::class))->newInstanceWithoutConstructor());
    $addresses = new SiteAddresses($locales, (new ReflectionClass(StorefrontSettings::class))->newInstanceWithoutConstructor());
    $row = RedirectRound::typed([new ImportedRedirect('', $from, $to, '302')], 'cu.example', ['a.test'], (new ImportedItems($locales, $book, $addresses))->leading(...))->batch()[0];

    $old = $book->oldPath($row->from, $row->locale, ['a.test']);
    $new = $book->target($row->to, $row->locale, ['a.test'], false);
    if ($old === null || $new === null || $addresses->place($row->locale, $old) !== [$row->locale, $old]) {
        return null;
    }
    $code = $row->locale === 'vi' ? '' : '/'.$row->locale;

    return "{$code}{$old} {$code}{$new}";
}

it('takes a visitor of the old address to the new one, however the two are written', function (string $from, string $to, string $led): void {
    expect(mcpRdrLed($from, $to))->toBe($led);
})->with([
    ['/old', '/moi', '/old /moi'],
    ['cu.example/old', '/moi', '/old /moi'],
    ['a.test/old', 'a.test/moi', '/old /moi'],
    [' old ', ' moi ', '/old /moi'],
    ['/vi/old', '/moi', '/old /moi'],
    ['/old', '/en/about', '/old /en/about'],
    ['/old', 'a.test/en/about', '/old /en/about'],
    ['/en/old', '/en/about', '/en/old /en/about'],
    ['cu.example/index.php/old', '/moi', '/old /moi'],
    ['/index.php/en/old', '/en/about', '/en/old /en/about'],
    ['/frankenphp-worker.php/old', '/moi', '/old /moi'],
    ['/index.php/vi/en/old', '/index.php/vi/en/about', '/en/old /en/about'],
    ['/en/old', '/vi/en/about', '/en/old /en/about'],
    ['/en/old', 'a.test/en/about', '/en/old /en/about'],
    ['vi/en/old', '/en/about', '/en/old /en/about'],
    [' /vi//vi/en/old', '/en/about', '/en/old /en/about'],
    ['www.cu.example/en/old', '/en/about', '/en/old /en/about'],
    ['a.test/en/old', '/en/about', '/en/old /en/about'],
    ['HTTPS://WWW.A.TEST/EN/old', '/EN/about', '/en/old /en/about'],
    ['//cu.example/en/old', '//a.test/en/about', '/en/old /en/about'],
    // not public yet: such an address is looked up in the first language
    ['/ja/old', '/moi', '/ja/old /moi'],
]);

it('gives the import to refuse what would take a visitor elsewhere', function (string $from, string $to): void {
    expect(mcpRdrLed($from, $to))->toBeNull();
})->with([
    ['/en/old', '/ve'], ['/en/old', '/ja/x'], ['/en/old', 'https://khac.example/en/b'], ['/old', 'https://khac.example/b'], ['/old', 'cu.example/b'],
    ['/old', 'https://cu.example/b'], ['https://khac.example/a', '/moi'], ['https://cu.example:8080/a', '/moi'], ['cu.example:8080/a', '/moi'],
]);
