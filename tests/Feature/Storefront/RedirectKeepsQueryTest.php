<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Redirect;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * A link in an advert or a newsletter carries where its visitor comes from (utm_source, gclid…). A redirect inside
 * the website hands it on, on every website and for every kind of redirect; another website is told nothing of it.
 */

function rkqAdd(string $from, string $to, string $locale = 'vi', int $code = 301): void
{
    Redirect::query()->create(['locale' => $locale, 'from_path' => $from, 'to_path' => $to, 'status_code' => $code, 'source' => 'manual']);
}

function rkqAsk(string $address): TestResponse
{
    app()->forgetScopedInstances();

    return test()->get($address);
}

beforeEach(function (): void {
    StorefrontCards::reset();
    $this->first = StorefrontCards::site('Xưởng Một', 'mot.platform.test');
    $second = StorefrontCards::site('Second Works', 'hai.platform.test');
    app(Tenancy::class)->enter($this->first, function (): void {
        rkqAdd('/bai-cu', '/bai-moi');
        rkqAdd('/loc-cu', '/loc?loai=thep#bang');
        rkqAdd('/tam', '/lien-he', code: 302);
        rkqAdd('/san-pham.aspx', '/san-pham');
        rkqAdd('/doi-tac', 'https://doitac.vn/trang');
    });
    app(Tenancy::class)->enter($second, fn () => rkqAdd('/bai-cu', '/trang-khac'));
});

it('hands on what the visitor’s address asked', function (string $asked, string $target, int $code): void {
    rkqAsk('http://mot.platform.test'.$asked)->assertStatus($code)->assertHeader('Location', 'http://mot.platform.test'.$target);
})->with([
    'a moved page' => ['/bai-cu?utm_source=zalo&gclid=abc', '/bai-moi?utm_source=zalo&gclid=abc', 301],
    'a list, without the page of the old one' => ['/bai-cu?page=5&sau=01ABC&utm_source=zalo', '/bai-moi?utm_source=zalo', 301],
    'nothing asked' => ['/bai-cu', '/bai-moi', 301],
    'a new address that asks something itself' => ['/loc-cu?loai=nhom&utm_source=zalo', '/loc?loai=thep&utm_source=zalo#bang', 301],
    'a redirect for a while' => ['/tam?fbclid=x', '/lien-he?fbclid=x', 302],
    'the default language’s code' => ['/vi/bai-bat-ky?utm_source=zalo&page=2', '/bai-bat-ky?utm_source=zalo&page=2', 301],
    'the default language’s home' => ['/vi?utm_source=zalo', '?utm_source=zalo', 301],
    'an older website’s address, without its list page' => ['/san-pham.aspx?page=3&utm_source=zalo', '/san-pham?utm_source=zalo', 301],
]);

it('does the same on another website, with its own redirects', function (): void {
    rkqAsk('http://hai.platform.test/bai-cu?utm_source=zalo')->assertStatus(301)->assertHeader('Location', 'http://hai.platform.test/trang-khac?utm_source=zalo');
});

it('tells another website nothing', function (): void {
    // a super_admin lets this website send visitors elsewhere
    app(Tenancy::class)->enter($this->first, fn () => SiteFeature::query()->create(['feature_key' => 'redirects.external', 'value' => true]));

    rkqAsk('http://mot.platform.test/doi-tac?utm_source=zalo')->assertStatus(301)->assertHeader('Location', 'https://doitac.vn/trang');
});
