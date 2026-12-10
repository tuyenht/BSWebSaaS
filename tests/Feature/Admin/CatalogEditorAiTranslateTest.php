<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the product editor (board 09): the SAVED default-language
 * version translated by AI (laravel/ai, faked here — never a real call) into an EMPTY version, the
 * month's AI words charged exactly as the post editor's, behind the same gate as a save (the catalog
 * module, update on the stored product). While the plan gives no AI words the bar draws the board's
 * «Dịch — đang khóa». The AI is on only with the provider's key (phpunit.xml forces it empty).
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

/** A JSON action that threw answers no result, only a status the browser reads as a failure. */
function paitThrew(Testable $c): ?int
{
    return paitReturned($c) === null ? ($c->effects['returnsMeta'][0]['status'] ?? null) : null;
}

function paitVersion(Product $product, string $locale): ?ProductTranslation
{
    return ProductTranslation::query()->where('product_id', $product->id)->where('locale', $locale)->first();
}

/** The AI words of the current site's customer (tenant 1), read in the test's own transaction. */
function paitUsed(): int
{
    return (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

it('translates the saved source into one empty version, charging the words sent as the post editor does', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();

    $product = app(Tenancy::class)->enter(1, function () use ($member): Product {
        paitLanguages('en', 'ja');
        $product = paitProduct();

        $c = paitOpen($member, $product);
        expect($c->get('aiBar')['targets'])->toBe(['en', 'ja'])
            ->and($c->get('aiBar')['label'])->toBe('Dịch sang 2 ngôn ngữ')
            ->and($c->get('aiBar')['locked'])->toBeFalse();

        $c = paitOpen($member, $product, 'en');
        expect($c->get('aiBar')['targets'])->toBe(['en'])
            ->and($c->html())->toContain('data-ai-translate');
        $c->call('aiTranslate', 'en');
        $result = paitReturned($c);
        expect($result['ok'])->toBeTrue()
            ->and($result['message'])->toStartWith('Đã dịch bản Tiếng Anh — dùng ')
            ->and($result['lines'][0])->toBe('Bản Tiếng Anh: dịch 5 đoạn chữ');

        $en = paitVersion($product, 'en');
        expect($en)->not->toBeNull()
            ->and($en->name)->toBe('EN: Mũi khoan hợp kim')
            ->and($en->summary)->toBe('EN: Khoan thép nhanh')
            ->and($en->seo_title)->toBe('EN: Mũi khoan giá tốt')
            ->and($en->seo_description)->toBe('EN: Mua mũi khoan chính hãng')
            ->and($en->description)->toBe('<p>EN: Mũi khoan <strong>EN: bền</strong></p>')
            ->and($en->slug)->toStartWith('en-mui-khoan-hop-kim');

        // one call; the words of the texts sent are charged, as AiWordQuota counts them for every editor
        TextTranslationAgent::assertPromptedTimes(1);
        expect(paitUsed())->toBe(AiWordQuota::words(paitSent()))
            ->and(paitVersion($product, 'ja'))->toBeNull()
            ->and(paitVersion($product, 'vi')->name)->toBe('Mũi khoan hợp kim');

        return $product;
    });

    // marked «AI vừa dịch — chưa kiểm» (written once the request's transaction commits) until a save there
    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        $c = paitOpen($member, $product, 'en');
        expect(array_keys($c->get('aiMarks')))->toBe(['en'])
            ->and(collect($c->get('langBar'))->firstWhere('code', 'en')['kind'])->toBe('ai');
        $c->set('name', 'Alloy drill bit')->call('save')->assertHasNoErrors();
    });
    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        expect(paitOpen($member, $product, 'en')->get('aiMarks'))->toBe([]);
    });
});

it('translates every empty language in parts, each charged the same words, and gives a published product its address', function (): void {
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

        expect(paitVersion($product, 'en')->name)->toBe('EN: Mũi khoan hợp kim')
            ->and(paitVersion($product, 'ja')->name)->toBe('EN: Mũi khoan hợp kim')
            ->and(paitUsed())->toBe(2 * AiWordQuota::words(paitSent()))
            ->and(SiteRoute::query()->where('product_id', $product->id)->whereIn('locale', ['en', 'ja'])->count())->toBe(2);
        TextTranslationAgent::assertPromptedTimes(2);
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
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        expect(paitReturned(paitOpen($member, $product)->call('aiTranslatePart', 'en'))['ok'])->toBeFalse()
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('draws «Dịch — đang khóa» while the plan gives no AI words, and refuses, calling and charging nothing', function (): void {
    paitOn();
    paitFake();
    $member = paitMember();
    $owner = paitMember(['catalog.view', 'catalog.manage', 'settings.manage']);

    app(Tenancy::class)->enter(1, function () use ($member, $owner): void {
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
            ->and($html)->not->toContain('data-ai-translate')
            // «Xem gói nâng cấp» only for who manages the website
            ->and($html)->not->toContain('data-ai-plan');
        expect(paitOpen($owner, $product)->html())->toContain('data-ai-plan');

        $c->call('aiTranslate', 'en');
        expect(paitReturned($c)['ok'])->toBeFalse()
            ->and(paitReturned($c)['message'])->toBe(__('catalog.ai.locked'));
        expect(paitReturned(paitOpen($member, $product)->call('aiTranslatePlan', ['en']))['message'])->toBe(__('catalog.ai.locked'))
            ->and(paitReturned(paitOpen($member, $product)->call('aiTranslatePart', 'en'))['ok'])->toBeFalse()
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a member who may only read the product, and draws no button for them', function (): void {
    paitOn();
    paitFake();
    $reader = paitMember(['catalog.view']);

    app(Tenancy::class)->enter(1, function () use ($reader): void {
        paitLanguages('en');
        $product = paitProduct();

        $c = paitOpen($reader, $product);
        expect($c->get('aiBar'))->toBe([]);
        $c->call('aiTranslate', 'en')->assertForbidden();
        // a JSON action answers the refusal as a failed status, never a result
        expect(paitThrew(paitOpen($reader, $product)->call('aiTranslatePart', 'en')))->not->toBeNull()
            ->and(paitThrew(paitOpen($reader, $product)->call('aiTranslatePlan', ['en'])))->not->toBeNull();
        expect(paitVersion($product, 'en'))->toBeNull()->and(paitUsed())->toBe(0);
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
        paitLanguages('en');

        return paitProduct();
    });
    [$c, $d] = app(Tenancy::class)->enter(1, fn (): array => [paitOpen($member, $product), paitOpen($member, $product)]);

    // the same form sent while the member works in the other website: its product is not there
    app(Tenancy::class)->enter(2, function () use ($c, $d): void {
        paitLanguages('en');
        app(TeamContext::class)->forget();
        $c->call('aiTranslate', 'en')->assertNotFound();
        expect(paitThrew($d->call('aiTranslatePart', 'en')))->not->toBeNull();
    });

    app(Tenancy::class)->enter(1, function () use ($product): void {
        expect(paitVersion($product, 'en'))->toBeNull()->and(paitUsed())->toBe(0);
    });
    TextTranslationAgent::assertNeverPrompted();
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
            ->and(paitVersion($product, 'en'))->toBeNull()
            ->and(paitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});
