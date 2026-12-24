<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The reminder on «Tích hợp & theo dõi»: the website's privacy page still says it uses no tracking
 * tools while a measuring or advertising tool is on. It links to the page in the editor for a member
 * who may edit it, and goes by itself once the sentence is edited or no such tool runs.
 */

const PPR_OLD = 'Website không dùng cookie quảng cáo và không dùng công cụ theo dõi hay phân tích hành vi người xem.';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    Cache::flush();
});

/** @param  list<string>  $permissions */
function pprMember(array $permissions = [], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'ppr-'.$user->id, ['settings.manage', ...$permissions]));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** @return array{blocks: list<array<string, mixed>>} */
function pprBody(string $sentence): array
{
    return ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Cookie và bản đồ', 'paragraphs' => [$sentence]]]]];
}

function pprPage(string $sentence = PPR_OLD, string $slug = 'chinh-sach-bao-mat', int $site = 1, string $title = 'Chính sách bảo mật', ?int $author = null): Entry
{
    return app(Tenancy::class)->enter($site, function () use ($sentence, $slug, $title, $author): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now(), 'author_id' => $author]);
        $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'published', 'body' => pprBody($sentence)]);

        return $entry;
    });
}

function pprTool(string $tool = 'ga4', string $id = 'G-8XY2AVML7Q', int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteIntegration::query()->updateOrCreate(['provider' => $tool], ['enabled' => true, 'public_id' => $id]));
}

/** The reminder as website 1's screen draws it for $user, or null when it draws none. */
function pprNote(User $user): ?string
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter(1, function () use ($user): ?string {
        $document = HTMLDocument::createFromString(Livewire::actingAs($user)->test(IntegrationsSettings::class)->html(), LIBXML_NOERROR);
        $note = $document->querySelector('[data-int-policy-note]');

        return $note === null ? null : (string) $document->saveHtml($note);
    });
}

function pprSentence(string $key, string $tools = 'Google Analytics 4', string $page = 'Chính sách bảo mật'): string
{
    return e(__($key, ['page' => $page, 'tools' => $tools]));
}

it('says the sentence is still there and links an editor to the page', function (): void {
    $page = pprPage();
    pprTool();
    pprTool('meta', '123456789012345');

    $note = pprNote(pprMember(['entries.edit.any']));

    expect($note)->toContain('role="status"')
        ->toContain(pprSentence('admin.int.policy_fix', 'Google Analytics 4'.__('admin.int.list_and').'Meta Pixel (Facebook)'))
        ->toContain('href="'.route('admin.entries.edit', ['ulid' => $page->ulid]).'"')
        ->toContain(e(__('admin.int.policy_button')))
        ->not->toContain('/'.$page->id.'/edit');
});

it('lets an author with their own pages only correct their own page', function (): void {
    $author = pprMember(['entries.edit.own']);
    $page = pprPage(author: $author->id);
    pprTool();

    expect(pprNote($author))->toContain('href="'.route('admin.entries.edit', ['ulid' => $page->ulid]).'"')
        ->and(pprNote(pprMember(['entries.edit.own'])))->toContain(pprSentence('admin.int.policy_ask'))->not->toContain('href=');
});

it('asks a member who may not edit the page to pass it on, with no link', function (): void {
    pprPage();
    pprTool();

    expect(pprNote(pprMember()))->toContain(pprSentence('admin.int.policy_ask'))
        ->not->toContain('href=')
        ->not->toContain(e(__('admin.int.policy_button')));
});

it('finds the sentence whatever its letter case', function (): void {
    pprPage(mb_strtoupper(PPR_OLD));
    pprTool();

    expect(pprNote(pprMember()))->not->toBeNull();
});

it('finds the sentence as a visitor reads it, marks and all', function (string $sentence): void {
    pprPage($sentence);
    pprTool();

    expect(pprNote(pprMember()))->not->toBeNull();
})->with([
    'the half about cookies taken out' => ['Website không dùng công cụ theo dõi hay phân tích hành vi người xem.'],
    'bold in the editor' => ['Website <strong>không dùng</strong> công cụ theo dõi.'],
    'bold in a plain text block' => ['Website **không** dùng công cụ theo dõi.'],
    'spaces that do not break' => ["Website không\u{a0}dùng công cụ&nbsp;theo dõi."],
    'a line break in the editor' => ['Website không dùng<br>công cụ theo dõi.'],
    'a line break in a plain text block' => ["Website không dùng\ncông cụ theo dõi."],
    'after a sign that is no mark' => ['Với đơn < 5 sản phẩm, website không dùng công cụ theo dõi -> xem thêm.'],
]);

it('leaves the model page\'s words of today alone', function (): void {
    pprPage('Website có thể dùng công cụ đếm lượt xem và công cụ quảng cáo của bên khác, như Google, Facebook hoặc TikTok. Các công cụ này có thể đặt cookie trên trình duyệt của bạn.');
    pprTool();

    expect(pprNote(pprMember()))->toBeNull();
});

it('asks about the page and the words a Vietnamese reader is given, whatever the main language', function (): void {
    $page = pprPage();   // published in Vietnamese only
    pprTool();
    DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->update(['is_default' => false]);
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => true, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create([
        'group_name' => PrivacyPolicyLink::SETTING_GROUP, 'key' => PrivacyPolicyLink::SETTING_KEY, 'value' => ['ulid' => $page->ulid],
    ]));
    Cache::flush();
    $user = pprMember(['entries.edit.any']);

    expect(pprNote($user))->toContain(pprSentence('admin.int.policy_fix'))
        ->toContain('href="'.route('admin.entries.edit', ['ulid' => $page->ulid, 'locale' => 'vi']).'"');

    DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'vi')->update(['is_public' => false]);
    Cache::flush();

    expect(pprNote($user))->toBeNull();
});

// the sentence in the page found, whether this member may edit it, and the page's name in the cookie notice panel's list
it('costs the screen at most three statements when there is a page to correct', function (): void {
    pprTool();
    $user = pprMember(['entries.edit.any']);
    $count = function () use ($user): int {
        $queries = 0;
        $listening = true;
        DB::listen(function () use (&$queries, &$listening): void {
            $queries += $listening ? 1 : 0;
        });
        pprNote($user);
        $listening = false;

        return $queries;
    };
    $count();   // the first opening fills the caches
    $without = $count();
    pprPage();

    expect($count() - $without)->toBeLessThanOrEqual(3);
});

it('goes once the sentence is edited', function (): void {
    $page = pprPage();
    pprTool();
    $user = pprMember();
    expect(pprNote($user))->not->toBeNull();

    app(Tenancy::class)->enter(1, fn () => $page->translations()->firstOrFail()->update(['body' => pprBody('Website dùng công cụ đo lượt truy cập khi bạn đồng ý.')]));

    expect(pprNote($user))->toBeNull();
});

it('stays away with no measuring or advertising tool on', function (): void {
    pprPage();
    $user = pprMember(['entries.edit.any']);
    expect(pprNote($user))->toBeNull();

    // a chat tool asks for no consent group, and a tool without its id runs nothing
    pprTool('tawk', '0123456789abcdef01234567/1abcde');
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => null]));

    expect(pprNote($user))->toBeNull();
});

it('counts the saved tools only, not a switch turned in the form', function (): void {
    pprPage();
    $user = pprMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(IntegrationsSettings::class)
            ->call('toggle', 'ga4')->set('ids.ga4', 'G-8XY2AVML7Q')
            ->assertDontSeeHtml('data-int-policy-note')
            ->call('save')->assertSeeHtml('data-int-policy-note');
    });
});

it('stays away when the plan does not give the tools', function (): void {
    pprPage();
    pprTool();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->firstOrFail()->update(['value' => false]));
    Cache::flush();

    expect(pprNote(pprMember(['entries.edit.any'])))->toBeNull();
});

it('looks at the chosen page first, and at the page with the usual address otherwise', function (): void {
    pprPage('Câu đã sửa.');
    $chosen = pprPage(slug: 'quyen-rieng-tu', title: 'Quyền riêng tư');
    pprTool();
    $user = pprMember();
    expect(pprNote($user))->toBeNull();

    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create([
        'group_name' => PrivacyPolicyLink::SETTING_GROUP, 'key' => PrivacyPolicyLink::SETTING_KEY, 'value' => ['ulid' => $chosen->ulid],
    ]));

    expect(pprNote($user))->toContain(pprSentence('admin.int.policy_ask', page: 'Quyền riêng tư'));
});

it('never looks at another website\'s page', function (): void {
    $other = pprPage(site: 2);
    pprTool();
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create([
        'group_name' => PrivacyPolicyLink::SETTING_GROUP, 'key' => PrivacyPolicyLink::SETTING_KEY, 'value' => ['ulid' => $other->ulid],
    ]));

    expect(pprNote(pprMember(['entries.edit.any'])))->toBeNull();
});

it('escapes the page title', function (): void {
    pprPage(title: '<img src=x onerror=alert(1)>');
    pprTool();

    expect(pprNote(pprMember()))->toContain('&lt;img src=x onerror=alert(1)&gt;')->not->toContain('<img');
});

it('has every sentence in each admin language', function (string $locale): void {
    $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach (['admin.int.policy_fix', 'admin.int.policy_ask'] as $key) {
        expect($lines[$key] ?? '')->toContain(':page')->toContain(':tools');
    }
    expect($lines['admin.int.policy_button'] ?? '')->not->toBe('');
})->with(['vi', 'en', 'ja', 'zh']);
