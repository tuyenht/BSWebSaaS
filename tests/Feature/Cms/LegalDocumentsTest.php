<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\NavItem;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Exceptions\DuplicateLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\LegalDocumentList;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Search\SearchHit;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The «Văn bản» section's documents (legal_document_details beside a post): number, day issued, day in
 * force, issuer and status, written through SaveLegalDocument only while the website's plan includes the
 * section (`sections.legal_documents`). Each website sees and writes only its own; a number is unique per
 * issuer and year, case ignored; the number is found by the website's search with or without accents;
 * the list pages newest first by keyset in a fixed number of queries; the section is hidden while off,
 * and everything stored stays.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** Turn the section on (or off) for website $siteId as its own value. */
function ldSwitch(int $siteId, bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

/** The «Văn bản» section of the current website, with its own category and a type under it; returns the type. */
function ldSection(): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Văn bản', 'slug' => 'van-ban']);
    ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    $type = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $category->id]);
    $type->translations()->create(['locale' => 'vi', 'name' => 'Loại', 'slug' => 'loai']);

    return $type->fresh();
}

/** A published post of the current website under $category. */
function ldPost(?Taxonomy $category, string $title, string $type = 'post'): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'published', 'published_at' => now()->subMinute(), 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'vb-'.$entry->id, 'status' => 'published']);
    if ($category instanceof Taxonomy) {
        $entry->assignCategories([$category->id]);
    }

    return $entry->fresh();
}

/** A member of the current website who may see, add and change every post. */
function ldEditor(): User
{
    $user = User::factory()->create();
    grantRole($user, 'ld-editor', ['entries.view', 'entries.create', 'entries.edit.any']);

    return $user->fresh();
}

function ldData(?string $number, ?string $issued = '2026-03-01', ?string $issuer = 'Chính phủ', ?string $effective = null, LegalDocumentValidity $validity = LegalDocumentValidity::InForce): LegalDocumentData
{
    return new LegalDocumentData($number, $issued === null ? null : CarbonImmutable::parse($issued), $issuer, $effective === null ? null : CarbonImmutable::parse($effective), $validity);
}

function ldSave(Entry $entry, LegalDocumentData $data, User $actor, ?Closure $withEntry = null): LegalDocumentDetail
{
    return app(SaveLegalDocument::class)->handle($entry, $data, $actor, $withEntry);
}

/** The duplicate a save is refused with, or null when it goes through. */
function ldDuplicate(Closure $save): ?DuplicateLegalDocumentException
{
    try {
        $save();
    } catch (DuplicateLegalDocumentException $e) {
        return $e;
    }

    return null;
}

/** The reason a save is refused for, or null when it goes through. */
function ldRejection(Closure $save): ?string
{
    try {
        $save();
    } catch (LegalDocumentRejectedException $e) {
        return $e->reason;
    }

    return null;
}

/** The ids the website's search finds for $typed, every group together. */
function ldFound(string $typed): array
{
    $ids = [];
    foreach (app(SiteSearch::class)->overview(SearchText::from($typed), 'vi')->groups as $group) {
        $ids = [...$ids, ...array_map(static fn (SearchHit $hit): int => $hit->id, $group->hits)];
    }

    return $ids;
}

it('keeps each website\'s documents to itself, and refuses a row for another website even past the app', function (): void {
    ldSwitch(1, true);
    ldSwitch(2, true);
    [$postA, $editorA] = app(Tenancy::class)->enter(1, function (): array {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Nghị định A');
        ldSave($post, ldData('15/2026/NĐ-CP'), $editor);

        return [$post, $editor];
    });
    $postB = app(Tenancy::class)->enter(2, function (): Entry {
        $post = ldPost(ldSection(), 'Nghị định B');
        ldSave($post, ldData('15/2026/NĐ-CP'), ldEditor());   // the same number on another website is no clash

        return $post;
    });

    app(Tenancy::class)->enter(1, function () use ($postA, $postB, $editorA): void {
        // the model's scope and, under it, RLS: only the website's own row
        expect(LegalDocumentDetail::query()->pluck('entry_id')->all())->toBe([$postA->id])
            ->and(LegalDocumentDetail::query()->withoutGlobalScopes()->pluck('entry_id')->all())->toBe([$postA->id])
            ->and(DB::table('legal_document_details')->pluck('entry_id')->all())->toBe([$postA->id])
            ->and($postA->legalDocument?->doc_number)->toBe('15/2026/NĐ-CP');

        // a row naming the other website is refused by the policy, whatever post it names
        expect(fn () => DB::transaction(fn () => DB::table('legal_document_details')->insert([
            'entry_id' => $postB->id, 'site_id' => 2, 'doc_number' => '1/2026', 'issued_on' => '2026-01-01', 'issuer' => 'X',
        ])))->toThrow(QueryException::class, 'row-level security');

        // the writer never finds the other website's post, so it never writes a row for it
        expect(fn () => ldSave($postB, ldData('2/2026'), $editorA))->toThrow(ModelNotFoundException::class);
    });

    expect(DB::connection('pgsql_admin')->table('legal_document_details')->orderBy('site_id')->pluck('site_id')->all())->toBe([1, 2]);
});

it('refuses the same number from the same issuer in the same year, case ignored, and lets the rest through', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        $first = ldPost($category, 'Quyết định 123');
        ldSave($first, ldData('123/QĐ-UBND', '2025-05-10', 'UBND tỉnh Bình Dương'), $editor);

        // the same number, issuer and year: refused, with what the screen needs to say so
        $second = ldPost($category, 'Quyết định 123 bản khác');
        $clash = ldDuplicate(fn () => ldSave($second, ldData('123/QĐ-UBND', '2025-12-31', 'UBND tỉnh Bình Dương'), $editor));
        expect($clash)->not->toBeNull()
            ->and([$clash?->docNumber, $clash?->issuer, $clash?->year, $clash?->otherEntryUlid])->toBe(['123/QĐ-UBND', 'UBND tỉnh Bình Dương', 2025, $first->ulid]);

        // in other letter case, with extra spaces, and its accents written decomposed: still the same
        $decomposed = Normalizer::normalize('123/qđ-ubnd', Normalizer::FORM_D);
        expect(ldDuplicate(fn () => ldSave($second, ldData("  {$decomposed} ", '2025-01-01', 'ubnd  TỈNH bình dương'), $editor)))->not->toBeNull()
            ->and(ldDuplicate(fn () => ldSave($second, ldData('123/qd-ubnd', '2025-01-01', 'UBND tỉnh Bình Dương'), $editor)))->toBeNull(); // «d» is another letter than «đ»

        // the same number another year (numbers without a year start again each year), or from another issuer
        $third = ldPost($category, 'Quyết định 123 năm sau');
        $fourth = ldPost($category, 'Quyết định 123 của sở');
        expect(ldDuplicate(fn () => ldSave($third, ldData('123/QĐ-UBND', '2026-01-02', 'UBND tỉnh Bình Dương'), $editor)))->toBeNull()
            ->and(ldDuplicate(fn () => ldSave($fourth, ldData('123/QĐ-UBND', '2025-05-10', 'Sở Xây dựng'), $editor)))->toBeNull();

        // moving a document onto a number its issuer already used that year is refused too, and the
        // save's transaction goes on: the refused change is not stored, the earlier facts are
        expect(ldDuplicate(fn () => ldSave($third, ldData('123/QĐ-UBND', '2025-07-01', 'UBND tỉnh Bình Dương'), $editor)))->not->toBeNull()
            ->and(LegalDocumentDetail::query()->findOrFail($third->id)->issued_on->toDateString())->toBe('2026-01-02')
            ->and(LegalDocumentDetail::query()->count())->toBe(4);

        // a post in the Trash still holds its number
        $first->delete();
        expect(ldDuplicate(fn () => ldSave(ldPost($category, 'Quyết định 123 lần nữa'), ldData('123/QĐ-UBND', '2025-02-02', 'UBND tỉnh Bình Dương'), $editor))?->otherEntryUlid)->toBe($first->ulid);
    });
});

it('writes the post\'s own fields and its facts in one transaction', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        ldSave(ldPost($category, 'Thông tư 01'), ldData('01/2026/TT-BXD', '2026-02-01', 'Bộ Xây dựng'), $editor);
        $post = ldPost(null, 'Bản nháp');
        $rename = function (Entry $entry) use ($category): void {
            EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail()->update(['title' => 'Thông tư 01 sửa']);
            $entry->assignCategories([$category->id]);
        };

        // the facts clash: the post's own changes go back with them
        expect(ldDuplicate(fn () => ldSave($post, ldData('01/2026/TT-BXD', '2026-06-01', 'Bộ Xây dựng'), $editor, $rename)))->not->toBeNull()
            ->and(EntryTranslation::query()->where('entry_id', $post->id)->value('title'))->toBe('Bản nháp')
            ->and($post->fresh()?->primaryCategory())->toBeNull();

        // the post filed under the section in the same save: both go in
        $detail = ldSave($post, ldData('02/2026/TT-BXD', '2026-06-01', 'Bộ Xây dựng', '2026-07-15', LegalDocumentValidity::Expired), $editor, $rename);
        expect(EntryTranslation::query()->where('entry_id', $post->id)->value('title'))->toBe('Thông tư 01 sửa')
            ->and($detail->fresh()?->only(['doc_number', 'issuer']))->toBe(['doc_number' => '02/2026/TT-BXD', 'issuer' => 'Bộ Xây dựng'])
            ->and($detail->fresh()?->effective_on?->toDateString())->toBe('2026-07-15')
            ->and($detail->fresh()?->validity)->toBe(LegalDocumentValidity::Expired)
            ->and($detail->fresh()?->site_id)->toBe(1);

        // nothing changed, nothing written
        $stamp = DB::table('legal_document_details')->where('entry_id', $post->id)->value('updated_at');
        $this->travel(5)->minutes();
        ldSave($post, ldData('02/2026/TT-BXD', '2026-06-01', 'Bộ Xây dựng', '2026-07-15', LegalDocumentValidity::Expired), $editor);
        expect(DB::table('legal_document_details')->where('entry_id', $post->id)->value('updated_at'))->toBe($stamp);
    });
});

it('writes only for a member who may change the post, on a post of the section', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $category = ldSection();
        $viewer = User::factory()->create();
        grantRole($viewer, 'ld-viewer', ['entries.view']);
        $post = ldPost($category, 'Luật');

        expect(fn () => ldSave($post, ldData('1/2026/QH15'), $viewer->fresh()))->toThrow(AuthorizationException::class);

        $editor = ldEditor();
        $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        expect(ldRejection(fn () => ldSave(ldPost($news, 'Tin'), ldData('1/2026/QH15'), $editor)))->toBe('not_in_section')
            ->and(ldRejection(fn () => ldSave(ldPost(null, 'Trang', 'page'), ldData('1/2026/QH15'), $editor)))->toBe('not_in_section')
            ->and(LegalDocumentDetail::query()->count())->toBe(0);
    });
});

it('lets the website\'s search find the number with or without accents, and keeps it through every save', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Quy định quản lý chất thải');
        $other = ldPost(null, 'Tin chất thải');
        ldSave($post, ldData('15/2026/NĐ-CP'), $editor);

        expect(siteWordsOf('entry_search_words', 1, $post->id)['vi'])->toMatchArray(['15' => 1, '2026' => 1, 'nd' => 1, 'cp' => 1, 'quy' => 1])
            ->and(ldFound('15/2026/NĐ-CP'))->toBe([$post->id])
            ->and(ldFound('nd-cp 15'))->toBe([$post->id])
            ->and(ldFound('NĐ CP'))->toBe([$post->id])
            ->and(ldFound('chất thải'))->toContain($post->id, $other->id);

        // a title saved (from the values just saved, and from the row read back) keeps the number's words
        $post->translations()->firstOrFail()->update(['title' => 'Quy định mới']);
        EntryTranslation::query()->select(['id', 'site_id', 'entry_id', 'locale', 'title'])->where('entry_id', $post->id)->firstOrFail()->update(['title' => 'Quy định mới hơn']);
        expect(siteWordsOf('entry_search_words', 1, $post->id)['vi'])->toHaveKeys(['nd', 'cp', '15', 'hon'])
            ->and(siteWordsOf('entry_search_words', 1, $post->id)['vi'])->not->toHaveKey('quan');

        // a language added carries the number too
        $post->translations()->create(['locale' => 'en', 'title' => 'Waste rules', 'slug' => 'waste-rules', 'status' => 'published']);
        expect(siteWordsOf('entry_search_words', 1, $post->id)['en'])->toMatchArray(['nd' => 1, 'cp' => 1, 'waste' => 1]);

        // a new number replaces the old one's words in every language; the nightly check agrees
        ldSave($post, ldData('20/2026/TT-BTNMT'), $editor);
        expect(siteWordsOf('entry_search_words', 1, $post->id)['vi'])->toHaveKeys(['20', 'tt', 'btnmt'])->not->toHaveKeys(['nd', 'cp', '15'])
            ->and(siteWordsOf('entry_search_words', 1, $post->id)['en'])->toHaveKey('btnmt')
            ->and(ldFound('nd cp'))->toBe([]);
    });
    $this->artisan('search:words', ['--site' => 1])->expectsOutputToContain('corrected 0.')->assertSuccessful();

    // the facts removed: the number's words go with them
    app(Tenancy::class)->enter(1, function (): void {
        LegalDocumentDetail::query()->firstOrFail()->delete();
        $id = Entry::query()->whereHas('translations', fn ($q) => $q->where('title', 'Quy định mới hơn'))->value('id');
        expect(siteWordsOf('entry_search_words', 1, (int) $id)['vi'])->not->toHaveKey('btnmt');
    });
    $this->artisan('search:words', ['--site' => 1])->expectsOutputToContain('corrected 0.')->assertSuccessful();
});

it('hides the section while the plan leaves it out, keeps its documents, and shows them again once it is back', function (): void {
    ldSwitch(1, true);
    [$owner, $post] = app(Tenancy::class)->enter(1, function (): array {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Nghị quyết');
        ldSave($post, ldData('05/NQ-HĐND', '2026-04-04', 'HĐND tỉnh'), $editor);

        return [$editor, $post];
    });
    $sectionKeys = fn (): array => app(Tenancy::class)->enter(1, fn (): array => array_map(
        static fn (NavItem $item): string => $item->key,
        (new AdminNav)->items($owner),
    ));

    expect($sectionKeys())->toContain(LegalDocumentSection::KEY);

    ldSwitch(1, false);
    expect($sectionKeys())->not->toContain(LegalDocumentSection::KEY)
        ->and(app(Tenancy::class)->enter(1, fn (): bool => app(LegalDocumentSection::class)->enabled()))->toBeFalse();
    app(Tenancy::class)->enter(1, function () use ($owner, $post): void {
        expect(ldRejection(fn () => ldSave($post, ldData('06/NQ-HĐND', '2026-04-04', 'HĐND tỉnh'), $owner)))->toBe('off')
            ->and(LegalDocumentDetail::query()->pluck('doc_number')->all())->toBe(['05/NQ-HĐND'])
            ->and(siteWordsOf('entry_search_words', 1, $post->id)['vi'])->toHaveKey('hdnd');
    });

    // the registry default for a website with no plan and no value of its own: off
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', LegalDocumentSection::FEATURE)->delete();
    expect($sectionKeys())->not->toContain(LegalDocumentSection::KEY);

    ldSwitch(1, true);
    expect($sectionKeys())->toContain(LegalDocumentSection::KEY)
        ->and(app(Tenancy::class)->enter(1, fn (): array => app(LegalDocumentList::class)->page('vi')['rows']->pluck('doc_number')->all()))->toBe(['05/NQ-HĐND']);
});

it('keeps the facts of a post in the Trash and drops them with a post purged for good', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Chỉ thị');
        ldSave($post, ldData('01/CT-TTg'), $editor);

        $post->delete();
        expect(LegalDocumentDetail::query()->whereKey($post->id)->exists())->toBeTrue()
            ->and(app(LegalDocumentList::class)->page('vi')['rows'])->toHaveCount(0);

        $post->restore();
        expect(app(LegalDocumentList::class)->page('vi')['rows'])->toHaveCount(1);

        $post->forceDelete();
        expect(DB::table('legal_document_details')->count())->toBe(0)
            ->and(DB::table('entry_search_words')->where('entry_id', $post->id)->count())->toBe(0);
    });
});

it('pages the list newest first by keyset in a fixed number of queries, filtered by issuer and year', function (): void {
    ldSwitch(1, true);
    $posts = app(Tenancy::class)->enter(1, function (): array {
        $editor = ldEditor();
        $category = ldSection();
        $posts = [];
        foreach ([
            ['10/2026/NĐ-CP', '2026-03-01', 'Chính phủ'],
            ['11/2026/NĐ-CP', '2026-03-01', 'Chính phủ'],
            ['05/2026/TT-BXD', '2026-05-20', 'Bộ Xây dựng'],
            ['90/2025/NĐ-CP', '2025-12-30', 'Chính phủ'],
            ['01/2025/QĐ-UBND', '2025-01-05', 'UBND tỉnh'],
        ] as [$number, $issued, $issuer]) {
            $post = ldPost($category, "Văn bản {$number}");
            ldSave($post, ldData($number, $issued, $issuer), $editor);
            $posts[$number] = $post;
        }

        return $posts;
    });
    // newest first; on the same day, the earlier post first (the index's order)
    $expected = ['05/2026/TT-BXD', '10/2026/NĐ-CP', '11/2026/NĐ-CP', '90/2025/NĐ-CP', '01/2025/QĐ-UBND'];

    app(Tenancy::class)->enter(1, function () use ($expected, $posts): void {
        $list = app(LegalDocumentList::class);
        $page = null;
        $first = countQueries(function () use ($list, &$page): void {
            $page = $list->page('vi', limit: 2);
            foreach ($page['rows'] as $row) {
                expect($row->entry?->translations->first()?->title)->toStartWith('Văn bản');   // loaded, no query
            }
        });
        expect($first)->toBeLessThanOrEqual(3)
            ->and($page['rows']->pluck('doc_number')->all())->toBe(array_slice($expected, 0, 2))
            ->and($page['cursor'])->toBe($posts['10/2026/NĐ-CP']->ulid);

        $second = countQueries(function () use ($list, &$page): void {
            $page = $list->page('vi', after: $page['cursor'], limit: 2);
            foreach ($page['rows'] as $row) {
                expect($row->entry?->translations->first()?->title)->toStartWith('Văn bản');
            }
        });
        expect($second)->toBeLessThanOrEqual(4)
            ->and($page['rows']->pluck('doc_number')->all())->toBe(array_slice($expected, 2, 2));

        $last = $list->page('vi', after: $page['cursor'], limit: 2);
        expect($last['rows']->pluck('doc_number')->all())->toBe(array_slice($expected, 4))
            ->and($last['cursor'])->toBeNull();

        // a whole page costs no more than two rows
        expect(countQueries(fn () => $list->page('vi', limit: 5)['rows']->each(fn (LegalDocumentDetail $row) => $row->entry?->translations->first()?->title)))->toBeLessThanOrEqual(3);

        // filters: issuer as stored, year issued; an unknown cursor or year gives nothing
        expect($list->page('vi', issuer: 'Chính phủ')['rows']->pluck('doc_number')->all())->toBe(['10/2026/NĐ-CP', '11/2026/NĐ-CP', '90/2025/NĐ-CP'])
            ->and($list->page('vi', year: 2025)['rows']->pluck('doc_number')->all())->toBe(['90/2025/NĐ-CP', '01/2025/QĐ-UBND'])
            ->and($list->page('vi', issuer: 'Chính phủ', year: 2026, limit: 1)['cursor'])->toBe($posts['10/2026/NĐ-CP']->ulid)
            ->and($list->page('vi', after: '01JUNKNOWNCURSOR0000000000')['rows'])->toHaveCount(0)
            ->and($list->page('vi', year: 0)['rows'])->toHaveCount(0)
            ->and($list->issuers())->toBe(['Bộ Xây dựng', 'Chính phủ', 'UBND tỉnh']);
    });

    // another website's list is its own
    expect(app(Tenancy::class)->enter(2, fn (): int => app(LegalDocumentList::class)->page('vi')['rows']->count()))->toBe(0);
});

it('keeps one spelling per issuer, case ignored: one suggestion, and the filter finds every post under either spelling', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        $first = ldPost($category, 'Thông tư 1');
        $second = ldPost($category, 'Thông tư 2');
        ldSave($first, ldData('01/2026/TT-BTC', '2026-02-01', 'Bộ Tài chính'), $editor);
        ldSave($second, ldData('02/2026/TT-BTC', '2026-03-01', ' BỘ  TÀI CHÍNH '), $editor);

        // the second is stored as the website already spells the issuer
        expect(LegalDocumentDetail::query()->whereKey($second->id)->value('issuer'))->toBe('Bộ Tài chính');

        // a second spelling stored anyway (two first saves at once) is still one issuer
        $third = ldPost($category, 'Thông tư 3');
        DB::table('legal_document_details')->insert([
            'entry_id' => $third->id, 'site_id' => 1, 'doc_number' => '03/2026/TT-BTC', 'issued_on' => '2026-01-15',
            'issuer' => 'BỘ TÀI CHÍNH', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['Đài Truyền hình', 'Dự án ODA'] as $i => $issuer) {
            ldSave(ldPost($category, "Văn bản {$i}"), ldData("0{$i}/QĐ", '2025-06-01', $issuer), $editor);
        }

        $list = app(LegalDocumentList::class);
        // one suggestion per issuer, in Vietnamese alphabetical order (D before Đ)
        expect($list->issuers())->toBe(['Bộ Tài chính', 'Dự án ODA', 'Đài Truyền hình']);
        foreach (['Bộ Tài chính', 'BỘ TÀI CHÍNH', '  bộ   tài chính '] as $typed) {
            expect($list->page('vi', issuer: $typed)['rows']->pluck('doc_number')->all())
                ->toBe(['02/2026/TT-BTC', '01/2026/TT-BTC', '03/2026/TT-BTC']);
        }

        // the only post naming an issuer may still correct its capitals
        $only = ldPost($category, 'Quyết định');
        ldSave($only, ldData('9/QĐ-UBND', '2026-05-01', 'ubnd xã'), $editor);
        ldSave($only, ldData('9/QĐ-UBND', '2026-05-01', 'UBND xã'), $editor);
        expect(LegalDocumentDetail::query()->whereKey($only->id)->value('issuer'))->toBe('UBND xã');
    });
});

it('reads the post\'s categories again under the lock, so a post moved out of the section meanwhile is refused', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Công văn');
        $post->load('taxonomies');
        expect($post->primaryCategory()?->id)->not->toBeNull();

        $elsewhere = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $elsewhere->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc-ld']);
        Entry::query()->findOrFail($post->id)->assignCategories([$elsewhere->id]);

        expect(ldRejection(fn () => ldSave($post, ldData('12/CV'), $editor)))->toBe('not_in_section')
            ->and(LegalDocumentDetail::query()->count())->toBe(0);
    });
});

it('opens the section\'s list from an address only while the plan includes it', function (): void {
    ldSwitch(1, false);
    [$editor, $post] = app(Tenancy::class)->enter(1, function (): array {
        $editor = ldEditor();

        return [$editor, ldPost(ldSection(), 'Nghị định riêng')];
    });

    $open = fn () => app(Tenancy::class)->enter(1, fn () => Livewire::withQueryParams(['section' => LegalDocumentSection::KEY])
        ->actingAs($editor)->test(Index::class));

    // off: the address opens what a section the website does not have opens (the pages list)
    $open()->assertSet('entryType', 'page')->assertSet('viewKey', 'entries.page')->assertDontSee('Nghị định riêng');
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(LegalDocumentSection::class)->hides(LegalDocumentSection::KEY)))->toBeTrue();

    ldSwitch(1, true);
    $open()->assertSet('entryType', 'post')->assertSet('viewKey', 'entries.post.'.LegalDocumentSection::KEY)->assertSee('Nghị định riêng');
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(LegalDocumentSection::class)->hides(LegalDocumentSection::KEY)))->toBeFalse();
});

it('keeps an unfinished draft, an empty text as nothing, and a partly expired document', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $draft = ldPost(ldSection(), 'Văn bản đang soạn');
        $draft->update(['status' => 'draft']);

        $row = ldSave($draft, ldData('  ', null, ''), $editor)->refresh();
        expect([$row->doc_number, $row->issued_on, $row->issuer, $row->year(), $row->inForceFrom()])->toBe([null, null, null, null, null])
            ->and($row->notYetInForce())->toBeFalse();

        // two drafts with the same number and no day issued do not clash; runs of spaces become one
        $twin = ldPost(Taxonomy::query()->firstOrFail(), 'Văn bản thứ hai');
        $twin->update(['status' => 'draft']);
        ldSave($twin, ldData('QĐ   15/2026', null, null), $editor);
        $row = ldSave($draft, ldData(" QĐ \t 15/2026 ", null, null), $editor)->refresh();
        expect($row->doc_number)->toBe('QĐ 15/2026')
            ->and(LegalDocumentDetail::query()->count())->toBe(2);

        $row = ldSave($draft, ldData('QĐ 15/2026', '2026-03-01', 'Bộ  Tài chính', '2026-01-01', LegalDocumentValidity::Partial), $editor)->refresh();
        expect($row->validity)->toBe(LegalDocumentValidity::Partial)
            ->and($row->issuer)->toBe('Bộ Tài chính')
            ->and($row->inForceFrom()?->toDateString())->toBe('2026-01-01');   // retroactive
    });
});

it('refuses a day issued after today and reads "not yet in force" from the day in force, both in the website\'s time zone', function (): void {
    ldSwitch(1, true);
    // 18:00 UTC is already the next day in Vietnam
    $this->travelTo(CarbonImmutable::parse('2026-03-01 18:00:00', 'UTC'));
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Văn bản mới');

        expect(ldRejection(fn () => ldSave($post, ldData('1/2026', '2026-03-03'), $editor)))->toBe('issued_in_future')
            ->and(LegalDocumentDetail::query()->count())->toBe(0)
            ->and(ldRejection(fn () => ldSave($post, ldData('1/2026', '2026-03-02', effective: '2026-03-03'), $editor)))->toBeNull();
        $row = LegalDocumentDetail::query()->firstOrFail();
        expect($row->notYetInForce())->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-03-02 17:00:00', 'UTC'));   // midnight there
        expect($row->notYetInForce())->toBeFalse();
    });
});

it('checks for a duplicate on a draft too, and says when the other document is in the Trash', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        $first = ldPost($category, 'Văn bản đầu');
        ldSave($first, ldData('15/2026/NĐ-CP'), $editor);
        $draft = ldPost($category, 'Bản nháp');
        $draft->update(['status' => 'draft']);

        $clash = ldDuplicate(fn () => ldSave($draft, ldData('15/2026/nđ-cp'), $editor));
        app()->setLocale('vi');
        expect($clash?->otherEntryUlid)->toBe($first->ulid)
            ->and($clash?->otherInTrash)->toBeFalse()
            ->and($clash?->userMessage())->toContain('15/2026/nđ-cp')->toContain('Chính phủ')->toContain('2026')->not->toContain('Thùng rác');

        $first->delete();
        $clash = ldDuplicate(fn () => ldSave($draft, ldData('15/2026/NĐ-CP'), $editor));
        expect($clash?->otherEntryUlid)->toBe($first->ulid)
            ->and($clash?->otherInTrash)->toBeTrue()
            ->and($clash?->userMessage())->toContain('đang ở Thùng rác');
    });
});

it('pages across the drafts with no day issued, each document once', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        foreach ([['1', '2026-03-01'], ['2', null], ['3', '2026-05-01'], ['4', null], ['5', null], ['6', '2026-03-01']] as [$number, $issued]) {
            $post = ldPost($category, "Văn bản {$number}");
            $post->update(['status' => 'draft']);
            ldSave($post, ldData($number, $issued, $number === '5' ? null : 'Chính phủ'), $editor);
        }
        $list = app(LegalDocumentList::class);
        $walk = function (int $limit, ?string $issuer = null) use ($list): array {
            $seen = [];
            $after = null;
            do {
                $page = $list->page('vi', issuer: $issuer, after: $after, limit: $limit);
                $seen = [...$seen, ...$page['rows']->pluck('doc_number')->all()];
                $after = $page['cursor'];
            } while ($after !== null && count($seen) < 20);

            return $seen;
        };

        foreach ([1, 2, 3, 4, 10] as $limit) {
            expect($walk($limit))->toBe(['2', '4', '5', '3', '1', '6'])
                ->and($walk($limit, 'chính phủ'))->toBe(['2', '4', '3', '1', '6']);
        }
        expect($list->page('vi', year: 2026)['rows'])->toHaveCount(3)
            ->and($list->issuers())->toBe(['Chính phủ']);
    });
});

it('finds a document by any part of its number, with or without the type word', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        $decision = ldPost($category, 'Quy chế làm việc');
        $circular = ldPost($category, 'Hướng dẫn thủ tục');
        ldSave($decision, ldData('15/2026/QĐ-UBND', '2026-03-01', 'UBND tỉnh'), $editor);
        ldSave($circular, ldData('08/2026/TT-BTC', '2026-03-02', 'Bộ Tài chính'), $editor);

        foreach (['15/2026', 'QĐ 15/2026', 'qd 15/2026', '15/2026/QĐ-UBND', 'qđ-ubnd', 'ubnd 15'] as $typed) {
            expect(ldFound($typed))->toBe([$decision->id], $typed);
        }
        expect(ldFound('08/2026'))->toBe([$circular->id])
            ->and(ldFound('TT-BTC'))->toBe([$circular->id])
            ->and(ldFound('15/2027'))->toBe([]);
    });
});

it('writes no facts onto a scheduled post for a member who may not publish it', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $post = ldPost(ldSection(), 'Quyết định hẹn giờ');
        $post->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);
        $publisher = User::factory()->create();
        grantRole($publisher, 'ld-publisher', ['entries.view', 'entries.edit.any', 'entries.publish']);

        expect(fn () => ldSave($post, ldData('01/QĐ'), ldEditor()))->toThrow(AuthorizationException::class, __('entries.err_scheduled_later'))
            ->and(LegalDocumentDetail::query()->find($post->id))->toBeNull();

        ldSave($post, ldData('01/QĐ'), $publisher->fresh());
        expect(LegalDocumentDetail::query()->find($post->id)?->doc_number)->toBe('01/QĐ');
    });
});
