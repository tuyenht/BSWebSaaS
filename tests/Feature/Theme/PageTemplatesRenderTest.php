<?php

use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Tests\Fixtures\PageTemplates;
use Tests\Fixtures\StorefrontCards;

/*
 * Every page template of the library (database/page-templates), applied as the builder applies one
 * (brand name in, pictures as library rows), renders on the default theme through the page route:
 * 200, no left-over template marker, no raw translation key, every image from the library, and a
 * bounded number of queries however many blocks the template has. A plan priced 0 says «Liên hệ» with
 * no unit, and a «years» figure is this year minus the start year.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->siteId = StorefrontCards::site('Mẫu Trang', 'mau.platform.test');
    $this->templates = PageTemplates::all();
    app(Tenancy::class)->enter($this->siteId, function (): void {
        $media = PageTemplates::media();
        foreach ($this->templates as $template) {
            StorefrontCards::page(PageTemplates::path($template['key']), $template['label'], PageTemplates::applied($template['body'], $media));
        }
    });
});

/** The storefront HTML of one template's page. */
function templatePage(object $test, string $key): string
{
    return (string) $test->get('http://mau.platform.test'.PageTemplates::path($key))->assertOk()->getContent();
}

it('renders every template of the library with no left-over marker and a bounded query count', function (): void {
    expect($this->templates)->not->toBeEmpty()
        ->toHaveCount(count(app(PageTemplateLibrary::class)->templates()));
    // the budget QueryBudgetTest holds a page of blocks that list posts and products to
    $budget = 24;
    $problems = [];
    $most = 0;
    foreach ($this->templates as $template) {
        $html = '';
        $queries = countQueries(function () use (&$html, $template): void {
            $html = templatePage($this, $template['key']);
        });
        $most = max($most, $queries);
        $text = html_entity_decode(strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $html)));
        $found = array_filter([
            ':brand' => str_contains($html, ':brand'),
            'media slot' => str_contains($html, '{&quot;media&quot;') || str_contains($html, '{"media"'),
            'translation key' => preg_match('~\b(storefront|theme|entries|validation)\.[a-z][a-z0-9_]*\b~', $text) === 1,
            'image not from the library' => preg_match('~<img\b[^>]*\bsrc="(?!https://files\.test/s/library/)[^"]*"~', $html) === 1,
            'over the query budget' => $queries > $budget,
        ]);
        if ($found !== []) {
            $problems[$template['key']] = array_keys($found);
        }
    }

    expect($problems)->toBe([])->and($most)->toBeLessThanOrEqual($budget);
});

it('prints «Liên hệ» with no unit for a plan priced 0', function (): void {
    $html = templatePage($this, 'template:pricing-page');

    preg_match_all('~<li class="sf-plan[^"]*">(.*?)</li>\s*(?=<li class="sf-plan|</ul>\s*</div>|</ul>\s*</section>)~s', $html, $plans);
    $premium = collect($plans[1])->first(fn (string $plan): bool => str_contains($plan, 'Cao cấp'));

    expect($premium)->not->toBeNull()
        ->and($premium)->toContain('<span class="sf-plan__amount">Liên hệ</span>')
        ->and($premium)->not->toContain('sf-plan__unit')
        ->and($html)->toContain('<span class="sf-plan__amount">1.990.000'."\u{A0}".'₫</span> <span class="sf-plan__unit">/tháng</span>');
});

it('prints a «years» figure as this year minus the start year', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2031-06-15 10:00', 'Asia/Ho_Chi_Minh'));

    // started in 2010 → 21 years; started in 2019 (with a «+» typed by the template) → 12 years
    expect(templatePage($this, 'template:company-home'))->toContain('<span>21</span><span class="sf-stat__suffix">+</span>')
        ->and(templatePage($this, 'template:av-gioi-thieu'))->toContain('<span>12</span><span class="sf-stat__suffix">+</span>');

    CarbonImmutable::setTestNow();
});

it('keeps the hero text in a 40rem column so it stays off the right of the picture', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-hero.css'));
    $rule = function (string $selector) use ($css): string {
        preg_match('~(?:^|\n)'.preg_quote($selector, '~').' \{([^}]*)\}~', $css, $match);

        return $match[1] ?? '';
    };

    // the heading wraps at 40rem (at 1440px it used to run to 1325px, over the decoration from 1123px)
    expect($rule('.hero__heading'))->toContain('max-width: 40rem;')
        ->and($rule('.hero__subheading'))->toContain('max-width: 33.75rem;')
        ->and($rule(".sf-s--a-center .hero .hero__heading,\n.sf-s--a-center .hero .hero__subheading"))->toContain('margin-inline: auto;')
        // centred, the heading takes the design's wider centred column and the buttons sit as a centred row
        ->and($rule('.sf-s--a-center .hero .hero__heading'))->toContain('max-width: 47.5rem;')
        ->and($rule('.sf-s--a-center .hero .hero__cta'))->toContain('margin-inline: 0.375rem;');
});

it('packs a plan’s lines at the top of its card, however many lines its neighbours have', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-blocks.css'));
    preg_match('~\n\.sf-plan__features \{([^}]*)\}~', $css, $match);

    // the list grows to line the buttons up; without align-content its two lines spread down a card
    // whose neighbours have three
    expect($match[1] ?? '')->toContain('flex: 1;')->toContain('align-content: start;');

    // a plan with no lines prints no list, so its button keeps to the foot of the card by itself
    preg_match('~\n\.sf-plan__cta \{([^}]*)\}~', $css, $cta);
    expect($cta[1] ?? '')->toContain('margin-top: auto;');
});
