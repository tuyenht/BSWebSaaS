<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * ConsentNotices: the banner texts of the website in context. publish() keeps a text once per
 * (locale, version) and refuses the same version with other words; current() is the newest of a
 * locale; each website sees only its own; publishing needs settings.manage.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** Runs $run in $siteId's context, signed in as someone who may manage its settings. */
function cnsAs(int $siteId, Closure $run): mixed
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return app(Tenancy::class)->enter($siteId, function () use ($admin, $run): mixed {
        test()->actingAs($admin->fresh());

        return $run(app(ConsentNotices::class));
    });
}

it('records a banner text once per version, and the newest version is the current one', function (): void {
    $text = ['title' => 'Website dùng cookie', 'body' => 'Chúng tôi đo lượt xem…', 'accept' => 'Đồng ý'];

    $first = cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2026-12-09', $text));
    $again = cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2026-12-09', array_reverse($text, true)));   // same words, other key order

    expect($again->id)->toBe($first->id)
        ->and($first->text)->toMatchArray($text)
        ->and(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(1)
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->current('vi')?->version))->toBe('2026-12-09');

    $second = cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2027-01-01', [...$text, 'accept' => 'Chấp nhận']));
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('en', 'v1', ['title' => 'Cookies']));

    expect(cnsAs(1, fn (ConsentNotices $n) => $n->current('vi')?->id))->toBe($second->id)
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->current('en')?->version))->toBe('v1')
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->current('fr')))->toBeNull()
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->current('not a locale')))->toBeNull();
});

it('refuses to publish again a version older than the newest, whose choices would all be refused', function (): void {
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v1', ['title' => 'A']));
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v2', ['title' => 'B']));

    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v1', ['title' => 'A'])))
        ->toThrow(InvalidArgumentException::class, 'not the newest')
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v2', ['title' => 'B'])->version))->toBe('v2');
});

it('refuses another text under a version already published', function (): void {
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v1', ['title' => 'A']));

    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v1', ['title' => 'B'])))
        ->toThrow(InvalidArgumentException::class, 'already holds another text');
    expect(DB::connection('pgsql_admin')->table('consent_notices')->pluck('text')->all())->toBe(['{"title": "A"}']);
});

it('refuses a malformed locale, version or text', function (string $locale, string $version, array $text): void {
    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publish($locale, $version, $text)))->toThrow(InvalidArgumentException::class);
})->with([
    'a locale in capitals' => ['VI', 'v1', ['title' => 'A']],
    'a version with a space' => ['vi', 'v 1', ['title' => 'A']],
    'an empty text' => ['vi', 'v1', []],
    'a list, not named parts' => ['vi', 'v1', ['A', 'B']],
    'a text over the cap' => ['vi', 'v1', ['body' => str_repeat('a', ConsentNotices::MAX_TEXT)]],
]);

it('keeps each website’s notices to itself', function (): void {
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'a1', ['title' => 'A']));
    cnsAs(2, fn (ConsentNotices $n) => $n->publish('vi', 'b1', ['title' => 'B']));

    expect(cnsAs(1, fn (ConsentNotices $n) => $n->current('vi')?->version))->toBe('a1')
        ->and(cnsAs(2, fn (ConsentNotices $n) => $n->current('vi')?->version))->toBe('b1')
        // the same version label on another website is its own notice
        ->and(cnsAs(2, fn (ConsentNotices $n) => $n->publish('vi', 'a1', ['title' => 'other words'])->site_id))->toBe(2);
});

it('lets only someone who manages the website’s settings publish', function (): void {
    $member = User::factory()->create();

    expect(fn () => app(Tenancy::class)->enter(1, function () use ($member) {
        test()->actingAs($member);

        return app(ConsentNotices::class)->publish('vi', 'v1', ['title' => 'A']);
    }))->toThrow(HttpException::class);
    expect(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(0);
});
