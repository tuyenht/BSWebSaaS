<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Models\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch lại bản X» (owner's decision of 07/12): on a language version that already holds text, the
 * editor's AI button translates the SAVED source again over it, once the member confirmed it (the
 * endpoint refuses without `replace` and the fingerprint of the version the confirmation was read
 * from; a version changed since is refused before anything is charged). The words are held and charged as a fill's; the version is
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

/**
 * The browser's «Dịch lại bản X»: the plan (the words the confirmation shows and the fingerprint of the
 * version it was read from), then, once confirmed, the run sent with both.
 */
function artConfirm(Testable $c, string $code = 'en'): Testable
{
    $plan = artReturned($c->call('aiTranslatePlan', [$code], true));
    expect($plan['ok'])->toBeTrue();

    return $c->call('aiTranslate', $code, true, $plan['version'] ?? null);
}

/** The fingerprint a plan of «Dịch lại bản X» returns, read now (an open confirmation dialog holds it). */
function artVersion(Testable $c, string $code = 'en'): ?string
{
    $plan = artReturned($c->call('aiTranslatePlan', [$code], true));
    expect($plan['ok'])->toBeTrue();

    return $plan['version'] ?? null;
}

/**
 * The AI faked as in beforeEach, counting its calls; $during runs inside the call (another tab saving
 * while the AI works).
 */
function artCounted(?Closure $during = null): stdClass
{
    $calls = new stdClass;
    $calls->n = 0;
    TextTranslationAgent::fake(function (string $prompt) use ($calls, $during): array {
        $calls->n++;
        if ($during !== null) {
            $during();
        }

        return ['translations' => array_map(fn (string $text): string => preg_match('/^\s*</', $text) === 1
            ? (string) preg_replace('/>([^<>]+)</u', '>EN: $1<', $text)
            : 'EN: '.$text, json_decode($prompt, true))];
    });

    return $calls;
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
            ->and($bar['job']['note'])->toBe(__('entries.ai.job_note_again'))
            ->and($bar['busy'])->toBe('Đang dịch lại…')
            ->and($bar['ask']['panel'])->toBeFalse();

        // the plan the confirmation reads its words from: nothing sent, nothing charged
        $plan = artReturned($c->call('aiTranslatePlan', ['en'], true));
        expect($plan['ok'])->toBeTrue()
            ->and($plan['codes'])->toBe(['en'])
            ->and($plan['words'])->toBe(AiWordQuota::words(artSent()))
            ->and(artUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        $result = artReturned($c->call('aiTranslate', 'en', true, $plan['version'] ?? null));
        $en = artEn($page);
        expect($result['ok'])->toBeTrue()
            ->and($result['message'])->toStartWith('Đã dịch lại bản Tiếng Anh — dùng '.AiWordQuota::words(artSent()).' từ AI, còn ')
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

it('takes a version translated again off the website out of the ones that come back with the page', function (string $status, string $after): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member, $status, $after): void {
        artEnglish();
        $page = artPage($member);
        $page->translations()->update(['status' => 'published']);
        $page->update(['status' => $status, 'published_at' => now()->subDay()]);

        $result = artReturned(artConfirm(artOpen($member, $page)));
        expect($result['ok'])->toBeTrue()
            ->and(artEn($page)->title)->toBe('EN: Giới thiệu công ty')
            ->and(artEn($page)->status)->toBe($after)
            // the language it was read from is still the text that was on the website
            ->and($page->fresh()->translationFor('vi')?->status)->toBe('published');
    });
})->with([
    'taken off the website' => ['draft', 'draft'],
    'archived' => ['archived', 'archived'],
    'on the website' => ['published', 'published'],
]);

it('never writes over a version without the confirmation, calling nothing and charging nothing', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);

        // without `replace`, or with it but without the fingerprint of a confirmed plan
        foreach ([[], [false], ['yes'], [1], [true], [true, null], [true, ''], [true, 7]] as $flag) {
            $c = artOpen($member, $page)->call('aiTranslate', 'en', ...$flag);
            expect(artReturned($c)['ok'])->toBeFalse()
                ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']));
        }
        // a fingerprint no plan gave
        $c = artOpen($member, $page)->call('aiTranslate', 'en', true, str_repeat('0', 64));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_changed'));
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
        $page = artPage($member);

        // the dialog was opened while the month still had the words
        $c = artOpen($member, $page);
        $version = artVersion($c);
        aiWordsPlan(5);
        $plan = artReturned($c->call('aiTranslatePlan', ['en'], true));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toContain('chỉ còn 5 từ');

        $c->call('aiTranslate', 'en', true, $version);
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

        $c = artConfirm(artOpen($member, $page));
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

it('marks the versions as the staff\'s when a live page is translated again in a support session', function (bool $support): void {
    $member = artMember();
    if ($support) {
        $staff = User::factory()->create();
        app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
        app(TeamContext::class)->forget();
        // Livewire's test requests skip the middleware: they share one session, as StartSession gives them
        $session = app('session')->driver();
        request()->setLaravelSession($session);
        app()->rebinding('request', function ($app, Request $request) use ($session): void {
            if (! $request->hasSession()) {
                $request->setLaravelSession($session);
            }
        });
        auth()->login($member);
        app(SupportSession::class)->start($staff, $member, 1, 'Dịch giúp trang', now()->addMinutes(30));
    }

    app(Tenancy::class)->enter(1, function () use ($member, $support): void {
        artEnglish();
        $page = artPage($member, $member);
        $before = (int) EntryRevision::query()->where('entry_id', $page->id)->max('id');
        expect(artReturned(artConfirm(artOpen($member, $page)))['ok'])->toBeTrue();

        $marks = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'en')->where('id', '>', $before)->get()->map(fn (EntryRevision $r): ?bool => $r->by_platform)->all();
        expect($marks)->toBe([$support, $support]);
    });
})->with(['by the member' => [false], 'in a support session' => [true]]);

it('judges a live version translated again on the new text alone: nothing written or charged when that holds an error', function (string $heading, bool $written): void {
    config(['cms.publish_check.enforce' => true]);
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member, $heading, $written): void {
        artEnglish();
        $page = artPage($member, $member);
        EntryTranslation::query()->where('entry_id', $page->id)->update(['status' => 'published']);
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')
            ->update(['body' => json_encode(['blocks' => [['type' => 'cta', 'props' => ['heading' => $heading]]]])]);

        artConfirm(artOpen($member, $page->refresh()));

        expect(artEn($page)->title)->toBe($written ? 'EN: Giới thiệu công ty' : 'About us')
            ->and(artUsed() > 0)->toBe($written);
    });
})->with([
    // a template's sample text left in Vietnamese: its translation is not that text, and is written
    'the error stays in the other language' => ['08:30 — Đón khách', true],
    'the new text holds the placeholder too' => ['MST [Mã số doanh nghiệp]', false],
]);

it('says visitors see the new text at once when the version translated again is on the website', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $live = 'Bản Tiếng Anh đang công khai — người xem thấy chữ mới ngay khi dịch xong.';

        $page = artPage($member, $member);
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'en')->update(['status' => 'published']);
        $c = artOpen($member, $page);
        expect($c->get('aiBar')['ask']['note'])->toBe($live)
            ->and($c->get('aiBar')['ask']['noteIcon'])->toContain('<svg')->not->toContain(Blade::render('<x-bs-admin::icon name="doc" class="size-5" />'));
        artConfirm($c);
        expect(artReturned($c)['message'])->toEndWith(' Người xem đã thấy chữ mới.');

        // the language itself is not open to visitors, the version is a draft, or the page is: nobody sees it yet
        SiteLocale::query()->where('locale', 'en')->update(['is_public' => false]);
        app(SiteLanguages::class)->forget();
        expect(artOpen($member, $page)->get('aiBar')['ask']['note'])->toBe('');
        artEnglish();
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'en')->update(['status' => 'draft']);
        expect(artOpen($member, $page)->get('aiBar')['ask']['note'])->toBe('');
    });
    // its own request: the run above settles its words in the transaction it was called in
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $c = artOpen($member, artPage($member));
        expect($c->get('aiBar')['ask']['note'])->toBe('');
        artConfirm($c);
        expect(artReturned($c)['message'])->toEndWith(' từ.');
    });
});

it('says the new text goes live at once right after «Đăng» put that version on the website', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $c = artOpen($member, artPage($member));
        expect($c->get('aiBar')['ask']['note'])->toBe('');
        $c->call('publish')->assertHasNoErrors()->assertSet('status', 'published');
        expect($c->get('aiBar')['ask']['note'])->toBe(__('entries.ai.again_live', ['lang' => 'Tiếng Anh']));
    });
});

it('says the new text goes live at once when «Hủy hẹn giờ» finds the post already on the website', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $page->update(['status' => 'scheduled', 'published_at' => now()->addMinute()]);
        EntryTranslation::query()->where('entry_id', $page->id)->update(['status' => 'published']);

        $c = artOpen($member, $page);
        expect($c->get('aiBar')['ask']['note'])->toBe('');
        Entry::query()->whereKey($page->id)->update(['status' => 'published', 'published_at' => now()]);
        $c->call('unschedule')->assertSet('status', 'published');
        expect($c->get('aiBar')['ask']['note'])->toBe(__('entries.ai.again_live', ['lang' => 'Tiếng Anh']));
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
        expect($c->get('aiBar')['replace'])->toBeTrue()
            ->and($c->get('aiBar')['ask']['note'])->toBe('Bạn chưa có quyền đăng — bản dịch lại thành thay đổi chờ duyệt.');
        artConfirm($c);
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artReturned($c)['message'])->toEndWith(' Bản dịch lại thành thay đổi chờ duyệt.');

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

/** A product of site 1 in Vietnamese whose English version holds a name, and a member who manages products. @return array{0: User, 1: Product} */
function artProduct(): array
{
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'art-catalog', ['catalog.view', 'catalog.manage']));
    $member = $member->fresh() ?? $member;
    $product = app(Tenancy::class)->enter(1, function (): Product {
        artEnglish();
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Dụng cụ', 'slug' => 'dung-cu-'.Str::lower(Str::random(6))]);
        $product = Product::query()->create(['status' => 'draft', 'price' => 1250000, 'stock' => 12, 'sku' => 'AV-'.Str::upper(Str::random(6))]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan hợp kim', 'slug' => 'mui-khoan-'.Str::lower(Str::random(6)),
            'summary' => 'Khoan thép nhanh', 'description' => '<p>Mũi khoan <strong>bền</strong></p>']);
        $product->translations()->create(['locale' => 'en', 'name' => 'Old drill bit', 'slug' => 'old-drill-bit']);
        $product->assignCategories([$category->id]);

        return $product;
    });

    return [$member, $product];
}

it('translates a product\'s language again into its draft, the visible version and its link kept', function (): void {
    [$member, $product] = artProduct();

    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        $c = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'en']);
        expect($c->get('aiBar')['label'])->toBe('Dịch lại bản Tiếng Anh')
            ->and($c->get('aiBar')['ask']['panel'])->toBeTrue()
            ->and($c->get('aiBar')['ask']['note'])->toBe('Bản dịch lại lưu thành bản nháp — khách vẫn thấy bản cũ cho tới khi bấm «Đăng».')
            ->and($c->get('aiBar')['tip'])->toStartWith('Dịch lại từ bản ');

        artConfirm($c);
        // board 09's toast names the words used, not the words left
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artReturned($c)['message'])->toStartWith('Đã dịch lại bản Tiếng Anh — dùng ')->not->toContain('còn');
        $draft = ProductTranslationDraft::query()->where('product_id', $product->id)->where('locale', 'en')->sole();
        $visible = ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'en')->sole();
        expect($draft->name)->toBe('EN: Mũi khoan hợp kim')
            ->and($draft->slug)->toBe('old-drill-bit')
            ->and($visible->name)->toBe('Old drill bit')
            ->and(artUsed())->toBe(AiWordQuota::words(['Mũi khoan hợp kim', 'Khoan thép nhanh', '<p>Mũi khoan <strong>bền</strong></p>']));
    });
});

it('refuses a product\'s confirmation once its draft was saved elsewhere, calling nothing and charging nothing', function (): void {
    [$member, $product] = artProduct();

    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        $calls = artCounted();
        $c = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'en']);
        $version = artVersion($c);

        // another tab saves a draft of the English version while the dialog is open
        ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Hand-written drill', 'slug' => 'old-drill-bit']);

        $c->call('aiTranslate', 'en', true, $version);
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_changed'))
            ->and($calls->n)->toBe(0)
            ->and(ProductTranslationDraft::query()->where('product_id', $product->id)->where('locale', 'en')->value('name'))->toBe('Hand-written drill')
            ->and(artUsed())->toBe(0);
    });
});

it('refuses a confirmation from a dialog read before the version was translated again, so a second tab neither calls nor charges', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $calls = artCounted();

        // two tabs open the same confirmation
        $first = artOpen($member, $page);
        $second = artOpen($member, $page);
        $firstVersion = artVersion($first);
        $secondVersion = artVersion($second);
        expect($secondVersion)->toBe($firstVersion);

        $first->call('aiTranslate', 'en', true, $firstVersion);
        expect(artReturned($first)['ok'])->toBeTrue();
        $charged = artUsed();
        expect($charged)->toBe(AiWordQuota::words(artSent()));

        $second->call('aiTranslate', 'en', true, $secondVersion);
        expect(artReturned($second)['ok'])->toBeFalse()
            ->and(artReturned($second)['message'])->toBe(__('entries.ai.err_changed'))
            ->and($calls->n)->toBe(1)
            ->and(artUsed())->toBe($charged);
    });
});

it('refuses a confirmation once the version was saved by hand elsewhere, keeping that text', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $calls = artCounted();
        $c = artOpen($member, $page);
        $version = artVersion($c);

        artEn($page)->update(['title' => 'Written by hand']);

        $c->call('aiTranslate', 'en', true, $version);
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_changed'))
            ->and($calls->n)->toBe(0)
            ->and(artEn($page)->title)->toBe('Written by hand')
            ->and(artUsed())->toBe(0);
    });
});

it('refuses, charging nothing, when the version is saved by hand while the AI works', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $calls = artCounted(function () use ($page): void {
            // another tab's save lands during the call
            EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'en')->update(['title' => 'Saved meanwhile', 'updated_at' => now()->addSecond()]);
        });

        $c = artConfirm(artOpen($member, $page));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_changed'))
            ->and($calls->n)->toBe(1)
            ->and(artEn($page)->title)->toBe('Saved meanwhile')
            ->and(artUsed())->toBe(0);
    });
});

it('runs again only from a new confirmation: the same one sent twice is refused the second time', function (): void {
    $member = artMember();

    $calls = artCounted();
    $words = AiWordQuota::words(artSent());
    // each request commits on its own, as in the browser (a written part keeps its slot until then)
    [$page, $version] = app(Tenancy::class)->enter(1, function () use ($member, $words): array {
        artEnglish();
        $page = artPage($member);
        $c = artOpen($member, $page);
        $version = artVersion($c);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['ok'])->toBeTrue()
            ->and(artUsed())->toBe($words);

        return [$page, $version];
    });

    app(Tenancy::class)->enter(1, function () use ($member, $page, $version, $calls, $words): void {
        // the same confirmation sent again (a double click, a retried request)
        $c = artOpen($member, $page);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['message'])->toBe(__('entries.ai.err_changed'))
            ->and($calls->n)->toBe(1)
            ->and(artUsed())->toBe($words);
    });

    app(Tenancy::class)->enter(1, function () use ($member, $page, $calls, $words): void {
        // a new confirmation runs, and is charged again
        $c = artConfirm(artOpen($member, $page));
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and($calls->n)->toBe(2)
            ->and(artEn($page)->title)->toBe('EN: Giới thiệu công ty')
            ->and(artUsed())->toBe($words * 2);
    });
});

it('refuses a post approved for later, calling nothing and charging nothing', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $calls = artCounted();
        $c = artOpen($member, $page);
        $version = artVersion($c);

        Entry::query()->whereKey($page->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $member->id]);

        $plan = artReturned($c->call('aiTranslatePlan', ['en'], true));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toBe(__('entries.err_approved_later'));
        $c->call('aiTranslate', 'en', true, $version);
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.err_approved_later'))
            ->and($calls->n)->toBe(0)
            ->and(artEn($page)->title)->toBe('About us')
            ->and(artUsed())->toBe(0);
    });
});

it('writes no version of scheduled content for a member who may not publish it, calling nothing and charging nothing', function (string $case): void {
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.own']);

    app(Tenancy::class)->enter(1, function () use ($writer, $case): void {
        artEnglish();
        $page = artPage($writer);
        if ($case === 'an empty language') {
            $page->translations()->where('locale', 'en')->delete();
        }
        $calls = artCounted();
        $c = artOpen($writer, $page);
        $again = $case === 'a language with text';
        $version = $again ? artVersion($c) : null;

        Entry::query()->whereKey($page->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);

        $plan = artReturned($c->call('aiTranslatePlan', ['en'], $again));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toBe(__('entries.err_scheduled_later'));
        $c->call('aiTranslate', 'en', $again, $version);
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.err_scheduled_later'))
            ->and($calls->n)->toBe(0)
            ->and($page->translations()->where('locale', 'en')->value('title'))->toBe($again ? 'About us' : null)
            ->and(artUsed())->toBe(0);
    });
})->with(['a language with text', 'an empty language']);

it('writes no first version of a page scheduled while the AI was working, for a member who may not publish it', function (): void {
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.own']);

    app(Tenancy::class)->enter(1, function () use ($writer): void {
        artEnglish();
        $page = artPage($writer);
        $page->translations()->where('locale', 'en')->delete();
        TextTranslationAgent::fake(function (string $prompt) use ($page): array {
            Entry::query()->whereKey($page->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);

            return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
        });

        $c = artOpen($writer, $page)->call('aiTranslate', 'en');
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.err_scheduled_later'))
            ->and($page->translations()->where('locale', 'en')->exists())->toBeFalse()
            ->and(artUsed())->toBe(0);
    });
});

it('asks again once it holds the job, so a page scheduled just before the AI is called is neither sent nor charged', function (): void {
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.own']);

    app(Tenancy::class)->enter(1, function () use ($writer): void {
        artEnglish();
        $page = artPage($writer);
        $page->translations()->where('locale', 'en')->delete();
        $calls = artCounted();
        $c = artOpen($writer, $page);
        // the pause is read after the first check and before the job is taken
        $scheduled = false;
        RateLimiter::partialMock()->shouldReceive('tooManyAttempts')->andReturnUsing(function () use ($page, &$scheduled): bool {
            Entry::query()->whereKey($page->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);
            $scheduled = true;

            return false;
        });

        $c->call('aiTranslate', 'en');
        expect($scheduled)->toBeTrue()
            ->and(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.err_scheduled_later'))
            ->and($calls->n)->toBe(0)
            ->and($page->translations()->where('locale', 'en')->exists())->toBeFalse()
            ->and(artUsed())->toBe(0);
    });
});

it('makes no first version of a page above a scheduled one the member may not publish, whose address it would change', function (string $when): void {
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.own']);

    app(Tenancy::class)->enter(1, function () use ($writer, $when): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'ja'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        artEnglish();
        SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'pages'], ['value' => ['pattern' => 'nested']]);
        $page = artPage($writer);
        $page->translations()->where('locale', 'en')->delete();
        $sub = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $writer->id, 'parent_id' => $page->id, 'meta' => []]);
        $sub->translations()->create(['locale' => 'vi', 'title' => 'Đội ngũ', 'slug' => 'doi-ngu', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $sub->translations()->create(['locale' => 'en', 'title' => 'Our team', 'slug' => 'our-team', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $schedule = fn () => Entry::query()->whereKey($sub->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);
        $calls = 0;
        TextTranslationAgent::fake(function (string $prompt) use ($schedule, &$calls): array {
            $calls++;
            $schedule();

            return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
        });
        $why = '«Đội ngũ»: '.__('entries.err_scheduled_later');

        $c = artOpen($writer, $page);
        if ($when === 'before the AI is called') {
            $schedule();
            expect(artReturned($c->call('aiTranslatePlan', ['en'], false))['message'])->toBe($why)
                ->and(artReturned($c->call('aiTranslatePlan', ['ja', 'en'], false))['message'])->toBe(LangBar::name('en').': '.$why)
                // the page under it is not in Japanese: that version may be made
                ->and(artReturned($c->call('aiTranslatePlan', ['ja'], false))['ok'])->toBeTrue();
        }
        $c->call('aiTranslate', 'en');
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe($why)
            ->and($calls)->toBe($when === 'before the AI is called' ? 0 : 1)
            ->and($page->translations()->where('locale', 'en')->exists())->toBeFalse()
            ->and(artUsed())->toBe(0);
    });
})->with(['before the AI is called', 'while the AI was working']);

it('writes a first version of a live page in place, so it is refused above a scheduled page the member may not publish', function (): void {
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.own']);
    $publisher = artMember();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
        artEnglish();
        SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'pages'], ['value' => ['pattern' => 'nested']]);
        $page = artPage($writer, $publisher);
        $page->translations()->where('locale', 'en')->delete();
        $sub = Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'published_at' => now()->addDay(), 'author_id' => $writer->id, 'parent_id' => $page->id, 'meta' => []]);
        $sub->translations()->create(['locale' => 'vi', 'title' => 'Đội ngũ', 'slug' => 'doi-ngu', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $sub->translations()->create(['locale' => 'en', 'title' => 'Our team', 'slug' => 'our-team', 'status' => 'draft', 'body' => ['blocks' => []]]);
        artCounted();
        $address = fn (): string => app(PathBuilder::class)->forEntry($sub->fresh(), 'en', 'our-team');
        $before = $address();

        expect(app(SaveEntryDraft::class)->holdsBack($page->fresh(), $writer))->toBeTrue();
        $c = artOpen($writer, $page)->call('aiTranslate', 'en');
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe('«Đội ngũ»: '.__('entries.err_scheduled_later'))
            ->and($address())->toBe($before);

        // no longer scheduled: the version is stored on the page itself, no pending change, and the address below it moves
        $sub->update(['status' => 'draft', 'published_at' => null]);
        $c = artOpen($writer, $page)->call('aiTranslate', 'en');
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artEn($page)->title)->toBe('EN: Giới thiệu công ty')
            ->and(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse()
            ->and($address())->not->toBe($before);
    });
});

it('fills an empty language of scheduled content for a member who may publish it', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);
        $page->translations()->where('locale', 'en')->delete();
        Entry::query()->whereKey($page->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);

        expect(artReturned(artOpen($member, $page)->call('aiTranslate', 'en'))['ok'])->toBeTrue()
            ->and(artEn($page)->title)->toBe('EN: Giới thiệu công ty');
    });
});

it('refuses a post whose change was sent for review, calling nothing and charging nothing', function (): void {
    $author = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($author, 'art-author', ['entries.view', 'entries.edit.own', 'entries.submit']));
    $author = $author->fresh() ?? $author;

    app(Tenancy::class)->enter(1, function () use ($author): void {
        artEnglish();
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc-'.Str::lower(Str::random(6))]);
        ContentSection::query()->firstOrCreate(['key' => 'tin-tuc'], ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id]);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now(), 'author_id' => $author->id, 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bản tin', 'slug' => 'ban-tin-'.Str::lower(Str::random(6)), 'status' => 'published',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mở đầu']]]]]);
        $post->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news-'.Str::lower(Str::random(6)), 'status' => 'published',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Opening']]]]]);
        $post->assignCategories([$category->id]);
        $workflow = Workflow::query()->create(['key' => 'admin_approval', 'name' => 'Duyệt bài', 'applies_to_type' => 'tin-tuc', 'template' => 'admin_approval', 'is_active' => true]);
        foreach ([['key' => 'draft', 'label' => 'Bản nháp', 'is_initial' => true], ['key' => 'pending', 'label' => 'Chờ duyệt'], ['key' => 'published', 'label' => 'Đã đăng', 'is_published' => true]] as $state) {
            $workflow->states()->create($state);
        }
        foreach ([
            ['key' => 'submit', 'label' => 'Gửi duyệt', 'from_state' => 'draft', 'to_state' => 'pending', 'required_permission' => 'entries.submit'],
            ['key' => 'approve', 'label' => 'Duyệt đăng', 'from_state' => 'pending', 'to_state' => 'published', 'required_permission' => 'entries.approve'],
            ['key' => 'reject', 'label' => 'Trả lại', 'from_state' => 'pending', 'to_state' => 'draft', 'required_permission' => 'entries.review', 'requires_note' => true],
        ] as $transition) {
            $workflow->transitions()->create($transition);
        }
        $post = $post->fresh() ?? $post;

        // the author's English change, sent for review
        $change = app(SaveEntryDraft::class)->handle($post, $author, 'en', ['title' => 'News, edited']);
        app(ApplyEntryDraftTransition::class)->handle($post, 'en', $author, 'submit', $change->version());
        $calls = artCounted();

        $c = artOpen($author, $post);
        $plan = artReturned($c->call('aiTranslatePlan', ['en'], true));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toBe(__('entries.change_err_change_locked'));
        $c->call('aiTranslate', 'en', true, str_repeat('0', 64));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.change_err_change_locked'))
            ->and($calls->n)->toBe(0)
            ->and(EntryDraft::query()->where('entry_id', $post->id)->sole()->content['locales']['en']['title'])->toBe('News, edited')
            ->and(artUsed())->toBe(0);
    });
});

it('says in plain words why a pending change cannot take the translation, charging nothing', function (): void {
    $publisher = artMember();
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        artEnglish();
        $page = artPage($publisher, $publisher);
        // the writer's English change holds a link the editor's checks no longer pass (the translation keeps it)
        $change = app(SaveEntryDraft::class)->handle($page, $writer, 'en', ['title' => 'Hand title']);
        $content = $change->content;
        $content['locales']['en']['slug'] = 'Không Hợp Lệ';
        $change->update(['content' => $content]);
        $calls = artCounted();

        $c = artConfirm(artOpen($writer, $page));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.change_err_content_invalid'))
            ->and($calls->n)->toBe(1)
            ->and(EntryDraft::query()->where('entry_id', $page->id)->sole()->content['locales']['en']['title'])->toBe('Hand title')
            ->and(artUsed())->toBe(0);
    });
});

it('keeps a translated title to what the editor saves (200 characters)', function (): void {
    $member = artMember();
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => $text === 'Giới thiệu công ty' ? str_repeat('word ', 60) : 'EN: '.$text, json_decode($prompt, true)),
    ]);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $page = artPage($member);

        $c = artConfirm(artOpen($member, $page));
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artEn($page)->title)->toBe(trim(str_repeat('word ', 40)))
            ->and(mb_strlen(artEn($page)->title))->toBeLessThanOrEqual(200);
    });
});

/** The AI faked as in beforeEach, except that $missing comes back untranslated (an empty answer). */
function artPartial(string $missing): stdClass
{
    $calls = new stdClass;
    $calls->n = 0;
    TextTranslationAgent::fake(function (string $prompt) use ($calls, $missing): array {
        $calls->n++;

        return ['translations' => array_map(fn (string $text): string => match (true) {
            $text === $missing => '',
            preg_match('/^\s*</', $text) === 1 => (string) preg_replace('/>([^<>]+)</u', '>EN: $1<', $text),
            default => 'EN: '.$text,
        }, json_decode($prompt, true))];
    });

    return $calls;
}

/** A post of site 1 in a category, in Vietnamese and in English (which holds text); on the website when $live. */
function artPost(User $by, bool $live): Entry
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc-'.Str::lower(Str::random(6))]);
    $status = $live ? 'published' : 'draft';
    $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => $live ? now() : null, 'author_id' => $by->id, 'meta' => []]);
    $post->translations()->create(['locale' => 'vi', 'title' => 'Bản tin công ty', 'slug' => 'ban-tin-'.Str::lower(Str::random(6)), 'status' => $status,
        'excerpt' => 'Tóm tắt bản tin', 'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mở đầu']]]]]);
    $post->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news-'.Str::lower(Str::random(6)), 'status' => $status,
        'excerpt' => 'Old news summary', 'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Opening']]]]]);
    $post->assignCategories([$category->id]);

    return $post->fresh() ?? $post;
}

/** Nothing charged for the call, recorded as skipped for its partial answer, and its hold let go. */
function artNothingCharged(): void
{
    $events = DB::connection('pgsql_admin')->table('ai_usage_events')->where('site_id', 1);
    expect(artUsed())->toBe(0)
        ->and((int) (clone $events)->sum('units_charged'))->toBe(0)
        ->and((clone $events)->where('status', 'skipped')->where('error_code', 'partial')->count())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
}

it('replaces nothing and charges nothing when the AI leaves a text of a live post untranslated', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $post = artPost($member, true);
        $before = artEn($post)->only(['title', 'slug', 'excerpt', 'body', 'status', 'updated_at']);
        $calls = artPartial('Tóm tắt bản tin');

        $c = artConfirm(artOpen($member, $post));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_partial'))
            ->and($calls->n)->toBeGreaterThan(0)
            ->and(artEn($post)->only(['title', 'slug', 'excerpt', 'body', 'status', 'updated_at']))->toEqual($before)
            ->and(EntryDraft::query()->where('entry_id', $post->id)->exists())->toBeFalse()
            ->and(EntryRevision::query()->where('entry_id', $post->id)->count())->toBe(0);
    });
    artNothingCharged();
});

it('replaces nothing and charges nothing when the AI leaves a text of a post not on the website untranslated', function (): void {
    $member = artMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        artEnglish();
        $post = artPost($member, false);
        $before = artEn($post)->only(['title', 'slug', 'excerpt', 'body', 'status', 'updated_at']);
        artPartial('Mở đầu');

        $c = artConfirm(artOpen($member, $post));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_partial'))
            ->and(artEn($post)->only(['title', 'slug', 'excerpt', 'body', 'status', 'updated_at']))->toEqual($before)
            ->and(json_encode(artEn($post)->body, JSON_UNESCAPED_UNICODE))->toContain('Opening')->not->toContain('Mở đầu');
    });
    artNothingCharged();
});

it('replaces nothing and charges nothing when the AI leaves a text of a product untranslated', function (): void {
    [$member, $product] = artProduct();

    app(Tenancy::class)->enter(1, function () use ($member, $product): void {
        artPartial('Khoan thép nhanh');

        $c = artConfirm(Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'en']));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_partial'))
            ->and(ProductTranslationDraft::query()->where('product_id', $product->id)->where('locale', 'en')->exists())->toBeFalse()
            ->and(ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'en')->sole()->name)->toBe('Old drill bit');
    });
    artNothingCharged();
});

it('moves the version on with every replace, even when the AI gives the same text back within the same second', function (): void {
    $member = artMember();
    $this->freezeSecond();
    $words = AiWordQuota::words(artSent());

    // each request commits on its own, as in the browser (a written part keeps its slot until then)
    $page = app(Tenancy::class)->enter(1, function () use ($member): Entry {
        artEnglish();
        $page = artPage($member);
        expect(artReturned(artConfirm(artOpen($member, $page)))['ok'])->toBeTrue();

        return $page;
    });
    $version = app(Tenancy::class)->enter(1, function () use ($member, $page): ?string {
        // the AI gives the text it gave before: the stored text does not change
        $c = artOpen($member, $page);
        $version = artVersion($c);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['ok'])->toBeTrue();

        return $version;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $page, $version, $words): void {
        // that confirmation sent again is refused: the version it was read from has moved on
        $c = artOpen($member, $page);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['message'])->toBe(__('entries.ai.err_changed'))
            ->and(artUsed())->toBe($words * 2);
    });
});

/** A live post of site 1 under an approval workflow (the content section «tin-tuc»), English version holding text. */
function artGoverned(User $by): Entry
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc-'.Str::lower(Str::random(6))]);
    ContentSection::query()->firstOrCreate(['key' => 'tin-tuc'], ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id]);
    $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now(), 'author_id' => $by->id, 'meta' => []]);
    $post->translations()->create(['locale' => 'vi', 'title' => 'Bản tin', 'slug' => 'ban-tin-'.Str::lower(Str::random(6)), 'status' => 'published',
        'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mở đầu']]]]]);
    $post->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news-'.Str::lower(Str::random(6)), 'status' => 'published',
        'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Opening']]]]]);
    $post->assignCategories([$category->id]);
    $workflow = Workflow::query()->create(['key' => 'admin_approval', 'name' => 'Duyệt bài', 'applies_to_type' => 'tin-tuc', 'template' => 'admin_approval', 'is_active' => true]);
    foreach ([['key' => 'draft', 'label' => 'Bản nháp', 'is_initial' => true], ['key' => 'pending', 'label' => 'Chờ duyệt'], ['key' => 'published', 'label' => 'Đã đăng', 'is_published' => true]] as $state) {
        $workflow->states()->create($state);
    }
    foreach ([
        ['key' => 'submit', 'label' => 'Gửi duyệt', 'from_state' => 'draft', 'to_state' => 'pending', 'required_permission' => 'entries.submit'],
        ['key' => 'approve', 'label' => 'Duyệt đăng', 'from_state' => 'pending', 'to_state' => 'published', 'required_permission' => 'entries.approve'],
        ['key' => 'reject', 'label' => 'Trả lại', 'from_state' => 'pending', 'to_state' => 'draft', 'required_permission' => 'entries.review', 'requires_note' => true],
    ] as $transition) {
        $workflow->transitions()->create($transition);
    }

    return $post->fresh() ?? $post;
}

it('tells a writer on a post not on the website nothing about a pending change, and writes the text directly', function (): void {
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($writer): void {
        artEnglish();
        $post = artPost($writer, false);

        $c = artOpen($writer, $post);
        expect($c->get('aiBar')['ask']['note'])->toBe('');
        artConfirm($c);
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artReturned($c)['message'])->not->toContain(__('entries.ai.done_pending'))
            ->and(artEn($post)->title)->toBe('EN: Bản tin công ty')
            ->and(EntryDraft::query()->where('entry_id', $post->id)->exists())->toBeFalse();
    });
});

it('tells a publisher on a live post under a workflow that the translation becomes a change waiting for approval', function (): void {
    $publisher = artMember();

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        artEnglish();
        $post = artGoverned($publisher);

        $c = artOpen($publisher, $post);
        // a publisher is not told «you can't publish»: only what the translation becomes
        expect($c->get('aiBar')['ask']['note'])->toBe(__('entries.ai.done_pending'))
            ->and($c->get('aiBar')['ask']['noteIcon'])->toContain('<svg');
        artConfirm($c);
        expect(artReturned($c)['ok'])->toBeTrue()
            ->and(artReturned($c)['message'])->toEndWith(' '.__('entries.ai.done_pending'))
            ->and(artEn($post)->title)->toBe('News')
            ->and(EntryDraft::query()->where('entry_id', $post->id)->sole()->content['locales']['en']['title'])->toBe('EN: Bản tin');
    });
});

it('says the translation becomes a change waiting for approval as soon as a workflow step puts the post on the website', function (): void {
    $approver = artMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.review', 'entries.approve']);

    app(Tenancy::class)->enter(1, function () use ($approver): void {
        artEnglish();
        $post = artGoverned($approver);
        $post->forceFill(['status' => 'pending', 'workflow_state' => 'pending', 'published_at' => null])->save();
        $post->translations()->update(['status' => 'draft']);

        $c = artOpen($approver, $post->fresh() ?? $post);
        expect($c->get('aiBar')['ask']['note'])->toBe('');
        $c->call('applyTransition', 'approve')->assertHasNoErrors()->assertSet('status', 'published');
        expect($c->get('aiBar')['ask']['note'])->toBe(__('entries.ai.done_pending'));
    });
});

it('replaces nothing and charges nothing when the AI leaves a text untranslated and the write would go into a pending change', function (): void {
    $publisher = artMember();
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        artEnglish();
        $page = artPage($publisher, $publisher);
        artPartial('Mô tả Google');

        $c = artConfirm(artOpen($writer, $page));
        expect(artReturned($c)['ok'])->toBeFalse()
            ->and(artReturned($c)['message'])->toBe(__('entries.ai.err_partial'))
            ->and(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse()
            ->and(artEn($page)->title)->toBe('About us');
    });
    artNothingCharged();
});

it('moves a pending change on with every replace, even when the AI gives the same text back within the same second', function (): void {
    $publisher = artMember();
    $writer = artMember(['entries.view', 'entries.create', 'entries.edit.any']);
    $this->freezeSecond();
    $words = AiWordQuota::words(artSent());

    $page = app(Tenancy::class)->enter(1, function () use ($publisher, $writer): Entry {
        artEnglish();
        $page = artPage($publisher, $publisher);
        expect(artReturned(artConfirm(artOpen($writer, $page)))['ok'])->toBeTrue();

        return $page;
    });
    $version = app(Tenancy::class)->enter(1, function () use ($writer, $page): ?string {
        $c = artOpen($writer, $page);
        $version = artVersion($c);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['ok'])->toBeTrue();

        return $version;
    });

    app(Tenancy::class)->enter(1, function () use ($writer, $page, $version, $words): void {
        $c = artOpen($writer, $page);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['message'])->toBe(__('entries.ai.err_changed'))
            ->and(artUsed())->toBe($words * 2);
    });
});

it('moves a product\'s draft on with every replace, even when the AI gives the same text back within the same second', function (): void {
    [$member, $product] = artProduct();
    $this->freezeSecond();
    $words = AiWordQuota::words(['Mũi khoan hợp kim', 'Khoan thép nhanh', '<p>Mũi khoan <strong>bền</strong></p>']);
    $open = fn (): Testable => Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'en']);

    app(Tenancy::class)->enter(1, fn () => expect(artReturned(artConfirm($open()))['ok'])->toBeTrue());
    $version = app(Tenancy::class)->enter(1, function () use ($open): ?string {
        $c = $open();
        $version = artVersion($c);
        expect(artReturned($c->call('aiTranslate', 'en', true, $version))['ok'])->toBeTrue();

        return $version;
    });

    app(Tenancy::class)->enter(1, function () use ($open, $version, $words): void {
        expect(artReturned($open()->call('aiTranslate', 'en', true, $version))['message'])->toBe(__('entries.ai.err_changed'))
            ->and(artUsed())->toBe($words * 2);
    });
});

it('ships the note styles in a stylesheet every admin page loads, not only the builder one', function () {
    $app = (string) file_get_contents(resource_path('css/app.css'));
    $bar = (string) file_get_contents(resource_path('css/admin-lang-bar.css'));
    $builder = (string) file_get_contents(resource_path('css/admin-builder.css'));

    expect($app)->toContain("@import './admin-lang-bar.css'")
        ->and($bar)->toContain('.bs-swal-note')->toContain('.bs-swal-text')
        ->and($builder)->not->toContain('.bs-swal-note');
});
