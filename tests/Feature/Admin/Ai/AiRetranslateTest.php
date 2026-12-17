<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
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
 * «Dịch lại bản X» (owner's decision of 07/12): on a language version that already holds text, the
 * editor's AI button translates the SAVED source again over it, once the member confirmed it (the
 * endpoint refuses without `replace`). The words are held and charged as a fill's; the version is
 * written as the member's own save would be: on live content the old and the new text go into the
 * history, a member without the publish right gets a pending change (visitors keep the live version),
 * and a product gets a draft until «Đăng». The AI is faked (laravel/ai), never a real call.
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
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    // every text sent comes back as "EN: <text>" (formatted text keeps its markup)
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => preg_match('/^\s*</', $text) === 1
            ? preg_replace('/>([^<>]+)</u', '>EN: $1<', $text)
            : 'EN: '.$text, json_decode($prompt, true)),
    ]);
});

/** @param  list<string>  $permissions */
function artMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'art-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

function artEnglish(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
}

/** A page of site 1 in Vietnamese with an English version that already holds text; published by $publisher when given. */
function artPage(User $by, ?User $publisher = null): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu công ty', 'slug' => 'gioi-thieu-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => 'Một đoạn tóm tắt', 'seo_title' => 'Tiêu đề Google', 'seo_description' => 'Mô tả Google',
        'body' => ['blocks' => [['id' => 'blk-one-01', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Chúng tôi trả lời trong ngày']]]]]);
    $page->translations()->create(['locale' => 'en', 'title' => 'About us', 'slug' => 'about-us-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => 'Old summary', 'body' => ['blocks' => [['id' => 'blk-en-01', 'type' => 'cta', 'props' => ['heading' => 'Call us', 'text' => 'Old text']]]]]);
    if ($publisher !== null) {
        app(PublishEntry::class)->handle($page->fresh() ?? $page, 'vi', $publisher);
    }

    return $page->fresh() ?? $page;
}

/** @return list<string> the texts the Vietnamese version of artPage() sends */
function artSent(): array
{
    return ['Giới thiệu công ty', 'Một đoạn tóm tắt', 'Tiêu đề Google', 'Mô tả Google', 'Liên hệ ngay', 'Chúng tôi trả lời trong ngày'];
}

function artOpen(User $member, Entry $entry, string $locale = 'en'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => $locale]);
}

function artReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

function artEn(Entry $entry): EntryTranslation
{
    return EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', 'en')->firstOrFail();
}

/** The customer's AI words charged this month (tenant 1). */
function artUsed(): int
{
    return (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

it('offers «Dịch lại bản X» on a version that holds text and, once confirmed, writes over it and charges the words sent', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $slug = artEn($page)->slug;

        $c = artOpen($member, $page);
        $bar = $c->get('aiBar');
        expect($bar['label'])->toBe('Dịch lại bản Tiếng Anh')
            ->and($bar['targets'])->toBe(['en'])
            ->and($bar['why'])->toBeNull()
            ->and($bar['replace'])->toBeTrue()
            ->and($bar['ask']['title'])->toBe('Dịch lại bản Tiếng Anh?')
            ->and($bar['ask']['text'])->toContain('Chữ hiện có của bản Tiếng Anh sẽ được thay')->toContain(':words')
            ->and($bar['job']['note'])->toBe(__('entries.ai.job_note_again'));

        // the plan the confirmation reads its words from: nothing sent, nothing charged
        $plan = artReturned($c->call('aiTranslatePlan', ['en'], true));
        expect($plan['ok'])->toBeTrue()
            ->and($plan['codes'])->toBe(['en'])
            ->and($plan['words'])->toBe(AiWordQuota::words(artSent()))
            ->and(artUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        $result = artReturned($c->call('aiTranslate', 'en', true));
        $en = artEn($page);
        expect($result['ok'])->toBeTrue()
            ->and($en->title)->toBe('EN: Giới thiệu công ty')
            ->and($en->excerpt)->toBe('EN: Một đoạn tóm tắt')
            ->and($en->seo_title)->toBe('EN: Tiêu đề Google')
            ->and($en->seo_description)->toBe('EN: Mô tả Google')
            ->and(json_encode($en->body, JSON_UNESCAPED_UNICODE))->toContain('EN: Liên hệ ngay')->not->toContain('Old text')
            // the link stays the version's own
            ->and($en->slug)->toBe($slug)
            ->and($en->status)->toBe('draft')
            ->and(artUsed())->toBe(AiWordQuota::words(artSent()))
            // a page not on the website: nothing reached visitors, so no history
            ->and(EntryRevision::query()->where('entry_id', $page->id)->count())->toBe(0);
    });
});

it('never writes over a version without the confirmation, calling nothing and charging nothing', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);

        foreach ([[], [false], ['yes'], [1]] as $flag) {
            $c = artOpen($member, $page)->call('aiTranslate', 'en', ...$flag);
            expect(artReturned($c)['ok'])->toBeFalse()
                ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']));
        }
        // the plan without it counts no version that holds text
        expect(artReturned(artOpen($member, $page)->call('aiTranslatePlan', ['en']))['ok'])->toBeFalse()
            ->and(artEn($page)->title)->toBe('About us')
            ->and(artUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a member whose edit right is gone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        artEnglish();
        $editor = User::factory()->create();
        grantRole($editor, 'art-editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = artPage($editor);
        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en']);
        expect($c->get('aiBar')['replace'])->toBeTrue();

        grantRole($editor, 'art-editor', ['entries.view']);
        app(TeamContext::class)->forget();
        $c->call('aiTranslate', 'en', true)->assertForbidden();
        expect(artEn($page)->title)->toBe('About us')->and(artUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses past the month\'s AI words in plain words, keeping the version and charging nothing', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        aiWordsPlan(5);
        $page = artPage($member);

        $c = artOpen($member, $page);
        $plan = artReturned($c->call('aiTranslatePlan', ['en'], true));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toContain('chỉ còn 5 từ');

        $c->call('aiTranslate', 'en', true);
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toStartWith('Cần ')->toContain('chỉ còn 5 từ')
            ->and(artEn($page)->title)->toBe('About us')
            ->and(artUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses while the form holds unsaved changes, as the fill does', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);

        $c = artOpen($member, $page)->set('title', 'Typed, not saved')->call('aiTranslate', 'en', true);
        expect(artReturned($c)['message'])->toBe(__('entries.ai.err_unsaved'))
            ->and(artEn($page)->title)->toBe('About us');
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('keeps the text it replaced and the new one in the history of a live page, as a publisher\'s save does', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member, $member);
        expect($page->status)->toBe('published');

        $c = artOpen($member, $page)->call('aiTranslate', 'en', true);
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artEn($page)->title)->toBe('EN: Giới thiệu công ty')
            ->and(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse()
            ->and(artUsed())->toBe(AiWordQuota::words(artSent()));

        $titles = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'en')->orderBy('id')->get()
            ->map(fn (EntryRevision $r): string => (string) ($r->snapshot['title'] ?? ''))->all();
        expect($titles)->toContain('About us')
            ->and(end($titles))->toBe('EN: Giới thiệu công ty');
        $newest = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'en')->orderByDesc('id')->firstOrFail();
        expect($newest->created_by)->toBe($member->id);
    });
});

it('puts the translation into a pending change for a member without the publish right, visitors keeping the live version', function (): void {
    $publisher = artMember();
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        artEnglish();
        $page = artPage($publisher, $publisher);
        $revisions = EntryRevision::query()->where('entry_id', $page->id)->count();

        $c = artOpen($writer, $page);
        expect($c->get('aiBar')['replace'])->toBeTrue();
        $c->call('aiTranslate', 'en', true);
        expect(artReturned($c)['ok'])->toBeTrue();

        $change = EntryDraft::query()->where('entry_id', $page->id)->sole();
        expect(artEn($page)->title)->toBe('About us')
            ->and($change->content['locales']['en']['title'])->toBe('EN: Giới thiệu công ty')
            ->and($change->content['locales']['en']['slug'])->toBe(artEn($page)->slug)
            ->and(json_encode($change->content['locales']['en']['body'], JSON_UNESCAPED_UNICODE))->toContain('EN: Liên hệ ngay')
            ->and($change->created_by)->toBe($writer->id)
            // nothing reached visitors: no revision
            ->and(EntryRevision::query()->where('entry_id', $page->id)->count())->toBe($revisions)
            ->and(artUsed())->toBe(AiWordQuota::words(artSent()));
    });
});

it('translates a product\'s language again into its draft, the visible version and its link kept', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'art-catalog', ['catalog.view', 'catalog.manage']));
    $member = $member->fresh() ?? $member;

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Dụng cụ', 'slug' => 'dung-cu-'.Str::lower(Str::random(6))]);
        $product = Product::query()->create(['status' => 'draft', 'price' => 1250000, 'stock' => 12, 'sku' => 'AV-'.Str::upper(Str::random(6))]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan hợp kim', 'slug' => 'mui-khoan-'.Str::lower(Str::random(6)),
            'summary' => 'Khoan thép nhanh', 'description' => '<p>Mũi khoan <strong>bền</strong></p>']);
        $product->translations()->create(['locale' => 'en', 'name' => 'Old drill bit', 'slug' => 'old-drill-bit']);
        $product->assignCategories([$category->id]);

        $c = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'en']);
        expect($c->get('aiBar')['label'])->toBe('Dịch lại bản Tiếng Anh')
            ->and($c->get('aiBar')['ask']['text'])->toContain('lưu thành bản nháp');

        $c->call('aiTranslate', 'en', true);
        expect(artReturned($c)['ok'])->toBeTrue();
        $draft = ProductTranslationDraft::query()->where('product_id', $product->id)->where('locale', 'en')->sole();
        $visible = ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'en')->sole();
        expect($draft->name)->toBe('EN: Mũi khoan hợp kim')
            ->and($draft->slug)->toBe('old-drill-bit')
            ->and($visible->name)->toBe('Old drill bit')
            ->and(artUsed())->toBe(AiWordQuota::words(['Mũi khoan hợp kim', 'Khoan thép nhanh', '<p>Mũi khoan <strong>bền</strong></p>']));
    });
});
