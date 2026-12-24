<?php

declare(strict_types=1);

use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Rbac\Context\TeamContext;

/*
 * Every screen on the auth layout carries «Cỡ chữ» before sign-in: a button that opens a radiogroup of
 * the admin's four text sizes, kept in this browser (localStorage bs-ui.fontSize). The head script
 * zooms the card to the stored level before the first paint, so it is rendered ahead of <body>.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

it('puts the text-size button and its radiogroup on every auth-layout screen', function (string $path): void {
    app()->setLocale('vi');
    $html = (string) $this->withSession(['locale' => 'vi'])->get('http://platform.bswebsaas.test'.$path)->assertOk()->getContent();

    expect($html)
        ->toContain('<button type="button" class="auth-fs-btn" aria-expanded="false" aria-controls="auth-fs-pop"><b aria-hidden="true">Aa</b><span>Cỡ chữ</span></button>')
        ->toContain('<div class="auth-fs-pop" id="auth-fs-pop" role="radiogroup" aria-label="Cỡ chữ" hidden>')
        ->toContain('<p>Nhớ trên trình duyệt này</p>');

    // One radio per admin text size, in the admin's order; the first is checked and in the tab order
    // until the script marks the stored level.
    preg_match_all('/<button type="button" role="radio" class="auth-fs-opt" data-size="([a-z]+)" aria-checked="(true|false)" tabindex="(0|-1)"><span>([^<]+)<\/span>/u', $html, $radios, PREG_SET_ORDER);
    expect(array_column($radios, 1))->toBe(AdminChromeResolver::FIELDS['text_size'])
        ->and(array_column($radios, 4))->toBe(['Vừa', 'Lớn', 'Rất lớn', 'Cực lớn'])
        ->and(array_column($radios, 2))->toBe(['true', 'false', 'false', 'false'])
        ->and(array_column($radios, 3))->toBe(['0', '-1', '-1', '-1']);

    // The boot script runs in <head>, before the page paints, and knows a zoom for every level.
    $head = strstr($html, '</head>', true);
    expect($head)->toContain("localStorage.getItem('bs-ui')")
        ->toContain("html.style.setProperty('--auth-zoom'")
        ->toContain("var ZOOM = { md: '1', lg: '1.15', xl: '1.3', xxl: '1.45' };")
        ->toContain('auth.css?v=24');
})->with([
    'sign-in' => '/login',
    'forgot password' => '/forgot-password',
]);

it('has the text-size labels in every admin language', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (['auth.text_size', 'auth.text_size_hint'] as $key) {
            expect(__($key, [], $locale))->not->toBe($key);
        }
    }
});

it('keeps the language row off the logo on a tablet-wide window: a line of its own up to 1023px', function (): void {
    $css = (string) file_get_contents(public_path('assets/css/auth.css'));

    $corner = strpos($css, "@media (min-width: 768px) {\n  .auth-lang {\n    position: absolute;");
    $own = strpos($css, <<<'CSS'
        @media (min-width: 768px) and (max-width: 1023.98px) {
          .auth-lang {
            position: relative;
            top: auto;
            right: auto;
            width: 100%;
            justify-content: center;
            margin-bottom: 16px;
          }
        }
        CSS);

    // Same specificity: the narrower rule wins only by standing after the corner's, and it takes back every
    // value the corner sets (a left-over `top` would push the row down onto the logo).
    expect($corner)->toBeInt()->and($own)->toBeInt()->toBeGreaterThan((int) $corner);
});

it('keeps the language buttons slim on a laptop with a touch screen, with a taller unseen tap area', function (): void {
    $css = (string) file_get_contents(public_path('assets/css/auth.css'));

    // Its touchpad is the fine pointer: the slim look is the last word on the size of the buttons there.
    $slim = strpos($css, "@media (min-width: 768px) and (pointer: fine) {\n  .auth-lang-btn {\n    width: 32px;\n    height: 32px;");
    // 32px and 6px above and below: 44px high; 2px on each side meets the next button's half of the 4px gap.
    $tap = strpos($css, "@media (min-width: 768px) and (pointer: fine) and (any-pointer: coarse) {\n  .auth-lang-btn::before {\n    content: '';\n    position: absolute;\n    inset: -6px -2px;\n  }\n}");

    expect($slim)->toBeInt()
        ->and($tap)->toBeInt()->toBeGreaterThan((int) $slim)
        ->and(strrpos($css, "\n  .auth-lang-btn {"))->toBe((int) strpos($css, "\n  .auth-lang-btn {", (int) $slim));
});
