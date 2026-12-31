<?php

use App\Modules\Admin\Livewire\Categories\Index as CategoriesIndex;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\UpdateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the category panel (board 10): the category's name translated
 * by AI (faked here, never a real call) from the source name as the panel holds it, handed back to the
 * panel and stored only by «Lưu». Charged for the names handed back; a refusal, a fault, a name given or a
 * category deleted meanwhile charges nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    // a written part keeps its slot until the commit, and each of these tests is one transaction
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.translate.concurrent' => 3, 'bs-ai.translate.platform' => 3]);
    $this->editor = caiUser();
    [$this->root, $this->category] = caiSection(1);
});

afterEach(fn () => resetAiLedger());

const CAI_NAME = 'Tin công ty';

/** @param  list<string>  $rights */
function caiUser(array $rights = ['taxonomies.manage', 'entries.view'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'cai-'.md5(implode(',', $rights)), $rights));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** @return array{Taxonomy, Taxonomy} the section's root and one category under it */
function caiSection(int $site): array
{
    return app(Tenancy::class)->enter($site, function (): array {
        $create = app(CreateTaxonomy::class);
        $root = $create->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

        return [$root, $create->handle('post_cat', $root, new TaxonomyData(names: ['vi' => CAI_NAME]))];
    });
}

/** Runs $test inside website 1, which also writes in these languages. */
function caiIn(array $languages, Closure $test): void
{
    app(Tenancy::class)->enter(1, function () use ($languages, $test): void {
        foreach ($languages as $code) {
            SiteLocale::query()->updateOrCreate(['locale' => $code], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        }
        app(SiteLanguages::class)->forget();
        $test();
    });
}

/** The AI answers "EN: <text>" for each text; $meanwhile runs while it works. */
function caiFake(?Closure $meanwhile = null): void
{
    TextTranslationAgent::fake(function (string $prompt) use ($meanwhile): array {
        $meanwhile?->__invoke();

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
}

function caiPage(User $user): Testable
{
    return Livewire::withQueryParams(['section' => 'tin-tuc'])->actingAs($user->fresh() ?? $user)->test(CategoriesIndex::class);
}

/**
 * What the panel sends for a stored category, or for one being added ($key null).
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function caiItem(?string $key, array $more = []): array
{
    return $more + ['section' => 'tin-tuc', 'key' => $key, 'parent' => null, 'names' => ['vi' => CAI_NAME, 'en' => ''], 'read' => ['vi' => CAI_NAME, 'en' => '']];
}

/** @return array<string, mixed> what the browser gets back from $method */
function caiCall(Testable $page, string $method, mixed ...$arguments): array
{
    return $page->call($method, ...$arguments)->effects['returns'][0] ?? [];
}

/** The chip's sentence as the page hands it to the drawer's script. */
function caiTip(Testable $page): string
{
    preg_match('/quotaTip\\\\u0022:\\\\u0022(.*?)\\\\u0022/', $page->html(), $found);

    return (string) json_decode('"'.str_replace('\\\\', '\\', $found[1] ?? '').'"');
}

/** What the ledger holds as used, read inside the test's own transaction. */
function caiCharged(): int
{
    return app(AiWordQuota::class)->state()['used'];
}

/** Whether this connection holds the lock every change of website 1's categories takes (TaxonomyTree::lock). */
function caiTreeLocked(): bool
{
    // a lock on one bigint is listed as its two halves, with objsubid 1
    return DB::scalar(<<<'SQL'
        select exists (
            select 1 from pg_locks
            where locktype = 'advisory' and granted and pid = pg_backend_pid() and objsubid = 1
                and ((classid::bigint << 32) | objid::bigint) = hashtextextended('taxonomies:1', 0)
        )
        SQL) === true;
}

/** @return array<string, string> the stored names, by language */
function caiNames(Taxonomy $category): array
{
    return $category->translations()->orderBy('locale')->pluck('name', 'locale')->all();
}

it('translates the name into the panel, charges the words sent, and stores nothing before «Lưu»', function (): void {
    caiFake();
    caiIn(['en'], function (): void {
        $page = caiPage($this->editor);
        // the source is what the panel holds, saved or not
        $got = caiCall($page, 'aiFill', caiItem($this->category->ulid, ['names' => ['vi' => '  Tin nội bộ ', 'en' => ' ']]), 'en');
        $words = AiWordQuota::words(['Tin nội bộ']);

        expect($got['ok'])->toBeTrue()
            ->and($got['texts'])->toBe(['name' => 'EN: Tin nội bộ'])
            ->and($got['words'])->toBe($words)
            ->and($got['lines'])->toBe([])
            ->and(caiCharged())->toBe($words)
            ->and(caiNames($this->category))->toBe(['vi' => CAI_NAME]);

        $saved = caiCall($page, 'save', 'tin-tuc', $this->category->ulid, null, ['names' => ['vi' => 'Tin nội bộ', 'en' => $got['texts']['name']], 'slugs' => ['en' => 'en-tin-noi-bo'], 'aiRead' => ['en' => '']]);
        expect($saved['ok'])->toBeTrue()->and($saved)->not->toHaveKey('kept')
            ->and(caiNames($this->category))->toBe(['en' => 'EN: Tin nội bộ', 'vi' => 'Tin nội bộ']);
    });
    TextTranslationAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains((string) $prompt->agent->instructions(), 'one category of a website')
        && str_contains((string) $prompt->agent->instructions(), 'the category title'));
});

it('translates the name of a category that is not saved yet, at the top and under another', function (string $place): void {
    caiFake();
    caiIn(['en'], function () use ($place): void {
        $parent = ['top' => null, 'root' => $this->root->ulid, 'category' => $this->category->ulid][$place];
        expect(caiCall(caiPage($this->editor), 'aiFill', caiItem(null, ['parent' => $parent, 'read' => []]), 'en')['texts'])->toBe(['name' => 'EN: '.CAI_NAME])
            ->and(Taxonomy::query()->count())->toBe(2);
    });
})->with(['top', 'root', 'category']);

it('never fills a language that has a name, typed in the panel or stored by somebody else', function (): void {
    caiFake();
    caiIn(['en'], function (): void {
        $page = caiPage($this->editor);
        $filled = __('entries.ai.err_filled', ['lang' => 'Tiếng Anh']);
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid, ['names' => ['vi' => CAI_NAME, 'en' => 'My own']]), 'en')['message'])->toBe($filled);

        app(UpdateTaxonomy::class)->handle($this->category, new TaxonomyData(names: ['en' => 'Company news']));
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en')['message'])->toBe($filled);
        TextTranslationAgent::assertNeverPrompted();

        // a name the panel read and the person emptied is filled again
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid, ['read' => ['en' => 'Company news']]), 'en')['ok'])->toBeTrue();
    });
});

it('charges nothing when the name was given, or the category deleted, while the AI was working', function (string $case): void {
    caiFake(fn () => $case === 'gone'
        ? Taxonomy::query()->whereKey($this->category->id)->first()->delete()
        : app(UpdateTaxonomy::class)->handle($this->category, new TaxonomyData(names: ['en' => 'Company news'])));
    caiIn(['en'], function () use ($case): void {
        $got = caiCall(caiPage($this->editor), 'aiFill', caiItem($this->category->ulid), 'en');
        expect($got['ok'])->toBeFalse()->and($got['texts'])->toBe([])->and($got['words'])->toBe(0)
            ->and($got['message'])->toBe($case === 'gone' ? __('admin.ai_form.gone') : __('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(caiCharged())->toBe(0);
    });
})->with(['gone', 'filled']);

it('takes the lock of the website\'s categories before it charges, and never while the AI is working', function (): void {
    $asking = null;
    caiFake(function () use (&$asking): void {
        $asking = caiTreeLocked();
    });
    caiIn(['en'], function () use (&$asking): void {
        expect(caiCall(caiPage($this->editor), 'aiFill', caiItem($this->category->ulid), 'en')['ok'])->toBeTrue()
            ->and($asking)->toBeFalse()
            ->and(caiTreeLocked())->toBeTrue();
    });
});

it('charges nothing for a fault or an empty answer', function (mixed $answer): void {
    TextTranslationAgent::fake(fn (): array => $answer instanceof Throwable ? throw $answer : ['translations' => $answer]);
    caiIn(['en'], function (): void {
        $got = caiCall(caiPage($this->editor), 'aiFill', caiItem($this->category->ulid), 'en');
        expect($got['ok'])->toBeFalse()->and($got['message'])->toBe(__('entries.ai.err_failed'))->and($got['texts'])->toBe([])->and(caiCharged())->toBe(0);
    });
    expect(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
})->with([
    'a fault' => fn () => new RuntimeException('provider down'),
    'nothing' => fn () => [' '],
]);

it('keeps a translated name to what a name may hold', function (): void {
    TextTranslationAgent::fake(fn (): array => ['translations' => ["News\nof ".str_repeat('the company ', 20)]]);
    caiIn(['en'], function (): void {
        $got = caiCall(caiPage($this->editor), 'aiFill', caiItem($this->category->ulid), 'en');
        expect($got['texts']['name'])->toStartWith('News of the company')->and(mb_strlen($got['texts']['name']))->toBeLessThanOrEqual(TaxonomyRules::NAME_MAX)
            ->and($got['lines'])->toBe([__('admin.ai_form.cut', ['lang' => 'Tiếng Anh', 'count' => 1])]);
    });
});

it('refuses the whole run before any word is spent when its languages need more than is left', function (): void {
    caiFake();
    $one = AiWordQuota::words([CAI_NAME]);
    aiWordsPlan($one * 2 - 1);
    caiIn(['en', 'ja'], function () use ($one): void {
        $page = caiPage($this->editor);
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en', ['ja'])['message'])
            ->toBe(__('entries.ai.err_quota_month', ['words' => $one * 2, 'left' => $one * 2 - 1]))->and(caiCharged())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en')['ok'])->toBeTrue()->and(caiCharged())->toBe($one);
    });
});

it('refuses a missing or too long source name, a language the website lacks and a forged item, in plain words', function (): void {
    caiFake();
    caiIn(['en'], function (): void {
        $page = caiPage($this->editor);
        $key = $this->category->ulid;
        expect(caiCall($page, 'aiFill', caiItem($key, ['names' => ['vi' => ' ']]), 'en')['message'])->toBe(__('categories.ui_ai_need', ['name' => 'Tiếng Việt']))
            ->and(caiCall($page, 'aiFill', caiItem($key, ['names' => ['vi' => str_repeat('a ', 100)]]), 'en')['message'])->toBe(__('categories.reason_name_invalid'));
        foreach (['vi', 'fr', '', null, 5, ['en']] as $code) {
            expect(caiCall($page, 'aiFill', caiItem($key), $code)['message'])->toBe(__('entries.ai.err_language'));
        }
        foreach ([null, 'x', [], caiItem($key, ['names' => null]), caiItem($key, ['names' => ['vi' => ['x']]]), caiItem($key, ['read' => 'x']), caiItem('1'), caiItem((string) $this->category->id), caiItem(null, ['parent' => 5]), caiItem($key, ['section' => ['x']]), caiItem($key, ['section' => 'khac'])] as $item) {
            $got = caiCall($page, 'aiFill', $item, 'en');
            expect($got['ok'])->toBeFalse()->and($got['message'])->toBeString()->not->toBe('')->and($got['texts'])->toBe([]);
        }
        TextTranslationAgent::assertNeverPrompted();
        expect(caiCharged())->toBe(0);
    });
});

it('never finds another website\'s category, as the one translated or as the place of a new one', function (): void {
    caiFake();
    [, $foreign] = caiSection(2);
    caiIn(['en'], function () use ($foreign): void {
        $page = caiPage($this->editor);
        expect(caiCall($page, 'aiFill', caiItem($foreign->ulid), 'en'))->toMatchArray(['ok' => false, 'texts' => [], 'message' => __('categories.reason_taxonomy_invalid')])
            ->and(caiCall($page, 'aiFill', caiItem(null, ['parent' => $foreign->ulid]), 'en'))->toMatchArray(['ok' => false, 'texts' => []]);
        TextTranslationAgent::assertNeverPrompted();
        expect(caiCharged())->toBe(0);
    });
});

it('refuses a category outside the member\'s limits, and a new one at the top', function (): void {
    caiFake();
    caiIn(['en'], function (): void {
        $mine = app(CreateTaxonomy::class)->handle('post_cat', $this->root, new TaxonomyData(names: ['vi' => 'Của tôi']));
        MemberCategoryScope::query()->create(['user_id' => $this->editor->id, 'taxonomy_id' => $mine->id]);
        app(CategoryScopes::class)->forget();
        $page = caiPage($this->editor);
        $outside = __('categories.reason_outside_category_limits');

        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en')['message'])->toBe($outside)
            ->and(caiCall($page, 'aiFill', caiItem(null), 'en')['message'])->toBe($outside);
        TextTranslationAgent::assertNeverPrompted();
        expect(caiCall($page, 'aiFill', caiItem($mine->ulid), 'en')['ok'])->toBeTrue()
            ->and(caiCall($page, 'aiFill', caiItem(null, ['parent' => $mine->ulid]), 'en')['ok'])->toBeTrue();
    });
});

it('refuses a section the plan does not give, for a stored category and a new one', function (): void {
    caiFake();
    aiWordsPlan(1000); // words left, and none of the content sections
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->where('key', 'tin-tuc')->update(['key' => 'posts']));
    config(['tenancy.writes_by_plan' => true]);
    app()->forgetScopedInstances();
    caiIn(['en'], function (): void {
        $page = Livewire::withQueryParams(['section' => 'posts'])->actingAs($this->editor)->test(CategoriesIndex::class);
        $why = ['ok' => false, 'texts' => [], 'words' => 0, 'message' => __('categories.reason_section_read_only')];
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid, ['section' => 'posts']), 'en'))->toMatchArray($why)
            ->and(caiCall($page, 'aiFill', caiItem(null, ['section' => 'posts']), 'en'))->toMatchArray($why)
            ->and(caiCharged())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        // the plan is the reason: with its rule off the same category is translated
        config(['tenancy.writes_by_plan' => false]);
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid, ['section' => 'posts']), 'en')['ok'])->toBeTrue();
    });
});

it('refuses somebody who may not manage categories', function (): void {
    caiFake();
    $writer = caiUser(['entries.view', 'entries.create']);
    caiIn(['en'], function () use ($writer): void {
        $page = caiPage($this->editor);
        auth()->login($writer);
        $page->call('aiFill', caiItem($this->category->ulid), 'en')->assertForbidden();
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('keeps a name somebody gave after the panel opened instead of the AI\'s, and says so', function (): void {
    caiIn(['en', 'ja'], function (): void {
        $page = caiPage($this->editor);
        $slug = fn (): string => (string) $this->category->translations()->where('locale', 'en')->value('slug');
        app(UpdateTaxonomy::class)->handle($this->category, new TaxonomyData(names: ['en' => 'Company news'], descriptions: ['en' => 'By Lan']));
        $theirs = $slug();
        $data = ['names' => ['vi' => CAI_NAME, 'en' => 'EN: x', 'ja' => 'JA: x'], 'slugs' => ['en' => 'en-x', 'ja' => ''], 'descriptions' => ['en' => '', 'ja' => '']];

        $saved = caiCall($page, 'save', 'tin-tuc', $this->category->ulid, null, $data + ['aiRead' => ['en' => '', 'ja' => '']]);
        expect($saved)->toMatchArray(['ok' => true, 'kept' => __('categories.ui_ai_theirs', ['names' => 'Tiếng Anh'])])
            ->and(caiNames($this->category))->toBe(['en' => 'Company news', 'ja' => 'JA: x', 'vi' => CAI_NAME])
            ->and($slug())->toBe($theirs)
            ->and($this->category->translations()->where('locale', 'en')->value('description'))->toBe('By Lan');

        // a name the person typed is theirs to store, as before
        expect(caiCall($page, 'save', 'tin-tuc', $this->category->ulid, null, $data))->not->toHaveKey('kept')
            ->and(caiNames($this->category)['en'])->toBe('EN: x')
            ->and(caiCall($page, 'save', 'tin-tuc', $this->category->ulid, null, $data + ['aiRead' => ['en' => 5]])['ok'])->toBeFalse();
    });
});

it('draws the month\'s words and the button on a website in several languages', function (): void {
    aiWordsPlan(12345);
    caiIn([], fn () => caiPage($this->editor)->assertDontSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-quota'));
    caiIn(['en', 'ja'], function (): void {
        caiPage($this->editor)->assertSeeHtml('data-ai-translate')->assertSeeHtml('data-ai-quota')->assertDontSeeHtml('data-ai-locked')
            ->assertSee('Dịch sang 2 ngôn ngữ')->assertSee('Còn 12.345 từ AI');
    });
});

it('tells bought words apart in the chip\'s sentence, which then no longer says «trong tháng»', function (): void {
    aiWordsPlan(1000);
    $tip = fn (): string => caiTip(caiPage($this->editor));
    caiIn(['en'], fn () => expect($tip())->toContain('từ AI trong tháng')->toContain('tên chuyên mục')->not->toContain(':lots'));
    aiWordsBought(500);
    caiIn(['en'], fn () => expect($tip())->toContain(':left từ AI, trong đó từ mua thêm còn :lots')->toContain('tên chuyên mục')->not->toContain('trong tháng'));
})->after(fn () => DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade'));

it('speaks of document types in the «Văn bản» section', function (): void {
    aiWordsPlan(1000);
    caiFake();
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->where('key', 'tin-tuc')->update(['key' => 'legal_documents']));
    caiIn(['en'], function (): void {
        $page = Livewire::withQueryParams(['section' => 'legal_documents'])->actingAs($this->editor)->test(CategoriesIndex::class);
        $long = caiItem($this->category->ulid, ['section' => 'legal_documents', 'names' => ['vi' => str_repeat('a ', 100)]]);
        expect(caiTip($page))->toContain('tên loại văn bản')
            ->and(caiCall($page, 'aiFill', $long, 'en')['message'])->toBe(__('sections.legal_documents.categories.reason_name_invalid'));
    });
});

it('draws the lock on a plan without AI words, or nothing where upgrades are not sold', function (): void {
    aiWordsPlan(0);
    caiFake();
    $was = app(UpgradeInvitation::class)->isOn();
    caiIn(['en'], function (): void {
        app(UpgradeInvitation::class)->set(true);
        $page = caiPage($this->editor)->assertSeeHtml('data-ai-locked')->assertSee(__('media.drw.ai_lock_note'))->assertDontSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-quota')
            // an editor of categories does not handle the payments: whom to ask, and no button
            ->assertSeeHtml('data-plan-lock-ask')->assertSee(__('admin.pu.ask_billing'))->assertDontSeeHtml('data-plan-lock-cta')->assertDontSee(__('admin.plan_lock.cta'));
        // the lock's mark of the message, as the page hands it to the script
        preg_match('/ d="([^"]+)"/', Blade::render('<x-bs-admin::icon name="ri-lock" />'), $lock);
        expect($page->html())->toMatch('/lockMark.{0,400}'.preg_quote($lock[1], '/').'/s');
        expect($page->html())->toContain(trim((string) Js::from(__('form_builder.ai.lock_toast_ask')), "'"));
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en')['message'])->toBe(__('catalog.ai.locked'));
        app(UpgradeInvitation::class)->set(false);
        caiPage($this->editor)->assertDontSeeHtml('data-ai-locked')->assertDontSeeHtml('data-ai-translate');
        TextTranslationAgent::assertNeverPrompted();
    });
    app(UpgradeInvitation::class)->set($was);
});

it('names in the lock\'s message the button drawn beside it, and none where no button is drawn', function (): void {
    aiWordsPlan(0);
    caiFake();
    $owner = caiUser(['taxonomies.manage', 'entries.view', 'billing.manage', 'settings.manage']);
    // the message as the page hands it to the drawer's script
    $message = fn (string $text): string => substr((string) Js::from(['locked' => $text]), strlen("JSON.parse('{"), -strlen('}\')'));
    $was = app(UpgradeInvitation::class)->isOn();
    caiIn(['en'], function () use ($owner, $message): void {
        app(UpgradeInvitation::class)->set(true);
        caiPage($owner)->assertSeeHtml('data-plan-lock-cta')
            ->assertSee($message('Gói hiện tại chưa có tính năng Dịch — bấm "Xem gói nâng cấp" ở ngay cạnh.'), false);

        // no way to reach the support desk: nothing leads there
        config(['support.mailbox' => '', 'mail.from.address' => '']);
        caiPage($owner)->assertSeeHtml('data-ai-locked')->assertDontSeeHtml('data-plan-lock-cta')->assertDontSeeHtml('data-plan-lock-ask')
            ->assertSee($message('Gói hiện tại chưa có tính năng Dịch.'), false);
    });
    app(UpgradeInvitation::class)->set($was);
});

it('says so when the platform has no translation service', function (): void {
    config(['ai.providers.anthropic.key' => null]);
    caiIn(['en'], function (): void {
        $page = caiPage($this->editor)->assertSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-quota');
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en')['message'])->toBe(__('entries.ai.off'));
    });
});

it('only lets support staff look', function (): void {
    caiFake();
    $editor = $this->editor;
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($editor);
    app(SupportSession::class)->start($editor, $editor, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    caiIn(['en'], function (): void {
        $page = caiPage($this->editor)->assertSeeHtml('data-ai-quota')->assertSeeHtml('data-ai-translate');
        expect(caiCall($page, 'aiFill', caiItem($this->category->ulid), 'en'))->toMatchArray(['ok' => false, 'texts' => [], 'message' => __('categories.reason_support_session')]);
        TextTranslationAgent::assertNeverPrompted();
    });
});
