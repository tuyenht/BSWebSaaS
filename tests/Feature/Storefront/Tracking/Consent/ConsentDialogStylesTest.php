<?php

/*
 * The consent bar's and the «Cài đặt cookie» dialog's buttons as the board (c-dong-y-cookie, parts 1–3 and
 * 6) lays them out: one row at every width. On a phone the text link is as wide as its words and the boxed
 * buttons share the rest, the filled one the widest on the bar; from 768px the boxed buttons are at least 132px and the dialog's sit
 * at the right. The bar stands on the phone's bottom contact strip where the page has one.
 */

/** The declarations of the first $selector rule in $css. */
function ccsRule(string $css, string $selector): string
{
    preg_match('/(?:^|\n)\s*'.preg_quote($selector, '/').' \{([^}]*)\}/', $css, $rule);

    return $rule[1] ?? '';
}

/** [the rules outside any @media, the phone's (below 768px), the wide ones (from 768px)]. */
function ccsParts(): array
{
    $css = (string) file_get_contents(resource_path('css/sf-consent.css'));
    preg_match_all('/@media ([^{]+) \{(.*?)\n\}/s', $css, $media, PREG_SET_ORDER);
    $in = fn (string $query): string => implode("\n", array_map(fn (array $m): string => $m[1] === $query ? $m[2] : '', $media));

    return [(string) preg_replace('/@media [^{]+ \{.*?\n\}/s', '', $css), $in('(max-width: 767.98px)'), $in('(min-width: 768px)')];
}

it('lays the bar’s buttons in one row on a phone, the filled one the widest, each at least 44px tall', function (): void {
    [$base] = ccsParts();

    expect(ccsRule($base, '.sf-cookie__actions'))->toContain('display: flex;')->toContain('gap: 8px;')
        // the widths' ratio and the bases' ratio are the same 1 : 1.3
        ->and(ccsRule($base, '.sf-cookie__btn'))->toContain('flex: 1.3 1 4.68rem;')->toContain('min-height: 44px;')->toContain('font-size: 0.875rem;')
        ->not->toContain('nowrap')
        ->and($base)->toMatch('/\.sf-cookie__btn--line,\s*\.sf-cookie-dlg__foot \.sf-cookie__btn \{\s*flex: 1 1 3\.6rem;/')
        // a large text size gives the last button a row of its own instead of breaking words
        ->and(ccsRule($base, '.sf-cookie__actions'))->toContain('flex-wrap: wrap;');
});

it('gives the bar’s boxed buttons 132px and 48px from 768px, the text link its own width', function (): void {
    [, , $wide] = ccsParts();

    expect(ccsRule($wide, '.sf-cookie__actions'))->toContain('flex: 0 1 auto;')
        ->and(ccsRule($wide, '.sf-cookie__btn'))->toContain('min-width: 132px;')->toContain('min-height: 48px;')
        ->and($wide)->toMatch('/\.sf-cookie__btn--link,\s*\.sf-cookie__btn--link:hover \{\s*min-width: 0;/');
});

it('puts the dialog buttons in one row on a phone, and at the right from 768px', function (): void {
    [$base, , $wide] = ccsParts();

    expect(ccsRule($base, '.sf-cookie-dlg__foot'))->toContain('display: flex;')->toContain('flex-wrap: wrap;')->toContain('gap: 8px;')
        ->and(ccsRule($wide, '.sf-cookie-dlg__foot'))->toContain('align-items: center;')->toContain('justify-content: flex-end;');
});

it('never dims, hides or shrinks «Từ chối» on the bar: an outlined button the size of its neighbours', function (): void {
    [$base, $phone, $wide] = ccsParts();
    preg_match('/\.sf-cookie__btn--line,\s*\.sf-cookie__btn--line:hover \{([^}]*)\}/', $base, $line);

    expect($line[1] ?? '')->toContain('border-color: var(--color-primary-text);')->toContain('color: var(--color-primary-text);')
        // the one dimming there is: the pressed button while the website records a grant, which «Từ chối» never is
        ->and(preg_replace('/\.sf-cookie__btn\[aria-busy="true"\] \{[^}]*\}/', '', $base.$phone.$wide))->not->toMatch('/\.sf-cookie__btn[^{]*\{[^}]*(?:opacity|display: none|visibility)/')
        ->and($phone.$wide)->not->toContain('.sf-cookie__btn--line');
});

it('stands the bar on the phone’s bottom contact strip, the saved line 12px above it, within 60% of the screen', function (): void {
    [$base, $phone] = ccsParts();

    expect(ccsRule($base, '.sf-cookie'))->toContain('max-height: 60dvh;')->toContain('overflow: auto;')
        ->and(ccsRule($phone, '.sf-cookie--dock'))->toContain('bottom: var(--sf-dock);')->not->toContain('max-height')
        ->and($phone)->toMatch('/\.sf-cookie-toast--dock \{\s*bottom: calc\(var\(--sf-dock\) \+ 12px\);/')
        // the strip's measured height, with a first guess before the script has it
        ->and($phone)->toContain('--sf-dock: var(--sf-dock-h, calc(max(56px, 47px + 0.9rem) + 1px + ');
});

/* What these rules do on a screen (what shows at which size) is measured in a browser, not here. */
it('lifts the phone sheet’s 60% only to the height its title, two lines and buttons need, and never past the strip', function (): void {
    [, $phone] = ccsParts();

    expect(ccsRule($phone, '.sf-cookie'))
        ->toContain('--sf-need: calc(var(--sf-cookie-min, 8rem) + 2.625rem + 1px + ')
        ->toContain('max-height: max(60dvh - var(--sf-dock), min(var(--sf-need), 100dvh - var(--sf-dock)));')
        ->and(ccsRule($phone, '.sf-cookie__text'))->toContain('overflow: auto;');
});

it('wraps the wide bar’s buttons under the words when the column is narrow, so centring never hides the title', function (): void {
    [, , $wide] = ccsParts();

    expect(ccsRule($wide, '.sf-cookie'))->toContain('flex-flow: row wrap;')->toContain('align-items: center;')
        ->and(ccsRule($wide, '.sf-cookie__text'))->toContain('flex-basis: 18rem;');
});
