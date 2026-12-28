<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** Switches $locale on for $siteId's editors (not yet open to visitors), as the migration role. */
function cnsLanguage(int $siteId, string $locale): void
{
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => $siteId, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Runs $run in $siteId's context, signed in as $admin (a new account by default), who may manage its settings. */
function cnsAs(int $siteId, Closure $run, ?User $admin = null): mixed
{
    $admin ??= User::factory()->create();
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

it('has the platform’s short default words in Vietnamese and English, the bar’s button apart from the dialog’s', function (): void {
    $parts = array_flip(['body', 'policy_before', 'policy', 'policy_after', 'options', 'reject', 'accept', 'reject_all', 'save', 'accept_all']);

    expect(array_intersect_key(ConsentNotices::defaultText('vi'), $parts))->toEqual([
        'body' => 'Cookie cần thiết giúp website chạy. Nếu bạn đồng ý, chúng tôi dùng thêm cookie đếm lượt xem và quảng cáo phù hợp. Đổi lại ở «Cài đặt cookie» cuối trang.',
        'policy_before' => '', 'policy' => 'Chính sách dữ liệu cá nhân', 'policy_after' => '',
        'options' => 'Tùy chọn', 'reject' => 'Từ chối', 'accept' => 'Đồng ý',
        'reject_all' => 'Từ chối', 'save' => 'Lưu lựa chọn', 'accept_all' => 'Đồng ý tất cả',
    ])->and(array_intersect_key(ConsentNotices::defaultText('en'), $parts))->toEqual([
        'body' => 'Essential cookies keep the site working. With your consent we also use cookies for visit counts and relevant ads. Change this under “Cookie settings” at the bottom.',
        'policy_before' => '', 'policy' => 'Personal data policy', 'policy_after' => '',
        'options' => 'Options', 'reject' => 'Reject', 'accept' => 'Accept',
        'reject_all' => 'Reject', 'save' => 'Save choices', 'accept_all' => 'Accept all',
    ]);
    // every language says each part in words, never as a key
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        expect(implode(' ', ConsentNotices::defaultText($locale)))->not->toContain('storefront.cookie.');
    }
});

it('keeps a published notice’s own words, its one accept button said in the dialog too, under the same version', function (): void {
    $published = ['title' => 'Cookie của Ánh Kim Hà', 'accept' => 'Đồng ý tất cả', 'reject_all' => 'Từ chối tất cả', 'policy_before' => 'Xem', 'tools' => []];
    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => '2', 'text' => json_encode($published, JSON_THROW_ON_ERROR), 'created_at' => now()]);

    $shown = cnsAs(1, fn (ConsentNotices $n) => $n->shown('vi', []));
    expect($shown['version'])->toBe('2')
        ->and($shown['text'])->toMatchArray(['title' => 'Cookie của Ánh Kim Hà', 'accept' => 'Đồng ý tất cả', 'accept_all' => 'Đồng ý tất cả', 'reject_all' => 'Từ chối tất cả', 'policy_before' => 'Xem']);

    // published now, the bar's own word is the bar's alone
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['accept' => 'Được']]));
    expect(cnsAs(1, fn (ConsentNotices $n) => $n->shown('vi', []))['text'])->toMatchArray(['accept' => 'Được', 'accept_all' => 'Đồng ý tất cả']);
});

it('keeps the default words for a part holding only spaces, of any keyboard', function (string $space): void {
    $notice = cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '1', ['title' => $space, 'body' => 'Câu riêng']));

    expect($notice->text['title'])->toBe(__('storefront.cookie.title', [], 'vi'))->and($notice->text['body'])->toBe('Câu riêng')
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->shown('vi', []))['text']['title'])->toBe(__('storefront.cookie.title', [], 'vi'));
})->with(['plain' => ['  '], 'no-break' => ["\u{00A0}"], 'ideographic' => ["\u{3000}"]]);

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
    cnsLanguage(1, 'en');
    $author = User::factory()->create(['name' => 'Nguyễn Văn An']);

    $first = cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'Cookie'], 'en' => ['title' => 'Cookies']]), $author);
    $second = cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'Cookie mới'], 'en' => ['title' => 'New cookies']]), $author);
    // another website counts on its own
    $someone = User::factory()->create();
    $other = cnsAs(2, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'B']]), $someone);

    $rows = DB::connection('pgsql_admin')->table('consent_notices')->orderBy('id')->get(['site_id', 'locale', 'version', 'published_by']);
    expect([$first, $second, $other])->toBe(['2', '3', '2'])     // «Bản 1» is the platform's own words
        ->and($rows->map(fn (object $r): string => "{$r->site_id}:{$r->locale}:{$r->version}:{$r->published_by}")->all())
        ->toBe(["1:vi:2:{$author->id}", "1:en:2:{$author->id}", "1:vi:3:{$author->id}", "1:en:3:{$author->id}", "2:vi:2:{$someone->id}"])
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->current('en')?->text['title']))->toBe('New cookies');
});

it('records the signed-in account as the author, and none when no one is signed in', function (): void {
    $author = User::factory()->create();
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A']]), $author);
    // a console run has no account; the gate is let through here to reach the write
    Gate::before(fn (?User $user): bool => true);
    app(Tenancy::class)->enter(1, function (): void {
        Auth::forgetGuards();
        app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'B']]);
    });

    expect(DB::connection('pgsql_admin')->table('consent_notices')->orderBy('id')->pluck('published_by')->all())->toBe([$author->id, null]);
});

it('numbers after the highest number a website used, whatever other labels it has', function (): void {
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '2026-12-09', ['title' => 'A']));
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', '7', ['title' => 'B']));
    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => ConsentNotices::DEFAULT_PREFIX.'aaaaaaaaaaaa', 'text' => '{}']);

    expect(cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'C']])))->toBe('8');
});

it('publishes all the languages or none: one bad text writes nothing', function (): void {
    cnsLanguage(1, 'en');

    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A'], 'en' => ['script' => 'x']])))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['VI' => ['title' => 'A']])))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll([])))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(0);
});

it('refuses a language the website has not switched on, or one it has only for another website, and writes nothing', function (): void {
    cnsLanguage(1, 'zh-Hant');
    cnsLanguage(2, 'en');
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'fr', 'is_default' => false, 'enabled' => false, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);

    foreach ([
        'never added' => ['vi' => ['title' => 'A'], 'de' => ['title' => 'B']],
        'switched off' => ['fr' => ['title' => 'B']],
        'another website’s' => ['en' => ['title' => 'B']],
        'the same language written another way' => ['zh-Hant' => ['title' => 'A'], 'zh-HANT' => ['title' => 'B']],
    ] as $case => $byLocale) {
        expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll($byLocale)))
            ->toThrow(InvalidArgumentException::class, 'not switched on', $case);
    }

    expect(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(0)
        ->and(cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['zh-Hant' => ['title' => 'A'], 'vi' => ['title' => 'A']])))->toBe('2');
});

it('lets one publish of a website at a time read the next number, whatever its languages', function (): void {
    cnsLanguage(1, 'en');
    $admin = DB::connection('pgsql_admin');
    $free = [];
    // between reading the next number and writing under it, ask from another session whether this
    // website's publish lock (and another website's) could be taken
    DB::listen(function ($query) use ($admin, &$free): void {
        if ($query->connectionName !== 'pgsql_admin' && str_contains($query->sql, 'coalesce(max(version::bigint), 1) + 1')) {
            foreach ([1, 2] as $site) {
                $free[$site] = (bool) $admin->scalar('select pg_try_advisory_xact_lock(hashtextextended(?, 0))', [ConsentNotices::PUBLISH_LOCK.$site]);
            }
        }
    });

    $vi = cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A']]));
    $en = cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['en' => ['title' => 'B']]));

    // held for this website only, so a publish of English waits for the one of Vietnamese and numbers after it
    expect($free)->toBe([1 => false, 2 => true])
        ->and([$vi, $en])->toBe(['2', '3'])
        ->and(cnsAs(1, fn (ConsentNotices $n) => array_map(fn (array $v): string => $v['version'].' '.implode(',', $v['locales']), $n->versions(10))))
        ->toBe(['3 en', '2 vi']);
});

it('refuses with a plain error, and writes none of its languages, when someone else takes the number at the same moment', function (): void {
    cnsLanguage(1, 'en');
    $admin = DB::connection('pgsql_admin');
    // a label written without the publish lock (publish() of an all-digit label) lands between
    // reading the next number and writing English under it
    DB::listen(function ($query) use ($admin): void {
        if (str_contains($query->sql, 'insert into consent_notices') && ($query->bindings[1] ?? null) === 'vi' && $admin->table('consent_notices')->count() === 0) {
            $admin->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'en', 'version' => '2', 'text' => '{"title":"theirs"}']);
        }
    });

    expect(fn () => cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A'], 'en' => ['title' => 'B']])))
        ->toThrow(InvalidArgumentException::class, 'published at the same moment');

    // only the other publish's row is left: this one's Vietnamese went back with it
    expect($admin->table('consent_notices')->pluck('locale')->all())->toBe(['en']);
});

it('keeps a notice when its author’s account is removed, with no author', function (): void {
    $author = User::factory()->create(['name' => 'Trần Thị Bình']);
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A']]), $author);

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

        return app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'A']]);
    }))->toThrow(HttpException::class);
    expect(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(0);
});

it('lists the website’s own versions newest first, each with its languages and author, in one query', function (): void {
    $an = User::factory()->create(['name' => 'Nguyễn Văn An']);
    $binh = User::factory()->create(['name' => 'Trần Thị Bình']);
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'old', ['title' => 'A']));     // a label from before, no author
    cnsLanguage(1, 'en');
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'B'], 'en' => ['title' => 'B']]), $an);
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'C'], 'en' => ['title' => 'C']]), $binh);
    cnsAs(2, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'other website']]), $an);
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
    cnsLanguage(1, 'en');
    cnsLanguage(2, 'zh');
    cnsAs(1, fn (ConsentNotices $n) => $n->publishAll(['vi' => ['title' => 'A'], 'en' => ['title' => 'A']]));
    cnsAs(1, fn (ConsentNotices $n) => $n->publish('vi', 'later', ['title' => 'B']));
    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'en', 'version' => ConsentNotices::DEFAULT_PREFIX.'aaaaaaaaaaaa', 'text' => '{}']);
    cnsAs(2, fn (ConsentNotices $n) => $n->publishAll(['zh' => ['title' => 'B']]));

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

/*
 * A published notice holds the default words of its day. When one of these five changes, first add its old
 * words to ConsentNotices::EARLIER_DEFAULTS (the admin screen tells a blank part by them), then the new
 * hash here.
 */
it('keeps the earlier default words when a default a website may replace changes', function (string $locale, string $hash): void {
    $words = array_map(fn (string $part): string => ConsentNotices::defaultText($locale)[$part], ['title', 'body', 'options', 'reject', 'accept']);

    expect(substr(hash('sha256', implode("\n", $words)), 0, 16))->toBe($hash);
})->with([
    'vi' => ['vi', '8cb45d125d468341'],
    'en' => ['en', '5863215079c0e1ab'],
    'ja' => ['ja', '7b70c6ae81d2ee3c'],
    'zh' => ['zh', '465b0d6d89f34541'],
]);
