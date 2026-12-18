<?php

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/*
 * A search whose database read fails inside the tenant request: the page keeps its header, footer and
 * the words typed, shows the "Chưa tìm được" banner where the results go and answers 503 with Retry-After
 * (not a 500 page). The failed read is a real database error (division by zero), rolled back to the
 * savepoint the controller opens, so the header and footer reads that follow still work.
 */

beforeEach(function (): void {
    seedTenancy();
    seedHomepage(1, 'Ánh Kim Hà');
    RateLimiter::clear('site-search:1|127.0.0.1');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'general', 'key' => 'brand'],
        ['value' => ['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567']],
    ));
});

it('shows the error banner with the words kept and a no-script retry form, answered 503', function (): void {
    $reported = [];
    DB::beforeExecuting(function (string $query) use (&$reported): void {
        if (str_contains($query, '_words') && ! in_array('failed', $reported, true)) {
            $reported[] = 'failed';
            DB::select('select 1/0');
        }
    });

    $response = $this->get('http://a.test/tim-kiem?q='.rawurlencode('đồ gá'));
    $html = $response->getContent();

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('5')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($reported)->toBe(['failed'])
        ->and($html)
        ->toContain('<meta name="robots" content="noindex, follow">')
        ->toContain('<div class="sf-bnr bad" role="alert">')
        ->toContain('Chưa tìm được')
        ->toContain('Máy chủ tìm kiếm đang bận. Từ khoá của bạn vẫn còn trong ô tìm. Bấm Thử lại sau vài giây.')
        // the words are still in the search box
        ->toContain('value="đồ gá"')
        // the retry form is a plain GET that sends the same words again
        ->toMatch('#<form action="[^"]*tim-kiem" method="get" data-search-retry>\s*<input type="hidden" name="q" value="đồ gá">\s*<button type="submit" class="sf-btn out sm">.*Thử lại</button>#s')
        // header and footer were still read after the failed statement
        ->toContain('<footer')
        ->toContain('Xưởng Mẫu');
});

it('keeps the group and the position in the retry form', function (): void {
    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, '_words')) {
            DB::select('select 1/0');
        }
    });

    $html = $this->get('http://a.test/tim-kiem?q=khuon&nhom=sp&sau=01ABC')->assertStatus(503)->getContent();

    expect($html)->toContain('<input type="hidden" name="nhom" value="sp">')
        ->toContain('<input type="hidden" name="sau" value="01ABC">');
});
