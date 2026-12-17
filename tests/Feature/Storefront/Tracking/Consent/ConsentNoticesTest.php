<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * ConsentNotices: the banner texts of the website in context. publish() keeps a snapshot once per
 * (locale, version) — the website's words over the defaults, with the tools in use — and refuses the
 * same version with other words; current() is the newest the website published of a locale; what a
 * page shows (shown()) gets a new version when the words or the tools in use change; each website
 * sees only its own; publishing needs settings.manage.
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
    $texts = DB::connection('pgsql_admin')->table('consent_notices')->pluck('text')->all();
    expect($texts)->toHaveCount(1)
        ->and(json_decode((string) $texts[0], true)['title'])->toBe('A');
});

it('keeps everything the banner shows: the website’s parts over the default words, and the tools in use', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-AAAA1111']));

    $notice = cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'v1', ['title' => 'Cookie của Ánh Kim Hà', 'body' => ' ']));
    $stored = json_decode((string) DB::connection('pgsql_admin')->table('consent_notices')->value('text'), true);

    expect($stored)->toEqual([...ConsentNotices::defaultText('vi'), 'title' => 'Cookie của Ánh Kim Hà', 'tools' => ['analytics' => ['Google Analytics 4']]])
        ->and(array_keys(array_diff_key($stored, ['tools' => 1])))->toEqualCanonicalizing(ConsentNotices::PARTS)
        ->and($notice->text)->toEqual($stored);
});

it('asks again under a new version when a tool is switched on, keeping the website’s words', function (): void {
    $on = fn (string $provider, string $id) => app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => $provider, 'enabled' => true, 'public_id' => $id]));
    $shown = fn (): array => cnsAs(1, fn (ConsentNotices $n) => $n->shown('vi', $n->tools()));
    $on('ga4', 'G-AAAA1111');
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2026-12-13', ['title' => 'Cookie của Ánh Kim Hà']));

    $before = $shown();
    $on('gads', 'AW-123456789');
    $after = $shown();

    expect($before['version'])->toBe('2026-12-13')
        ->and($after['version'])->toStartWith(ConsentNotices::DEFAULT_PREFIX)
        ->and($after['text'])->toBe($before['text'])
        ->and($after['text']['title'])->toBe('Cookie của Ánh Kim Hà');

    // the default words with one tool more are a new version too
    expect(ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4']]))
        ->not->toBe(ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4'], 'ads' => ['Google Ads']]))
        ->not->toBe(ConsentNotices::defaultVersion('vi'));
});

it('shows the published version while the tools it was published with stay on, Analytics and Ads together', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-AAAA1111']);
        SiteIntegration::query()->create(['provider' => 'gads', 'enabled' => true, 'public_id' => 'AW-123456789']);
    });
    $published = cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2026-12-13', ['title' => 'Cookie của Ánh Kim Hà']));
    $shown = cnsAs(1, fn (ConsentNotices $n) => [$n->tools(), $n->shown('vi', $n->tools())]);

    // the stored list comes back from jsonb in its own key order (ads before analytics), the page's in
    // the banner's order: the same tools all the same
    $stored = json_decode((string) DB::connection('pgsql_admin')->table('consent_notices')->where('id', $published->id)->value('text'), true)['tools'];
    expect(array_keys($stored))->toBe(['ads', 'analytics'])
        ->and(array_keys($shown[0]))->toBe(['analytics', 'ads'])
        ->and($shown[1]['version'])->toBe('2026-12-13')
        ->and($shown[1]['text']['title'])->toBe('Cookie của Ánh Kim Hà');
});

it('refuses a malformed locale, version or text', function (string $locale, string $version, array $text): void {
    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publish($locale, $version, $text)))->toThrow(InvalidArgumentException::class);
})->with([
    'a locale in capitals' => ['VI', 'v1', ['title' => 'A']],
    'a version with a space' => ['vi', 'v 1', ['title' => 'A']],
    'an empty text' => ['vi', 'v1', []],
    'a list, not named parts' => ['vi', 'v1', ['A', 'B']],
    'a text over the cap' => ['vi', 'v1', ['body' => str_repeat('a', ConsentNotices::MAX_TEXT)]],
    'a label of the platform’s own' => ['vi', ConsentNotices::DEFAULT_PREFIX.'aaaaaaaaaaaa', ['title' => 'A']],
    'a part the banner does not have' => ['vi', 'v1', ['title' => 'A', 'script' => 'x']],
    'the tools in use, which only the platform names' => ['vi', 'v1', ['title' => 'A', 'tools' => 'x']],
    'a part that is not text' => ['vi', 'v1', ['title' => ['A']]],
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

it('never counts a leftover row of the retired Messenger chat as a tool that needs consent', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->create(['provider' => 'messenger', 'enabled' => true, 'public_id' => '100063789074118', 'load_strategy' => 'facade']);
    });
    expect(cnsAs(1, fn (ConsentNotices $n) => $n->tools()))->toBe([]);

    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-AAAA1111']));
    $shown = cnsAs(1, fn (ConsentNotices $n) => [$n->tools(), $n->shown('vi', $n->tools())]);

    // the banner names Google Analytics alone, and its version is the one Analytics alone gets
    expect($shown[0])->toBe(['analytics' => ['Google Analytics 4']])
        ->and($shown[1]['version'])->toBe(ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4']]));
});

it('publishes every language at once under one new number, and keeps who published it', function (): void {
    $author = User::factory()->create(['name' => 'Nguyễn Văn An']);

    $first = cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'Cookie'], 'en' => ['title' => 'Cookies']], $author->id));
    $second = cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'Cookie mới'], 'en' => ['title' => 'New cookies']], $author->id));
    // another website counts on its own
    $other = cnsAs(2, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'B']], null));

    $rows = DB::connection('pgsql_admin')->table('consent_notices')->orderBy('id')->get(['site_id', 'locale', 'version', 'published_by']);
    expect([$first, $second, $other])->toBe(['2', '3', '2'])     // «Bản 1» is the platform's own words
        ->and($rows->map(fn (object $r): string => "{$r->site_id}:{$r->locale}:{$r->version}:{$r->published_by}")->all())
        ->toBe(["1:vi:2:{$author->id}", "1:en:2:{$author->id}", "1:vi:3:{$author->id}", "1:en:3:{$author->id}", '2:vi:2:'])
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->current('en')?->text['title']))->toBe('New cookies');
});

it('numbers after the highest number a website used, whatever other labels it has', function (): void {
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2026-12-09', ['title' => 'A']));
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '7', ['title' => 'B']));
    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => ConsentNotices::DEFAULT_PREFIX.'aaaaaaaaaaaa', 'text' => '{}']);

    expect(cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'C']], null)))->toBe('8');
});

it('publishes all the languages or none: one bad text writes nothing', function (): void {
    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A'], 'en' => ['script' => 'x']], null)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['VI' => ['title' => 'A']], null)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll([], null)))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(0);
});

it('refuses with a plain error, and writes none of its languages, when someone else takes the number at the same moment', function (): void {
    $admin = DB::connection('pgsql_admin');
    // the other publish lands between reading the next number and writing English under it
    DB::listen(function ($query) use ($admin): void {
        if (str_contains($query->sql, 'insert into consent_notices') && ($query->bindings[1] ?? null) === 'vi' && $admin->table('consent_notices')->count() === 0) {
            $admin->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'en', 'version' => '2', 'text' => '{"title":"theirs"}']);
        }
    });

    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A'], 'en' => ['title' => 'B']], null)))
        ->toThrow(InvalidArgumentException::class, 'published at the same moment');

    // only the other publish's row is left: this one's Vietnamese went back with it
    expect($admin->table('consent_notices')->pluck('locale')->all())->toBe(['en']);
});

it('keeps a notice when its author’s account is removed, with no author', function (): void {
    $author = User::factory()->create(['name' => 'Trần Thị Bình']);
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A']], $author->id));

    DB::connection('pgsql_admin')->table('users')->where('id', $author->id)->delete();

    $versions = cnsAs(1, fn (ConsentNotices $n) => $n->versions(10));
    expect($versions)->toHaveCount(1)
        ->and($versions[0]['version'])->toBe('2')
        ->and($versions[0]['author'])->toBeNull();
});

it('lets only someone who manages the website’s settings publish every language', function (): void {
    $member = User::factory()->create();

    expect(fn () => app(Tenancy::class)->enter(1, function () use ($member) {
        test()->actingAs($member);

        return app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'A']], $member->id);
    }))->toThrow(HttpException::class);
    expect(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(0);
});

it('lists the website’s own versions newest first, each with its languages and author, in one query', function (): void {
    $an = User::factory()->create(['name' => 'Nguyễn Văn An']);
    $binh = User::factory()->create(['name' => 'Trần Thị Bình']);
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'old', ['title' => 'A']));     // a label from before, no author
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'B'], 'en' => ['title' => 'B']], $an->id));
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'C'], 'en' => ['title' => 'C']], $binh->id));
    cnsAs(2, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'other website']], $an->id));
    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => ConsentNotices::DEFAULT_PREFIX.'aaaaaaaaaaaa', 'text' => '{}']);

    $queries = 0;
    $versions = cnsAs(1, function (ConsentNotices $n) use (&$queries): array {
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        return $n->versions(10);
    });

    expect($queries)->toBe(1)
        ->and(array_map(fn (array $v): string => $v['version'].' '.implode(',', $v['locales']).' '.($v['author'] ?? '-'), $versions))
        ->toBe(['3 en,vi Trần Thị Bình', '2 en,vi Nguyễn Văn An', 'old vi -'])
        ->and($versions[0]['published_at'])->toBeInstanceOf(CarbonImmutable::class)
        ->and(cnsAs(1, fn (ConsentNotices $n) => array_column($n->versions(2), 'version')))->toBe(['3', '2']);
});

it('reads the current own notice of many languages in one query', function (): void {
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A'], 'en' => ['title' => 'A']], null));
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'later', ['title' => 'B']));
    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'en', 'version' => ConsentNotices::DEFAULT_PREFIX.'aaaaaaaaaaaa', 'text' => '{}']);
    cnsAs(2, fn (ConsentNotices $n) => $n->publishAll(['zh' => ['title' => 'B']], null));

    $queries = 0;
    $current = cnsAs(1, function (ConsentNotices $n) use (&$queries): array {
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        return $n->currentMany(['vi', 'en', 'zh', 'not a locale']);
    });

    expect($queries)->toBe(1)
        // by language code, the website's newest own notice of each; none for a language it never published
        ->and(array_map(fn ($notice): string => $notice->version, $current))->toBe(['en' => '2', 'vi' => 'later'])
        ->and($current['en']->text['title'])->toBe('A')
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->currentMany([])))->toBe([]);
});
