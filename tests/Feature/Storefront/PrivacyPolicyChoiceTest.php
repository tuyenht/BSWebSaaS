<?php

use App\Modules\Admin\Support\Settings\SetConsentPolicyPage;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * The website's chosen privacy page (site setting tracking.consent_policy_page, the page's ulid):
 * the consent bar, its footer link and the lead forms' consent sentence all point at it. Choosing
 * needs settings.manage and takes only a published page of the same website; reading takes the
 * choice only while it is still a published page of this website, and otherwise falls back to the
 * page found by its usual slug (config cms.privacy_page_slugs).
 */

beforeEach(function (): void {
    seedTenancy();
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * A page of $site with one [locale, slug, route path or null] row per translation.
 *
 * @param  list<array{string, string, ?string}>  $translations
 */
function ppcPage(array $translations, int $site = 1, string $type = 'page', string $status = 'published'): Entry
{
    return app(Tenancy::class)->enter($site, function () use ($translations, $type, $status): Entry {
        $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'published_at' => now()]);
        foreach ($translations as [$locale, $slug, $route]) {
            $entry->translations()->create(['locale' => $locale, 'title' => 'Chính sách', 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => []]]);
            if ($route !== null) {
                SiteRoute::query()->create(['locale' => $locale, 'path' => $route, 'entry_id' => $entry->id]);
            }
        }

        return $entry;
    });
}

/** The privacy link of $site in $locale, as a fresh request sees it. */
function ppcUrl(string $locale, int $site = 1): ?string
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, fn (): ?string => app(PrivacyPolicyLink::class)->url($locale));
}

/** Stores $ulid as the choice of $site directly, past the writer's checks. */
function ppcStore(string $ulid, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => PrivacyPolicyLink::SETTING_GROUP, 'key' => PrivacyPolicyLink::SETTING_KEY],
        ['value' => ['ulid' => $ulid]],
    ));
}

/** What $site has stored as its choice, read past RLS. */
function ppcStored(int $site = 1): mixed
{
    $value = DB::connection('pgsql_admin')->table('site_settings')
        ->where('site_id', $site)->where('group_name', PrivacyPolicyLink::SETTING_GROUP)->where('key', PrivacyPolicyLink::SETTING_KEY)
        ->value('value');

    return is_string($value) ? json_decode($value, true) : $value;
}

function ppcAdmin(int $site = 1, bool $allowed = true): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'site-admin', $allowed ? ['settings.manage'] : ['entries.view']));

    return $user->fresh();
}

function ppcChoose(?string $ulid, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => app(SetConsentPolicyPage::class)->handle($ulid));
}

function ppcEnglish(int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
}

it('links the chosen page before the page found by its slug', function (): void {
    ppcPage([['vi', 'chinh-sach-bao-mat', '/chinh-sach-bao-mat']]);
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    expect(ppcUrl('vi'))->toBe('/chinh-sach-bao-mat');

    $this->actingAs(ppcAdmin());
    ppcChoose($chosen->ulid);

    expect(ppcStored())->toBe(['ulid' => $chosen->ulid])
        ->and(ppcUrl('vi'))->toBe('/quy-dinh-du-lieu');
});

it('links a chosen page that has no stored route by its composed path, and a chosen page alone', function (): void {
    $chosen = ppcPage([['vi', 'du-lieu-ca-nhan', null]]);
    expect(ppcUrl('vi'))->toBeNull();

    $this->actingAs(ppcAdmin());
    ppcChoose($chosen->ulid);

    expect(ppcUrl('vi'))->toBe('/du-lieu-ca-nhan');
});

it('falls back to the page found by its slug once the chosen page is unpublished, in the trash or deleted', function (string $how): void {
    ppcPage([['vi', 'chinh-sach-bao-mat', '/chinh-sach-bao-mat']]);
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    $this->actingAs(ppcAdmin());
    ppcChoose($chosen->ulid);
    expect(ppcUrl('vi'))->toBe('/quy-dinh-du-lieu');

    app(Tenancy::class)->enter(1, function () use ($chosen, $how): void {
        $entry = Entry::query()->withTrashed()->findOrFail($chosen->id);
        match ($how) {
            'draft' => $entry->forceFill(['status' => 'draft'])->save(),
            'trash' => $entry->delete(),
            'deleted' => $entry->forceDelete(),
        };
    });

    expect(ppcUrl('vi'))->toBe('/chinh-sach-bao-mat');
})->with(['draft', 'trash', 'deleted']);

it('shows no link when the chosen page is gone and no page has a privacy slug', function (): void {
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    ppcStore($chosen->ulid);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->findOrFail($chosen->id)->delete());

    expect(ppcUrl('vi'))->toBeNull();
});

it('refuses another website\'s page, a post, a page that is not published, and an unknown id, writing nothing', function (): void {
    $other = ppcPage([['vi', 'chinh-sach-b', '/chinh-sach-b']], site: 2);
    $post = ppcPage([['vi', 'bai-viet', '/bai-viet']], type: 'post');
    $draft = ppcPage([['vi', 'nhap', '/nhap']], status: 'draft');
    $this->actingAs(ppcAdmin());

    foreach ([$other->ulid, $post->ulid, $draft->ulid, '01JZZZZZZZZZZZZZZZZZZZZZZZ', ''] as $ulid) {
        expect(fn () => ppcChoose($ulid))->toThrow(fn (SettingsChangeRejected $e) => expect([$e->reason, $e->field])->toBe(['choice_invalid', PrivacyPolicyLink::SETTING_KEY]));
    }

    expect(ppcStored())->toBeNull();
});

it('keeps the earlier choice when a later one is refused', function (): void {
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    $post = ppcPage([['vi', 'bai-viet', '/bai-viet']], type: 'post');
    $this->actingAs(ppcAdmin());
    ppcChoose($chosen->ulid);

    expect(fn () => ppcChoose($post->ulid))->toThrow(SettingsChangeRejected::class)
        ->and(ppcStored())->toBe(['ulid' => $chosen->ulid]);
});

it('never links another website\'s page, even when its id is stored', function (): void {
    ppcPage([['vi', 'chinh-sach-bao-mat', '/chinh-sach-bao-mat']]);
    $other = ppcPage([['vi', 'chinh-sach-b', '/chinh-sach-b']], site: 2);
    ppcStore($other->ulid);

    expect(ppcUrl('vi'))->toBe('/chinh-sach-bao-mat');
    // and a website whose page has no privacy slug shows no link at all
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('type', 'page')->get()->each->forceDelete());
    expect(ppcUrl('vi'))->toBeNull();
});

it('never links a post, even when its id is stored', function (): void {
    $post = ppcPage([['vi', 'bai-viet', '/bai-viet']], type: 'post');
    ppcStore($post->ulid);

    expect(ppcUrl('vi'))->toBeNull();
});

it('asks for the settings permission to choose', function (): void {
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    $this->actingAs(ppcAdmin(allowed: false));

    expect(fn () => ppcChoose($chosen->ulid))->toThrow(AuthorizationException::class)
        ->and(fn () => ppcChoose(null))->toThrow(AuthorizationException::class)
        ->and(ppcStored())->toBeNull();
});

it('asks for the permission on the website being changed, not on another one', function (): void {
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    $this->actingAs(ppcAdmin(site: 2));

    expect(fn () => ppcChoose($chosen->ulid))->toThrow(AuthorizationException::class)
        ->and(ppcStored())->toBeNull();
});

it('goes back to the page found by its slug when the choice is cleared', function (): void {
    ppcPage([['vi', 'chinh-sach-bao-mat', '/chinh-sach-bao-mat']]);
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    $this->actingAs(ppcAdmin());
    ppcChoose($chosen->ulid);

    ppcChoose(null);

    expect(ppcStored())->toBeNull()
        ->and(ppcUrl('vi'))->toBe('/chinh-sach-bao-mat');
});

it('links the chosen page in the visitor\'s language, else in the website\'s default language', function (): void {
    ppcEnglish();
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu'], ['en', 'data-rules', '/data-rules']]);
    $viOnly = ppcPage([['vi', 'du-lieu', '/du-lieu']]);
    $this->actingAs(ppcAdmin());

    ppcChoose($chosen->ulid);
    expect(ppcUrl('en'))->toBe('/en/data-rules')
        ->and(ppcUrl('vi'))->toBe('/quy-dinh-du-lieu');

    ppcChoose($viOnly->ulid);
    expect(ppcUrl('en'))->toBe('/du-lieu');
});

it('falls back when the chosen page has no published words in the visitor\'s or the default language', function (): void {
    ppcEnglish();
    ppcPage([['vi', 'chinh-sach-bao-mat', '/chinh-sach-bao-mat']]);
    $enOnly = ppcPage([['en', 'data-rules', '/data-rules']]);
    ppcStore($enOnly->ulid);

    expect(ppcUrl('en'))->toBe('/en/data-rules')
        ->and(ppcUrl('vi'))->toBe('/chinh-sach-bao-mat');
});

it('reads the choice with the page\'s one settings read, the page in three queries, and once per request', function (): void {
    $chosen = ppcPage([['vi', 'quy-dinh-du-lieu', '/quy-dinh-du-lieu']]);
    ppcStore($chosen->ulid);
    app()->forgetScopedInstances();

    $counts = app(Tenancy::class)->enter(1, function (): array {
        // what every storefront page has read before it draws a link: its settings and its languages
        $settings = countQueries(fn () => app(StorefrontSettings::class)->get('theme', 'tokens'));
        app(SiteLocaleContext::class)->default();
        $first = countQueries(fn () => app(PrivacyPolicyLink::class)->url('vi'));
        $again = countQueries(fn () => app(PrivacyPolicyLink::class)->url('vi'));

        return [$settings, $first, $again];
    });

    expect($counts)->toBe([1, 3, 0]);
});
