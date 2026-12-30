<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Catalog\ProductAiItem;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the product editor (board 09): the SAVED default-language
 * version translated by AI (laravel/ai, faked here — never a real call) into a DRAFT of an empty
 * language (product_translation_drafts), never the version visitors see and never an address; the
 * month's AI words charged exactly as the post editor's, once, when the draft is written. The editor
 * opens that language on its draft («Bản nháp»), «Lưu nháp» keeps it a draft and «Đăng» copies it into
 * the visible version (with its address while the product is published) and deletes it; a link taken
 * in that language stops it and keeps the draft. Every endpoint sits behind the gate of a save (the
 * catalog module, update on the stored product, the member's category limits). While the plan gives no
 * AI words the editor draws the board's lock. The AI is on only with the provider's key (phpunit.xml
 * forces it empty).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
});

function paitOn(): void
{
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
}

/** Every text sent comes back as "EN: <text>" (formatted text keeps its markup). */
function paitFake(): void
{
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => preg_match('/^\s*</', $text) === 1
            ? preg_replace('/>([^<>]+)</u', '>EN: $1<', $text)
            : 'EN: '.$text, json_decode($prompt, true)),
    ]);
}

/** @param  list<string>  $permissions */
function paitMember(array $permissions = ['catalog.view', 'catalog.manage'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'pait-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

function paitLanguages(string ...$codes): void
{
    foreach ($codes as $code) {
        SiteLocale::query()->updateOrCreate(['locale' => $code], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    }
    app(SiteLanguages::class)->forget();
}

/** A product of the current site whose Vietnamese version has every translatable field. */
function paitProduct(string $status = 'draft'): Product
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Dụng cụ', 'slug' => 'dung-cu-'.Str::lower(Str::random(6))]);
    $product = Product::query()->create(['status' => $status, 'price' => 1250000, 'stock' => 12, 'sku' => 'AV-'.Str::upper(Str::random(6))]);
    $product->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan hợp kim', 'slug' => 'mui-khoan-'.Str::lower(Str::random(6)),
        'summary' => 'Khoan thép nhanh', 'description' => '<p>Mũi khoan <strong>bền</strong></p>',
        'seo_title' => 'Mũi khoan giá tốt', 'seo_description' => 'Mua mũi khoan chính hãng']);
    $product->assignCategories([$category->id]);

    return $product->fresh() ?? $product;
}

/** @return list<string> the texts the Vietnamese version sends */
function paitSent(): array
{
    return ['Mũi khoan hợp kim', 'Khoan thép nhanh', 'Mũi khoan giá tốt', 'Mua mũi khoan chính hãng', '<p>Mũi khoan <strong>bền</strong></p>'];
}

function paitOpen(User $member, Product $product, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $product->ulid, 'locale' => $locale]);
}

function paitReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

/**
 * A JSON action that threw answers no result, only a status the browser reads as a failure: the code of
 * an HTTP refusal (abort 403/404), 500 for any other exception (the policy's AuthorizationException, a
 * product not found) — Livewire's SupportJson.
 */
function paitThrew(Testable $c): ?int
{
    return paitReturned($c) === null ? ($c->effects['returnsMeta'][0]['status'] ?? null) : null;
}

function paitVersion(Product $product, string $locale): ?ProductTranslation
{
    return ProductTranslation::query()->where('product_id', $product->id)->where('locale', $locale)->first();
}

function paitDraft(Product $product, string $locale): ?ProductTranslationDraft
{
    return ProductTranslationDraft::query()->where('product_id', $product->id)->where('locale', $locale)->first();
}

/** A draft of $locale as AI leaves one (inside the current site). */
function paitMakeDraft(Product $product, string $locale, string $slug = 'alloy-drill-bit'): ProductTranslationDraft
{
    return ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => $locale, 'name' => 'Alloy drill bit', 'slug' => $slug,
        'summary' => 'Fast steel drilling', 'description' => '<p>Durable bit</p>', 'seo_title' => 'Drill bit', 'seo_description' => 'Buy drill bits']);
}

function paitRoutes(Product $product, string $locale): int
{
    return SiteRoute::query()->where('product_id', $product->id)->where('locale', $locale)->count();
}

/** The AI words of the current site's customer (tenant 1), read in the test's own transaction. */
function paitUsed(): int
{
    return (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

it('writes the AI translation as a draft of the empty language, charging once, never the visible version or an address', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    $product = app(Tenancy::class)->enter(1, function () use ($member): Product {
        paitLanguages('en', 'ja');
        $product = paitProduct('published');

        $c = paitOpen($member, $product);
        expect($c->get('aiBar')['targets'])->toBe(['en', 'ja'])
            ->and($c->get('aiBar')['label'])->toBe('Dịch sang 2 ngôn ngữ')
            ->and($c->get('aiBar')['locked'])->toBeFalse()
            ->and($c->get('aiBar')['privacy'])->toEndWith('Bản dịch có thể sai — kiểm tra trước khi đăng.')
            ->and($c->get('aiBar')['tip'])->toBe(__('catalog.ai.tip', ['source' => 'Tiếng Việt']));

        $c = paitOpen($member, $product, 'en');
        expect($c->get('aiBar')['targets'])->toBe(['en'])
            ->and($c->html())->toContain('data-ai-translate');
        $c->call('aiTranslate', 'en');
        $result = paitReturned($c);
        expect($result['ok'])->toBeTrue()
            ->and($result['message'])->toStartWith('Đã dịch bản Tiếng Anh — dùng ')
            ->and($result['lines'][0])->toBe('Bản Tiếng Anh: dịch 5 đoạn chữ');

        $draft = paitDraft($product, 'en');
        expect($draft)->not->toBeNull()
            ->and($draft->name)->toBe('EN: Mũi khoan hợp kim')
            ->and($draft->summary)->toBe('EN: Khoan thép nhanh')
            ->and($draft->seo_title)->toBe('EN: Mũi khoan giá tốt')
            ->and($draft->seo_description)->toBe('EN: Mua mũi khoan chính hãng')
            ->and($draft->description)->toBe('<p>EN: Mũi khoan <strong>EN: bền</strong></p>')
            ->and($draft->slug)->toStartWith('en-mui-khoan-hop-kim')
            // nothing visitors could reach: no visible version, no address, though the product is published
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0);

        // one call; the words of the texts sent are charged once, as AiWordQuota counts them for every editor
        TextTranslationAgent::assertPromptedTimes(1);
        expect(paitUsed())->toBe(AiWordQuota::words(paitSent()))
            ->and(paitDraft($product, 'ja'))->toBeNull()
            ->and(paitVersion($product, 'vi')->name)->toBe('Mũi khoan hợp kim');

        // a language with a draft is not empty: asked again, nothing is called or charged
        $again = paitOpen($member, $product, 'en')->call('aiTranslate', 'en');
        expect(paitReturned($again)['ok'])->toBeFalse()
            ->and(paitReturned($again)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(paitUsed())->toBe(AiWordQuota::words(paitSent()));
        TextTranslationAgent::assertPromptedTimes(1);

        return $product;
    });

    // the language opens on its draft, marked «Bản nháp» and «AI vừa dịch — chưa kiểm» until a save there,
    // which keeps it a draft
    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        $c = paitOpen($member, $product, 'en');
        expect($c->get('langDraft'))->toBeTrue()
            ->and($c->get('name'))->toBe('EN: Mũi khoan hợp kim')
            ->and($c->get('liveUrl'))->toBeNull()
            ->and($c->viewData('publishCard')['status'])->toBe('draft')
            ->and($c->viewData('publishCard')['chip'])->toBe(__('catalog.ed.chip_draft'))
            ->and($c->viewData('publishCard')['seen'])->toBe(__('catalog.ed.seen_lang_draft', ['lang' => 'Tiếng Anh']))
            ->and($c->viewData('actions'))->toBe(['secondary' => __('catalog.ed.save_draft'), 'primary' => __('catalog.ed.publish'), 'primaryAction' => 'publishDraft', 'primaryIcon' => 'ri-global'])
            ->and(array_keys($c->get('aiMarks')))->toBe(['en'])
            ->and(collect($c->get('langBar'))->firstWhere('code', 'en')['kind'])->toBe('ai')
            ->and(collect($c->get('langBar'))->firstWhere('code', 'en')['live'])->toBeFalse();
        $c->set('name', 'Alloy drill bit')->call('save')->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_starts_with((string) $params['text'], 'Đã lưu nháp lúc'));

        expect(paitDraft($product, 'en')->name)->toBe('Alloy drill bit')
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0);
    });
    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        expect(paitOpen($member, $product, 'en')->get('aiMarks'))->toBe([]);
    });
});

it('translates every empty language in parts into drafts, each charged the same words, with no address', function (): void {
    paitOn();
    paitFake();
    // a part's slot is let go when its request commits: two parts in one test transaction need two
    config(['bs-ai.translate.platform' => 3]);
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en', 'ja');
        $product = paitProduct('published');

        $c = paitOpen($member, $product)->call('aiTranslatePlan', ['en', 'ja']);
        $plan = paitReturned($c);
        expect($plan['ok'])->toBeTrue()
            ->and($plan['codes'])->toBe(['en', 'ja'])
            ->and($plan['words'])->toBe(AiWordQuota::words(paitSent()))
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        foreach (['en', 'ja'] as $code) {
            $part = paitReturned(paitOpen($member, $product)->call('aiTranslatePart', $code));
            expect($part['ok'] ? 'ok' : $part['message'])->toBe('ok')->and($part['words'])->toBe(AiWordQuota::words(paitSent()));
        }

        expect(paitDraft($product, 'en')->name)->toBe('EN: Mũi khoan hợp kim')
            ->and(paitDraft($product, 'ja')->name)->toBe('EN: Mũi khoan hợp kim')
            ->and(paitUsed())->toBe(2 * AiWordQuota::words(paitSent()))
            ->and(ProductTranslation::query()->where('product_id', $product->id)->whereIn('locale', ['en', 'ja'])->count())->toBe(0)
            ->and(SiteRoute::query()->where('product_id', $product->id)->whereIn('locale', ['en', 'ja'])->count())->toBe(0);
        TextTranslationAgent::assertPromptedTimes(2);
    });
});

it('publishes a draft with «Đăng»: the visible version and its address on a published product, then no draft', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');
        paitMakeDraft($product, 'en');

        $c = paitOpen($member, $product, 'en')->set('summary', 'Fast steel drilling, checked')->call('publishDraft')->assertHasNoErrors();

        $en = paitVersion($product, 'en');
        $route = SiteRoute::query()->where('product_id', $product->id)->where('locale', 'en')->first();
        expect($en)->not->toBeNull()
            ->and($en->name)->toBe('Alloy drill bit')
            ->and($en->slug)->toBe('alloy-drill-bit')
            ->and($en->summary)->toBe('Fast steel drilling, checked')
            ->and($en->description)->toBe('<p>Durable bit</p>')
            ->and($en->seo_title)->toBe('Drill bit')
            ->and($route)->not->toBeNull()
            ->and($route->path)->toBe('/alloy-drill-bit')
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and($c->get('langDraft'))->toBeFalse()
            ->and($c->get('liveUrl'))->toEndWith('alloy-drill-bit')
            ->and($c->viewData('actions')['primaryAction'])->toBe('save');
        $c->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('catalog.ed.toast_lang_published', ['lang' => 'Tiếng Anh', 'url' => $c->get('liveUrl')]));
        // the source version is untouched
        expect(paitVersion($product, 'vi')->name)->toBe('Mũi khoan hợp kim');
    });
});

it('publishes a draft of a product still in draft without any address, and says visitors do not see it yet', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('draft');
        paitMakeDraft($product, 'en');

        $c = paitOpen($member, $product, 'en')->call('publishDraft')->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('catalog.ed.toast_lang_published_hidden', ['lang' => 'Tiếng Anh']));

        expect(paitVersion($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and($c->get('liveUrl'))->toBeNull()
            ->and(Product::query()->whereKey($product->id)->value('status'))->toBe('draft');
    });
});

it('never calls the product a draft when «Đăng» on a language finds it published elsewhere meanwhile', function (bool $public, Closure $toast): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $public, $toast): void {
        paitLanguages('en');
        SiteLocale::query()->where('locale', 'en')->update(['is_public' => $public]);
        app(SiteLanguages::class)->forget();
        $product = paitProduct('draft');
        paitMakeDraft($product, 'en');

        // the page opens on a draft product; another tab then publishes it
        $c = paitOpen($member, $product, 'en');
        Product::query()->whereKey($product->id)->update(['status' => 'published', 'published_at' => now()]);

        $c->call('publishDraft')->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $toast((string) ($params['text'] ?? ''), $c))
            ->assertNotDispatched('bs-toast', fn (string $name, array $params): bool => ($params['text'] ?? '') === __('catalog.ed.toast_lang_published_hidden', ['lang' => 'Tiếng Anh']));
        expect($c->get('status'))->toBe('published')
            ->and(paitVersion($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitDraft($product, 'en'))->toBeNull();
    });
})->with([
    'a language not open to visitors: only «saved»' => [false, fn (string $text): bool => str_starts_with($text, 'Đã lưu lúc')],
    'a language open to visitors: published, with its address' => [true, fn (string $text, $c): bool => $text === __('catalog.ed.toast_lang_published', ['lang' => 'Tiếng Anh', 'url' => $c->get('liveUrl')])],
]);

it('keeps the draft and says so on the link when «Đăng» finds the link taken in that language', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $other = paitProduct('published');
        $other->translations()->create(['locale' => 'en', 'name' => 'Other bit', 'slug' => 'alloy-drill-bit']);
        $product = paitProduct('published');
        paitMakeDraft($product, 'en');

        $c = paitOpen($member, $product, 'en')->call('publishDraft')->assertHasErrors(['slug']);
        expect($c->errors()->first('slug'))->toBe(__('catalog.slug_taken'))
            ->and($c->get('langDraft'))->toBeTrue()
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and(paitDraft($product, 'en')?->slug)->toBe('alloy-drill-bit')
            ->and(paitDraft($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitVersion($other, 'en')->name)->toBe('Other bit');

        // a free link and it goes through
        $c->set('slug', 'alloy-drill-bit-2')->call('publishDraft')->assertHasNoErrors();
        expect(paitVersion($product, 'en')?->slug)->toBe('alloy-drill-bit-2')->and(paitDraft($product, 'en'))->toBeNull();
    });
});

it('keeps the draft of a language the website turned off and refuses to publish it', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');
        paitMakeDraft($product, 'en');
        $c = paitOpen($member, $product, 'en');

        SiteLocale::query()->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
        app(SiteLanguages::class)->forget();

        $c->call('publishDraft')->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('catalog.ed.draft_lang_off', ['lang' => 'Tiếng Anh']) && $params['stay'] === true);
        expect(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and(paitDraft($product, 'en')?->name)->toBe('Alloy drill bit');
    });
});

it('never touches a version a member wrote: a filled language is refused before the AI is called', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en', 'ja');
        $product = paitProduct('published');
        // a version written by hand that fills only its Google title: not empty
        $product->translations()->create(['locale' => 'en', 'name' => '', 'slug' => '', 'seo_title' => 'Hand-written title']);

        expect(paitOpen($member, $product)->get('aiBar')['targets'])->toBe(['ja']);
        $c = paitOpen($member, $product, 'en')->call('aiTranslate', 'en');
        expect(paitReturned($c)['ok'])->toBeFalse()
            ->and(paitReturned($c)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']));
        $part = paitReturned(paitOpen($member, $product)->call('aiTranslatePart', 'en'));
        expect($part['ok'])->toBeFalse()
            ->and($part['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(paitVersion($product, 'en')->seo_title)->toBe('Hand-written title')
            ->and(paitVersion($product, 'en')->name)->toBe('')
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses past the month\'s AI words in plain words, calling nothing, writing nothing and charging nothing', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        aiWordsPlan(5);
        $product = paitProduct();

        $c = paitOpen($member, $product);
        expect($c->html())->toContain('Còn 5 từ AI');
        $c->call('aiTranslate', 'en');
        expect(paitReturned($c)['ok'])->toBeFalse()
            ->and(paitReturned($c)['message'])->toStartWith('Cần ')
            ->and(paitReturned($c)['message'])->toContain('chỉ còn 5 từ')
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        $part = paitReturned(paitOpen($member, $product)->call('aiTranslatePart', 'en'));
        expect($part['ok'])->toBeFalse()
            ->and($part['message'])->toContain('chỉ còn 5 từ')
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('tells who may not buy whom to ask when fewer words are left than the run needs', function (): void {
    paitOn();
    paitFake();
    $admin = paitMember(['catalog.view', 'catalog.manage', 'settings.manage']);
    $owner = paitMember(['catalog.view', 'catalog.manage', 'billing.manage']);

    app(Tenancy::class)->enter(1, function () use ($admin, $owner): void {
        paitLanguages('en');
        aiWordsPlan(5);
        $product = paitProduct();
        $refusal = fn (User $member): string => paitReturned(paitOpen($member, $product)->call('aiTranslatePlan', ['en']))['message'];

        // while the platform invites to no higher plan, everybody reads the same sentence
        $shared = $refusal($owner);
        expect($shared)->toStartWith('Cần ')->toContain('chỉ còn 5 từ')->not->toContain('mua thêm')
            ->and($refusal($admin))->toBe($shared);

        app(UpgradeInvitation::class)->set(true);
        expect($refusal($owner))->toBe($shared)
            ->and($refusal($admin))->toBe($shared.' Nhờ người quản lý thanh toán của website mua thêm từ AI.')
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('draws the board\'s lock while the plan gives no AI words, and refuses, calling and charging nothing', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();
    $owner = paitMember(['catalog.view', 'catalog.manage', 'billing.manage', 'settings.manage']);
    $payer = paitMember(['catalog.view', 'catalog.manage', 'billing.manage']);
    $admin = paitMember(['catalog.view', 'catalog.manage', 'settings.manage']);

    app(Tenancy::class)->enter(1, function () use ($member, $owner, $payer, $admin): void {
        paitLanguages('en');
        aiWordsPlan(0);
        $product = paitProduct();

        $c = paitOpen($member, $product);
        expect($c->get('aiBar')['locked'])->toBeTrue()
            ->and($c->get('aiBar')['quota'])->toBeNull();
        $html = $c->html();
        expect($html)->toContain('data-ai-locked')
            ->and($html)->toContain(__('catalog.ai.lock_aria'))
            ->and($html)->toContain(__('catalog.ai.lock_note'))
            // board 09 #spe-ai-lock above the bar
            ->and($html)->toContain('id="spe-ai-lock"')
            ->and($html)->toContain(e(__('catalog.ai.lock_banner')))
            ->and($html)->not->toContain('data-ai-translate')
            // «Xem gói nâng cấp» only for who handles the payments; anyone else reads whom to ask
            ->and($html)->not->toContain('data-ai-plan')
            ->and($html)->not->toContain('data-ai-lock-plan')
            ->and($html)->toContain('<span data-plan-lock-ask>Nhờ người quản lý thanh toán của website nâng gói.</span>')
            ->and($html)->toContain((string) Js::from('Gói hiện tại chưa có trợ lý AI — nhờ người quản lý thanh toán của website nâng gói.'));
        expect(paitOpen($admin, $product)->html())->toContain('data-plan-lock-ask', e(__('admin.plan_lock.ask')))
            ->not->toContain('data-ai-plan')->not->toContain('data-ai-lock-plan')->not->toContain('Xem gói nâng cấp');
        // pressed, the locked «Dịch» shows its message: the button's script is whole, the mark inside it
        expect(paitOpen($member, $product)->html())->toContain('icon: '.Js::from(Blade::render('<x-bs-admin::icon name="ri-lock-2" class="size-4" />')))
            ->not->toContain('Blade::render');
        $ownerHtml = paitOpen($owner, $product)->html();
        expect($ownerHtml)->toContain('data-ai-plan')->toContain('data-ai-lock-plan')->not->toContain('data-plan-lock-ask')
            ->toContain((string) Js::from('Gói hiện tại chưa có trợ lý AI — bấm "Xem gói nâng cấp" ở ngay cạnh.'))
            // the band's button and the line under «Dịch», both to the plans
            ->toMatch('~<a href="[^"]+/admin/settings/plan-usage#pu-plans"[^>]*data-ai-lock-plan~')
            ->toMatch('~<a [^>]*href="[^"]+/admin/settings/plan-usage#pu-plans"[^>]*data-ai-plan>Xem gói nâng cấp</a>~');
        // the plans' screen is closed to them: both lead to the support mailbox, and every word says so
        config(['support.mailbox' => 'hotro@example.test']);
        $payerHtml = paitOpen($payer, $product)->html();
        expect($payerHtml)->toContain('data-ai-plan')->toContain('data-ai-lock-plan')
            ->toContain((string) Js::from('Gói hiện tại chưa có trợ lý AI — bấm "Liên hệ hỗ trợ" ở ngay cạnh.'))
            ->not->toContain('Xem gói nâng cấp')->not->toContain('#pu-plans')
            ->toMatch('~<a href="mailto:hotro@example\.test"[^>]*data-ai-lock-plan~')
            ->toMatch('~<a [^>]*href="mailto:hotro@example\.test"[^>]*data-ai-plan>Liên hệ hỗ trợ</a>~');
        // no way to reach the support desk: no button is drawn, and the message points at none
        config(['support.mailbox' => '', 'mail.from.address' => '']);
        foreach ([$owner, $payer] as $who) {
            expect(paitOpen($who, $product)->html())->toContain('data-ai-locked', (string) Js::from(__('catalog.ai.locked')))
                ->not->toContain('data-ai-plan')->not->toContain('data-ai-lock-plan')->not->toContain('data-plan-lock-ask')
                ->not->toContain(trim((string) Js::from('ở ngay cạnh'), "'"));
        }

        $c->call('aiTranslate', 'en');
        expect(paitReturned($c)['ok'])->toBeFalse()
            ->and(paitReturned($c)['message'])->toBe(__('catalog.ai.locked'));
        expect(paitReturned(paitOpen($member, $product)->call('aiTranslatePlan', ['en']))['message'])->toBe(__('catalog.ai.locked'))
            ->and(paitReturned(paitOpen($member, $product)->call('aiTranslatePart', 'en'))['message'])->toBe(__('catalog.ai.locked'))
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a member who may only read the product, and draws no button for them', function (): void {
    paitOn();
    paitFake();
    $reader = paitMember(['catalog.view']);

    app(Tenancy::class)->enter(1, function () use ($reader): void {
        paitLanguages('en', 'ja');
        $product = paitProduct();
        // a real draft, in a language the website uses, that «Đăng» could publish
        paitMakeDraft($product, 'ja');

        $c = paitOpen($reader, $product);
        expect($c->get('aiBar'))->toBe([]);
        $c->call('aiTranslate', 'en')->assertForbidden();
        // the JSON actions: the policy's refusal (an AuthorizationException) answered as a failed status, never a result
        expect(paitThrew(paitOpen($reader, $product)->call('aiTranslatePart', 'en')))->toBe(500)
            ->and(paitThrew(paitOpen($reader, $product)->call('aiTranslatePlan', ['en'])))->toBe(500);
        $ja = paitOpen($reader, $product, 'ja');
        expect($ja->get('langDraft'))->toBeTrue()->and($ja->viewData('actions')['primary'])->toBeNull();
        $ja->set('name', 'Changed by a reader')->call('publishDraft')->assertForbidden();
        paitOpen($reader, $product, 'ja')->set('name', 'Changed by a reader')->call('save')->assertForbidden();
        expect(paitDraft($product, 'ja')?->name)->toBe('Alloy drill bit')
            ->and(paitVersion($product, 'ja'))->toBeNull()
            ->and(paitRoutes($product, 'ja'))->toBe(0)
            ->and(paitDraft($product, 'en'))->toBeNull()->and(paitVersion($product, 'en'))->toBeNull()->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a member whose category limits the product left after the form opened', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    $product = app(Tenancy::class)->enter(1, function (): Product {
        paitLanguages('en', 'ja');
        $product = paitProduct();
        paitMakeDraft($product, 'en');

        return $product;
    });
    $category = (int) DB::connection('pgsql_admin')->table('product_taxonomies')->where('product_id', $product->id)->where('position', 0)->value('taxonomy_id');
    DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $member->id, 'taxonomy_id' => $category]);
    app(TeamContext::class)->forget();

    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        app(CategoryScopes::class)->forget();
        [$a, $b, $d, $e] = [paitOpen($member, $product)->assertOk(), paitOpen($member, $product)->assertOk(),
            paitOpen($member, $product, 'en')->assertOk(), paitOpen($member, $product, 'en')->assertOk()];
        expect($d->get('langDraft'))->toBeTrue();

        // another member moves the product under a category outside the limits
        $elsewhere = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 1]);
        $elsewhere->translations()->create(['locale' => 'vi', 'name' => 'Khác', 'slug' => 'khac-'.Str::lower(Str::random(6))]);
        $product->assignCategories([$elsewhere->id]);
        app(CategoryScopes::class)->forget();

        $a->call('aiTranslate', 'ja')->assertForbidden();
        expect(paitThrew($b->call('aiTranslatePart', 'ja')))->toBe(500);
        $d->call('publishDraft')->assertForbidden();
        $e->call('save')->assertForbidden();
        expect(paitVersion($product, 'en'))->toBeNull()
            ->and(paitDraft($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitDraft($product, 'ja'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses every write once the website no longer has the catalog', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en', 'ja');
        $product = paitProduct();
        paitMakeDraft($product, 'en');
        [$a, $b, $c, $draft] = [paitOpen($member, $product)->assertOk(), paitOpen($member, $product)->assertOk(),
            paitOpen($member, $product)->assertOk(), paitOpen($member, $product, 'en')->assertOk()];

        DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->update(['enabled' => false]);
        app()->forgetInstance(Entitlement::class);

        $a->call('aiTranslate', 'ja')->assertForbidden();
        expect(paitThrew($b->call('aiTranslatePart', 'ja')))->toBe(403)
            ->and(paitThrew($c->call('aiTranslatePlan', ['ja'])))->toBe(403);
        $draft->call('publishDraft')->assertForbidden();
        expect(paitVersion($product, 'en'))->toBeNull()
            ->and(paitDraft($product, 'en'))->not->toBeNull()
            ->and(paitDraft($product, 'ja'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('never reaches another website\'s product', function (): void {
    paitOn();
    paitFake();
    enableCatalog(2);
    $member = paitMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($member, 'pait-b', ['catalog.view', 'catalog.manage']));
    $member = $member->fresh() ?? $member;

    $product = app(Tenancy::class)->enter(1, function (): Product {
        paitLanguages('en', 'ja');
        $product = paitProduct();
        paitMakeDraft($product, 'ja');

        return $product;
    });
    [$c, $d, $e] = app(Tenancy::class)->enter(1, fn (): array => [paitOpen($member, $product), paitOpen($member, $product), paitOpen($member, $product, 'ja')]);

    // the same form sent while the member works in the other website: its product is not there
    app(Tenancy::class)->enter(2, function () use ($c, $d, $e): void {
        paitLanguages('en');
        app(TeamContext::class)->forget();
        $c->call('aiTranslate', 'en')->assertNotFound();
        // the JSON action: the product not found (ModelNotFoundException) answered as a failed status
        expect(paitThrew($d->call('aiTranslatePart', 'en')))->toBe(500);
        $e->call('publishDraft')->assertNotFound();
    });

    app(Tenancy::class)->enter(1, function () use ($product): void {
        expect(paitDraft($product, 'en'))->toBeNull()->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitDraft($product, 'ja')?->name)->toBe('Alloy drill bit')->and(paitVersion($product, 'ja'))->toBeNull()
            ->and(paitUsed())->toBe(0);
    });
    TextTranslationAgent::assertNeverPrompted();
});

it('keeps each website\'s drafts to itself in the database, for the app\'s role too', function (): void {
    $product = app(Tenancy::class)->enter(1, function (): Product {
        $product = paitProduct();
        paitMakeDraft($product, 'en');

        return $product;
    });

    // the app's role cannot step around row security
    $role = DB::selectOne('select rolsuper::int as super, rolbypassrls::int as bypass from pg_roles where rolname = current_user');
    expect((int) $role->super)->toBe(0)->and((int) $role->bypass)->toBe(0);

    // outside any website nothing shows (fail closed), even to a raw query
    expect(DB::table('product_translation_drafts')->count())->toBe(0);

    app(Tenancy::class)->enter(2, function () use ($product): void {
        expect(DB::table('product_translation_drafts')->count())->toBe(0)
            ->and(ProductTranslationDraft::query()->count())->toBe(0);
        // nor can website 2 write a row of website 1
        expect(fn () => DB::transaction(fn () => DB::table('product_translation_drafts')->insert(['site_id' => 1, 'product_id' => $product->id, 'locale' => 'ja', 'name' => 'x'])))
            ->toThrow(QueryException::class, 'row-level security');
    });

    app(Tenancy::class)->enter(1, function () use ($product): void {
        expect(DB::table('product_translation_drafts')->count())->toBe(1)
            ->and(paitDraft($product, 'ja'))->toBeNull();
    });
});

it('refuses while the form holds unsaved changes: AI translates the saved version', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct();

        $c = paitOpen($member, $product)->set('name', 'Chưa lưu')->call('aiTranslatePlan', ['en']);
        expect(paitReturned($c)['message'])->toBe(__('entries.ai.err_unsaved'))
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

/** The refusal a save meets when the language's draft changed in another tab. */
function paitStaleToast(string $lang = 'Tiếng Anh'): Closure
{
    return fn (string $name, array $params): bool => $params['text'] === __('catalog.ed.lang_changed', ['lang' => $lang]);
}

it('refuses every save of a tab that opened the language empty once AI wrote its draft, writing nothing', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('draft');

        // tab A opens English while it is empty; the source tab then translates it
        $tabA = paitOpen($member, $product, 'en');
        expect($tabA->get('langDraft'))->toBeFalse()
            ->and(paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'))['ok'])->toBeTrue();

        // the draft saving itself is refused, said once; then it stops trying
        $tabA->set('name', 'My own name')->call('autosave')->assertDispatched('bs-toast', paitStaleToast());
        expect($tabA->get('langStale'))->toBeTrue();
        $tabA->set('name', 'My own name, longer')->call('autosave')->assertNotDispatched('bs-toast');

        // the button asks again and is refused again, the typed text kept on the page
        $tabA->set('slug', 'my-own-name')->call('save')->assertHasNoErrors()->assertDispatched('bs-toast', paitStaleToast());
        expect($tabA->get('name'))->toBe('My own name, longer')
            // nothing written: no visible version beside the draft, no address, the draft as AI left it
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and(paitDraft($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim');

        // opened again, the language shows the draft, and it publishes as usual
        $fresh = paitOpen($member, $product, 'en');
        expect($fresh->get('langDraft'))->toBeTrue()->and($fresh->get('langStale'))->toBeFalse();
        $fresh->call('publishDraft')->assertHasNoErrors();
        expect(paitVersion($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim')
            ->and(paitDraft($product, 'en'))->toBeNull();
    });
});

it('refuses «Lưu nháp» from a second tab on a draft the first tab published, bringing no draft back', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');
        paitMakeDraft($product, 'en');

        $tabA = paitOpen($member, $product, 'en');
        $tabB = paitOpen($member, $product, 'en');
        $tabB->set('summary', 'Checked in tab B')->call('publishDraft')->assertHasNoErrors();

        $tabA->set('name', 'Written in tab A')->call('save')->assertHasNoErrors()->assertDispatched('bs-toast', paitStaleToast());

        expect(paitDraft($product, 'en'))->toBeNull()
            ->and(paitVersion($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitVersion($product, 'en')?->summary)->toBe('Checked in tab B')
            ->and(paitRoutes($product, 'en'))->toBe(1);
        // opened again, the language is the published version
        expect(paitOpen($member, $product, 'en')->get('langDraft'))->toBeFalse();
    });
});

it('refuses «Đăng» from a second tab on a draft the first tab published, never writing over it', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');
        paitMakeDraft($product, 'en');

        $tabA = paitOpen($member, $product, 'en');
        $tabB = paitOpen($member, $product, 'en');
        $tabB->set('summary', 'Checked in tab B')->call('publishDraft')->assertHasNoErrors();

        $tabA->set('name', 'Written in tab A')->set('slug', 'written-in-tab-a')->call('publishDraft')->assertHasNoErrors()
            ->assertDispatched('bs-toast', paitStaleToast());

        $route = SiteRoute::query()->where('product_id', $product->id)->where('locale', 'en')->first();
        expect(paitVersion($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitVersion($product, 'en')?->slug)->toBe('alloy-drill-bit')
            ->and(paitVersion($product, 'en')?->summary)->toBe('Checked in tab B')
            ->and($route?->path)->toBe('/alloy-drill-bit')
            ->and(paitRoutes($product, 'en'))->toBe(1)
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and($tabA->get('langDraft'))->toBeTrue();
    });
});

it('saves a language\'s draft by itself into the draft, never the visible version or an address', function (): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('draft');
        paitMakeDraft($product, 'en');

        $c = paitOpen($member, $product, 'en')->set('name', 'Alloy drill bit, checked')->set('summary', "Fast steel drilling\nFor every lathe")
            ->call('autosave')->assertHasNoErrors()->assertNotDispatched('bs-toast');

        expect(paitDraft($product, 'en')?->name)->toBe('Alloy drill bit, checked')
            ->and(paitDraft($product, 'en')?->summary)->toBe("Fast steel drilling\nFor every lathe")
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and($c->get('savedKind'))->toBe('auto')
            ->and($c->get('langDraft'))->toBeTrue();
    });
});

it('keeps the draft and says so on the link when «Đăng» finds a category holding its address', function (bool $late): void {
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $late): void {
        paitLanguages('en');
        $product = paitProduct('published');
        paitMakeDraft($product, 'en');
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 1]);
        $category->translations()->create(['locale' => 'en', 'name' => 'Drill bits', 'slug' => 'drill-bits-'.Str::lower(Str::random(6))]);
        $take = fn () => SiteRoute::query()->create(['locale' => 'en', 'path' => '/alloy-drill-bit', 'taxonomy_id' => $category->id]);
        if ($late) {
            // the address looks free when it is checked; another request takes it before the route is written
            $armed = true;
            DB::beforeExecuting(function (string $query) use (&$armed, $take): void {
                if ($armed && str_starts_with($query, 'insert into "product_translations"')) {
                    $armed = false;
                    $take();
                }
            });
        } else {
            $take();
        }

        $c = paitOpen($member, $product, 'en')->call('publishDraft')->assertHasErrors(['slug']);
        expect($c->errors()->first('slug'))->toBe($late ? __('catalog.slug_conflict') : __('catalog.slug_owner_category', ['slug' => 'alloy-drill-bit', 'name' => 'Drill bits']))
            ->and($c->get('langDraft'))->toBeTrue()
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and(paitDraft($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitDraft($product, 'en')?->slug)->toBe('alloy-drill-bit');
    });
})->with(['when it is checked' => false, 'at the last moment' => true]);

it('keeps the line breaks of a product\'s short description in the AI draft', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct();
        ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'vi')->update(['summary' => "Khoan thép nhanh\nDùng cho mọi máy tiện"]);

        expect(paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'))['ok'])->toBeTrue()
            ->and(paitDraft($product, 'en')?->summary)->toBe("EN: Khoan thép nhanh\nDùng cho mọi máy tiện")
            // the one-line fields stay on one line
            ->and(paitDraft($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim');
    });
});

it('writes no draft and charges nothing for a product when the AI fails', function (): void {
    paitOn();
    TextTranslationAgent::fake(fn (): array => throw new RuntimeException('provider down'));
    config(['bs-ai.translate.timeout' => 1, 'bs-ai.translate.budget' => 5]);
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');

        $c = paitOpen($member, $product)->call('aiTranslate', 'en');
        expect(paitReturned($c)['ok'])->toBeFalse()
            ->and(paitReturned($c)['message'])->toBe(__('entries.ai.err_failed'))
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitRoutes($product, 'en'))->toBe(0)
            ->and(paitUsed())->toBe(0);
        // tried once more within the time budget, then given up
        TextTranslationAgent::assertPromptedTimes(2);
    });
});

it('charges nothing for a description the AI answered with nothing left once cleaned up, as if it never came back', function (): void {
    paitOn();
    // the short fields come back translated; the description comes back as an empty paragraph
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => str_starts_with($text, '<') ? '<p>&nbsp;</p>' : 'EN: '.$text, json_decode($prompt, true)),
    ]);
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct();

        $result = paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'));
        $fields = AiWordQuota::words(array_slice(paitSent(), 0, 4));
        expect($result['ok'])->toBeTrue()
            ->and($result['words'])->toBe($fields)
            ->and($result['lines'])->toBe(['Bản Tiếng Anh: dịch 4 đoạn chữ', __('entries.ai.r_left', ['count' => 1, 'lang' => 'Tiếng Việt'])])
            // only the four short fields are paid for, never the description
            ->and(paitUsed())->toBe($fields)
            ->and($fields)->toBeLessThan(AiWordQuota::words(paitSent()))
            // the description stays as the source has it, in Vietnamese, like any text that did not come back
            ->and(paitDraft($product, 'en')?->description)->toBe('<p>Mũi khoan <strong>bền</strong></p>')
            ->and(paitDraft($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim');
    });
});

it('charges nothing for a description the AI answered with an invisible character only', function (): void {
    paitOn();
    // the short fields come back translated; the description comes back as a zero-width space in a paragraph
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => str_starts_with($text, '<') ? '<p>&#8203;</p>' : 'EN: '.$text, json_decode($prompt, true)),
    ]);
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct();

        $result = paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'));
        $fields = AiWordQuota::words(array_slice(paitSent(), 0, 4));
        expect($result['ok'])->toBeTrue()
            ->and($result['words'])->toBe($fields)
            ->and($result['lines'])->toBe(['Bản Tiếng Anh: dịch 4 đoạn chữ', __('entries.ai.r_left', ['count' => 1, 'lang' => 'Tiếng Việt'])])
            // only the four short fields are paid for, never the description
            ->and(paitUsed())->toBe($fields)
            ->and($fields)->toBeLessThan(AiWordQuota::words(paitSent()))
            // the description stays as the source has it, in Vietnamese, like any text that did not come back
            ->and(paitDraft($product, 'en')?->description)->toBe('<p>Mũi khoan <strong>bền</strong></p>')
            ->and(paitDraft($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim');
    });
});

it('charges nothing for a short field the AI answered with invisible spaces only', function (): void {
    paitOn();
    // the name comes back as a no-break space and a zero-width space: nothing a person can see
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => $text === 'Mũi khoan hợp kim' ? "\u{00A0}\u{200B}" : 'EN: '.$text, json_decode($prompt, true)),
    ]);
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct();

        $result = paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'));
        $paid = AiWordQuota::words(array_values(array_filter(paitSent(), fn (string $text): bool => $text !== 'Mũi khoan hợp kim')));
        expect($result['ok'])->toBeTrue()
            ->and(paitUsed())->toBe($paid)
            ->and($paid)->toBeLessThan(AiWordQuota::words(paitSent()))
            // the name keeps the source wording instead of an invisible one
            ->and(paitDraft($product, 'en')?->name)->toBe('Mũi khoan hợp kim');
    });
});

it('writes no draft and charges nothing when every answer has nothing left once cleaned up', function (): void {
    paitOn();
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => str_starts_with($text, '<') ? '<p>&nbsp;</p>' : ' ', json_decode($prompt, true)),
    ]);
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct();

        $result = paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'));
        expect($result['ok'])->toBeFalse()
            ->and($result['message'])->toBe(__('entries.ai.err_failed'))
            ->and(paitDraft($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
    });
});

it('never charges a product twice: a second tab is refused as busy before it pays, a second click as already done', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');

        // another tab is translating this product into English
        $running = Cache::lock('ai-translate:job:1:product:'.$product->id.':en', 60);
        expect($running->get())->toBeTrue();
        try {
            expect(paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'))['message'])->toBe(__('entries.ai.err_busy'))
                ->and(paitReturned(paitOpen($member, $product)->call('aiTranslatePart', 'en'))['message'])->toBe(__('entries.ai.err_busy'));
            TextTranslationAgent::assertNeverPrompted();
            expect(paitUsed())->toBe(0)->and(paitDraft($product, 'en'))->toBeNull();
        } finally {
            $running->release();
        }

        // the same button pressed twice: the second finds the draft the first wrote and pays nothing
        $c = paitOpen($member, $product);
        expect(paitReturned($c->call('aiTranslate', 'en'))['ok'])->toBeTrue();
        $again = $c->call('aiTranslate', 'en');
        expect(paitReturned($again)['ok'])->toBeFalse()
            ->and(paitReturned($again)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(paitUsed())->toBe(AiWordQuota::words(paitSent()))
            ->and(ProductTranslationDraft::query()->where('product_id', $product->id)->count())->toBe(1);
        TextTranslationAgent::assertPromptedTimes(1);
    });
});

it('asks first when a tab that opened a language empty saves after another tab published its AI draft', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        paitLanguages('en');
        $product = paitProduct('published');

        // tab A opens English while it is empty; AI writes its draft; tab B publishes the draft with «Đăng»
        $tabA = paitOpen($member, $product, 'en');
        expect($tabA->get('langDraft'))->toBeFalse()
            ->and(paitReturned(paitOpen($member, $product)->call('aiTranslate', 'en'))['ok'])->toBeTrue();
        paitOpen($member, $product, 'en')->call('publishDraft')->assertHasNoErrors();
        expect(paitVersion($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim')
            ->and(paitDraft($product, 'en'))->toBeNull();

        // tab A then saves: it opened with no draft and finds none, but a version it never read is stored now,
        // so nothing is written until the member chooses; «Giữ bản của tôi» then replaces what tab B published
        $tabA->set('name', 'Written in tab A')->set('slug', 'written-in-tab-a')->call('save')->assertHasNoErrors()
            ->assertNotDispatched('bs-toast', paitStaleToast());
        expect($tabA->get('stale'))->not->toBeNull()
            ->and(paitVersion($product, 'en')?->name)->toBe('EN: Mũi khoan hợp kim');
        $tabA->call('keepMine')->assertHasNoErrors()->assertSet('stale', null);
        expect(paitVersion($product, 'en')?->name)->toBe('Written in tab A')
            ->and(paitVersion($product, 'en')?->slug)->toBe('written-in-tab-a')
            ->and(SiteRoute::query()->where('product_id', $product->id)->where('locale', 'en')->value('path'))->toBe('/written-in-tab-a')
            ->and(paitDraft($product, 'en'))->toBeNull();
    });
});

it('keeps a draft of a language that became the default untouched, reading that language from its visible version, and never hides a visible version behind a draft', function (): void {
    $member = paitMember();

    $product = app(Tenancy::class)->enter(1, function () use ($member): Product {
        paitLanguages('en');
        $product = paitProduct('published');
        // a visible English version written by another road (two of the six fields), then an AI draft of it
        ProductTranslation::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Visible drill bit', 'slug' => 'visible-drill-bit']);
        paitMakeDraft($product, 'en');

        // the language opens on its draft, and the bar still says visitors see a version of it
        $c = paitOpen($member, $product, 'en');
        $bar = collect($c->get('langBar'))->firstWhere('code', 'en');
        expect($c->get('langDraft'))->toBeTrue()
            ->and($c->get('name'))->toBe('Alloy drill bit')
            ->and($bar['live'])->toBeTrue()
            ->and($bar['done'])->toBe(6);

        // English becomes the website's default: it opens on its visible version, and the bar reads that
        app(ChangeDefaultSiteLocale::class)->handle('en');

        return $product;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        $c = paitOpen($member, $product, 'en');
        $bar = collect($c->get('langBar'))->firstWhere('code', 'en');
        expect($c->get('langDraft'))->toBeFalse()
            ->and($c->get('name'))->toBe('Visible drill bit')
            ->and($bar['source'])->toBeTrue()
            ->and($bar['live'])->toBeTrue()
            ->and($bar['done'])->toBe(2);
        // a save there writes the visible version and leaves the draft exactly as it was
        $c->set('name', 'Visible drill bit, edited')->call('save')->assertHasNoErrors();
        expect(paitVersion($product, 'en')?->name)->toBe('Visible drill bit, edited')
            ->and(paitDraft($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitDraft($product, 'en')?->description)->toBe('<p>Durable bit</p>');

        app(ChangeDefaultSiteLocale::class)->handle('vi');
    });

    // no longer the default: the draft opens again, beside the visible version visitors still see, and
    // only «Đăng» replaces that version
    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        $c = paitOpen($member, $product, 'en');
        expect($c->get('langDraft'))->toBeTrue()
            ->and($c->get('name'))->toBe('Alloy drill bit')
            ->and(collect($c->get('langBar'))->firstWhere('code', 'en')['live'])->toBeTrue()
            ->and(paitVersion($product, 'en')?->name)->toBe('Visible drill bit, edited');
        $c->call('publishDraft')->assertHasNoErrors();
        expect(paitVersion($product, 'en')?->name)->toBe('Alloy drill bit')
            ->and(paitDraft($product, 'en'))->toBeNull();
    });
});

it('gives the AI the product\'s categories named in the target language as fixed terms, in the same number of queries whatever their number', function (): void {
    $measure = function (int $extra): array {
        $product = paitProduct();
        $ids = [$product->primaryCategory()?->id];
        for ($i = 1; $i <= $extra; $i++) {
            $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
            $category->translations()->create(['locale' => 'vi', 'name' => "Mũi khoan {$i}", 'slug' => "mui-{$i}-".Str::lower(Str::random(6))]);
            $category->translations()->create(['locale' => 'en', 'name' => "Drill bits {$i}", 'slug' => "drill-{$i}-".Str::lower(Str::random(6))]);
            $ids[] = $category->id;
        }
        $product->assignCategories($ids);
        $item = new ProductAiItem($product->fresh() ?? $product);
        $item->context('vi', 'en', ['name' => 'Mũi khoan hợp kim'], ['Mũi khoan hợp kim']);   // the site's languages, read once per request
        $context = null;
        $queries = countQueries(function () use ($item, &$context): void {
            $context = $item->context('vi', 'en', ['name' => 'Mũi khoan hợp kim'], ['Mũi khoan hợp kim']);
        });

        return [$queries, $context];
    };

    [[$one, $first], [$many, $second]] = app(Tenancy::class)->enter(1, function () use ($measure): array {
        paitLanguages('en');

        return [$measure(1), $measure(6)];
    });

    // the main category «Dụng cụ» has no English name: it is no fixed term
    expect($first->terms)->toBe([['Mũi khoan 1', 'Drill bits 1']])
        ->and($second->terms)->toHaveCount(6)
        ->and($second->terms[0])->toBe(['Mũi khoan 1', 'Drill bits 1'])
        // two queries for the website (one per language) and two for the fixed terms (the product's
        // categories, then the website's names the texts hold)
        ->and($one)->toBe(4)->and($many)->toBe($one);
});

it('gives the AI another product\'s name the texts hold as a fixed term, never the product\'s own old name', function (): void {
    $terms = app(Tenancy::class)->enter(1, function (): array {
        paitLanguages('en');
        $product = paitProduct('published');
        $product->translations()->create(['locale' => 'en', 'name' => 'Old drill bit name', 'slug' => 'old-'.Str::lower(Str::random(6))]);
        $other = Product::query()->create(['status' => 'published', 'price' => 900000, 'stock' => 3, 'sku' => 'AV-'.Str::upper(Str::random(6))]);
        $other->translations()->create(['locale' => 'vi', 'name' => 'Thép gió', 'slug' => 'thep-gio-'.Str::lower(Str::random(6))]);
        $other->translations()->create(['locale' => 'en', 'name' => 'High-speed steel', 'slug' => 'hss-'.Str::lower(Str::random(6))]);
        $texts = ['Mũi khoan hợp kim', '<p>Mũi khoan hợp kim làm từ <strong>thép gió</strong></p>'];

        return (new ProductAiItem($product->fresh() ?? $product))->context('vi', 'en', ['name' => $texts[0]], $texts)->terms;
    });

    expect($terms)->toBe([['Thép gió', 'High-speed steel']]);
});
