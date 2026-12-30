<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\NavItem;
use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchHit as AdminHit;
use App\Modules\Admin\Support\Search\SearchQuery;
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
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Provisioning\ContentPack\Backup;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Search\SearchHit;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The «Văn bản» section's documents (legal_document_details beside a post): number, day issued, day in
 * force, issuer and status, written through SaveLegalDocument only while the website's plan includes the
 * section (`sections.legal_documents`). Each website sees and writes only its own; a number is unique per
 * issuer and year, case ignored; the number is found by the website's and the admin's search with or
 * without accents; its files are library files of the website, in order, the first the main one; the list
 * pages newest first (drafts with no day last) by keyset in a fixed number of queries, filtered by issuer,
 * year, state and category; the section is hidden while off,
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
        // three for the page, seven for the section's categories (two levels of them)
        expect($first)->toBeLessThanOrEqual(10)
            ->and($page['rows']->pluck('doc_number')->all())->toBe(array_slice($expected, 0, 2))
            ->and($page['cursor'])->toBe($posts['10/2026/NĐ-CP']->ulid);

        $second = countQueries(function () use ($list, &$page): void {
            $page = $list->page('vi', after: $page['cursor'], limit: 2);
            foreach ($page['rows'] as $row) {
                expect($row->entry?->translations->first()?->title)->toStartWith('Văn bản');
            }
        });
        expect($second)->toBeLessThanOrEqual(11)
            ->and($page['rows']->pluck('doc_number')->all())->toBe(array_slice($expected, 2, 2));

        $last = $list->page('vi', after: $page['cursor'], limit: 2);
        expect($last['rows']->pluck('doc_number')->all())->toBe(array_slice($expected, 4))
            ->and($last['cursor'])->toBeNull();

        // a whole page costs no more than two rows; one more query once the dated documents run out on it
        $titles = fn (int $limit): Closure => fn () => $list->page('vi', limit: $limit)['rows']->each(fn (LegalDocumentDetail $row) => $row->entry?->translations->first()?->title);
        expect(countQueries($titles(4)))->toBe($first)
            ->and(countQueries($titles(5)))->toBe($first + 1);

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
            expect($walk($limit))->toBe(['3', '1', '6', '2', '4', '5'])
                ->and($walk($limit, 'chính phủ'))->toBe(['3', '1', '6', '2', '4']);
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

/** A library file of the current website. */
function ldFile(string $slug, string $mime = 'application/pdf', int $size = 1024): Media
{
    return Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', app(CurrentSite::class)->id().$slug),
        'storage_key' => 's'.app(CurrentSite::class)->id()."/library/{$slug}-abcdef123456.bin", 'disk' => 'r2',
        'original_filename' => "{$slug}.pdf", 'mime' => $mime, 'size' => $size,
    ]);
}

/** @param  list<Media>  $files */
function ldAttach(Entry $entry, array $files, User $actor): void
{
    app(LegalDocumentFiles::class)->sync($entry, array_map(static fn (Media $media): string => $media->ulid, $files), $actor);
}

/** @return list<string> the names of the post's document files as read */
function ldNames(Entry $entry): array
{
    return array_column(app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id] ?? [], 'name');
}

it('changes no file of a scheduled post for a member who may not publish it', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $post = ldPost(ldSection(), 'Quyết định hẹn giờ có tệp');
        $before = ldFile('ban-duyet');
        ldAttach($post, [$before], ldEditor());
        $post->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);
        $publisher = User::factory()->create();
        grantRole($publisher, 'ld-file-publisher', ['entries.view', 'entries.edit.any', 'entries.publish']);

        expect(fn () => ldAttach($post, [ldFile('ban-khac')], ldEditor()))->toThrow(AuthorizationException::class, __('entries.err_scheduled_later'))
            ->and(fn () => ldAttach($post, [], ldEditor()))->toThrow(AuthorizationException::class, __('entries.err_scheduled_later'))
            ->and(app(LegalDocumentFiles::class)->of([$post->id])[$post->id][0]['ulid'])->toBe($before->ulid);

        ldAttach($post, [], $publisher->fresh());
        expect(app(LegalDocumentFiles::class)->of([$post->id]))->toBe([]);
    });
});

/** @return list<array{media_id: int|null, sort_order: int}> the post's stored document rows */
function ldRows(Entry $entry): array
{
    return Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $entry->id)
        ->where('collection', LegalDocumentFiles::COLLECTION)->orderBy('sort_order')->get(['media_id', 'sort_order'])
        ->map(static fn (Mediable $row): array => ['media_id' => $row->media_id, 'sort_order' => $row->sort_order])->all();
}

/** When the file was put on its one post. */
function ldAttachedAt(Media $file): int
{
    return (int) Mediable::query()->where('media_id', $file->id)->sole()->created_at?->getTimestamp();
}

it('writes a document\'s whole ordered file list: add, reorder, remove, and nothing when unchanged', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Quyết định');
        [$main, $annex, $scan] = [ldFile('chinh'), ldFile('phu-luc', 'image/png'), ldFile('ban-quet', 'image/webp', 10 * 1024 * 1024)];

        ldAttach($post, [$main, $annex], $editor);
        expect(app(LegalDocumentFiles::class)->of([$post->id])[$post->id])->toBe([
            ['ulid' => $main->ulid, 'name' => 'chinh.pdf', 'mime' => 'application/pdf', 'size' => 1024, 'key' => $main->storage_key, 'hash' => $main->hash, 'attached' => ldAttachedAt($main), 'width' => $main->width, 'height' => $main->height, 'alt' => []],
            ['ulid' => $annex->ulid, 'name' => 'phu-luc.pdf', 'mime' => 'image/png', 'size' => 1024, 'key' => $annex->storage_key, 'hash' => $annex->hash, 'attached' => ldAttachedAt($annex), 'width' => $annex->width, 'height' => $annex->height, 'alt' => []],
        ])->and(Mediable::query()->where('collection', LegalDocumentFiles::COLLECTION)->pluck('site_id')->all())->toBe([1, 1]);

        ldAttach($post, [$annex, $scan, $main], $editor);   // the annex made the main file, one added
        expect(ldRows($post))->toBe([
            ['media_id' => $annex->id, 'sort_order' => 0],
            ['media_id' => $scan->id, 'sort_order' => 1],
            ['media_id' => $main->id, 'sort_order' => 2],
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        ldAttach($post, [$annex, $scan, $main], $editor);
        $writes = preg_grep('/^\s*(insert|update|delete)\b/i', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        expect($writes)->toBe([]);

        ldAttach($post, [$scan], $editor);
        expect(ldRows($post))->toBe([['media_id' => $scan->id, 'sort_order' => 0]]);
        ldAttach($post, [], $editor);
        expect(ldRows($post))->toBe([])->and(ldNames($post))->toBe([]);
    });
});

it('refuses the whole list for one file it does not take, and keeps what was there', function (): void {
    ldSwitch(1, true);
    ldSwitch(2, true);
    $theirs = app(Tenancy::class)->enter(2, fn (): Media => ldFile('cua-ho'));
    app(Tenancy::class)->enter(1, function () use ($theirs): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Nghị định');
        $good = ldFile('tot');
        ldAttach($post, [$good], $editor);
        $trashed = ldFile('da-xoa');
        $trashed->delete();
        $many = array_map(static fn (int $i): Media => ldFile("tep-{$i}"), range(1, 21));

        foreach ([
            'file_missing' => [[$good, $theirs], [$good, $trashed]],
            'file_type' => [[$good, ldFile('anh-dong', 'image/gif')], [ldFile('hinh-ve', 'image/svg+xml')]],
            'file_size' => [[$good, ldFile('qua-lon', size: 10 * 1024 * 1024 + 1)]],
            'file_twice' => [[$good, $good]],
            'too_many_files' => [$many],
        ] as $reason => $lists) {
            foreach ($lists as $list) {
                expect(ldRejection(fn () => ldAttach($post, $list, $editor)))->toBe($reason);
            }
        }
        expect(ldRows($post))->toBe([['media_id' => $good->id, 'sort_order' => 0]]);

        ldAttach($post, array_slice($many, 0, 20), $editor);
        expect(ldNames($post))->toHaveCount(20);
    });
});

it('does not judge a file the document already has again, and holds the files it names until it is done', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Công văn');
        [$scan, $annex] = [ldFile('ban-quet', 'image/jpeg'), ldFile('phu-luc')];
        ldAttach($post, [$scan, $annex], $editor);

        // the library put a picture of another type in the scan's place
        $scan->update(['mime' => 'image/gif', 'size' => LegalDocumentFiles::MAX_BYTES + 1]);
        ldAttach($post, [$scan, $annex], $editor);

        DB::flushQueryLog();
        DB::enableQueryLog();
        ldAttach($post, [$annex, $scan], $editor);
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        expect(ldRows($post))->toBe([['media_id' => $annex->id, 'sort_order' => 0], ['media_id' => $scan->id, 'sort_order' => 1]])
            ->and($log->filter(fn (string $sql): bool => str_contains($sql, 'from "media"') && str_ends_with($sql, 'for key share')))->toHaveCount(1);

        // taken off, it is a new file like any other
        ldAttach($post, [$annex], $editor);
        expect(ldRejection(fn () => ldAttach($post, [$annex, $scan], $editor)))->toBe('file_type');
    });
});

it('lists a document only while its post is filed under the section', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $type = ldSection();
        [$stays, $moves] = [ldPost($type, 'Ở lại'), ldPost($type, 'Chuyển đi')];
        ldSave($stays, ldData('01/2026/QĐ-UBND'), $editor);
        ldSave($moves, ldData('02/2026/QĐ-UBND'), $editor);
        $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc-ds']);
        $numbers = static fn (?int $category = null): array => app(LegalDocumentList::class)->page('vi', category: $category)['rows']->pluck('doc_number')->all();

        $moves->assignCategories([$news->id, $type->id]);   // the main category decides, not a further one
        expect($numbers())->toBe(['01/2026/QĐ-UBND'])
            ->and($numbers($news->id))->toBe([]);

        $moves->assignCategories([$type->id]);
        expect($numbers())->toBe(['01/2026/QĐ-UBND', '02/2026/QĐ-UBND']);
    });
});

it('writes files only for a member who may change a post of the section, with the section on, on the post\'s own website', function (): void {
    ldSwitch(1, true);
    ldSwitch(2, true);
    [$theirPost, $theirEditor] = app(Tenancy::class)->enter(2, function (): array {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Của họ');
        ldAttach($post, [ldFile('cua-ho')], $editor);

        return [$post, $editor];
    });
    app(Tenancy::class)->enter(1, function () use ($theirPost, $theirEditor): void {
        $editor = ldEditor();
        $viewer = User::factory()->create();
        grantRole($viewer, 'ld-viewer', ['entries.view']);
        $post = ldPost(ldSection(), 'Của ta');
        $file = ldFile('cua-ta');

        expect(fn () => ldAttach($post, [$file], $viewer->fresh()))->toThrow(AuthorizationException::class)
            ->and(fn () => ldAttach($theirPost, [$file], $theirEditor))->toThrow(ModelNotFoundException::class)
            ->and(ldRejection(fn () => ldAttach(ldPost(null, 'Ngoài mục'), [$file], $editor)))->toBe('not_in_section')
            ->and(app(LegalDocumentFiles::class)->of([$theirPost->id]))->toBe([])
            ->and(ldRows($theirPost))->toBe([])
            ->and(ldRows($post))->toBe([]);

        ldSwitch(1, false);
        app()->forgetScopedInstances();
        expect(ldRejection(fn () => ldAttach($post, [$file], $editor)))->toBe('off');
    });
});

it('leaves a file in the Trash out, drops it for good with the file, and keeps the rows through a move out of the section', function (): void {
    Storage::fake('r2');
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $section = ldSection();
        $post = ldPost($section, 'Thông tư');
        [$main, $annex] = [ldFile('chinh'), ldFile('phu-luc')];
        ldAttach($post, [$main, $annex], $editor);

        $main->delete();
        expect(ldNames($post))->toBe(['phu-luc.pdf']);
        ldAttach($post, [$annex], $editor);   // what the screen shows, saved: nothing changes
        expect(ldRows($post))->toHaveCount(2);
        $main->restore();
        expect(ldNames($post))->toBe(['chinh.pdf', 'phu-luc.pdf']);

        $elsewhere = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $elsewhere->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc-ld']);
        $post->assignCategories([$elsewhere->id]);
        expect(ldRows($post))->toHaveCount(2)
            ->and(app(MediaUsageLocator::class)->countsFor([$main]))->toBe([$main->id => 1]);   // still its file
        $post->assignCategories([$section->id]);
        expect(ldNames($post))->toBe(['chinh.pdf', 'phu-luc.pdf']);

        // the content pack's copy of a post's rows, kept before a load writes it, holds them
        $backup = new Backup(app(CurrentSite::class));
        $saved = (new ReflectionMethod($backup, 'entryRows'))->invoke($backup, $post->id);
        expect(array_column($saved['mediables'], 'collection'))->toBe([LegalDocumentFiles::COLLECTION, LegalDocumentFiles::COLLECTION]);

        $main->delete();
        $main->forceDelete();
        expect(ldRows($post))->toBe([['media_id' => $annex->id, 'sort_order' => 1]])
            ->and(ldNames($post))->toBe(['phu-luc.pdf']);

        $post->delete();
        expect(ldRows($post))->toHaveCount(1);
        $post->forceDelete();
        expect(DB::table('mediables')->count())->toBe(0);
    });
});

it('reads the files of one document or a page of them in one query', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $category = ldSection();
        $file = ldFile('chung');
        $ids = [];
        foreach (range(1, 20) as $i) {
            $post = ldPost($category, "Văn bản {$i}");
            ldAttach($post, [$file, ldFile("phu-luc-{$i}")], $editor);
            $ids[] = $post->id;
        }
        $files = app(LegalDocumentFiles::class);

        expect(countQueries(fn () => $files->of([$ids[0]])))->toBe(1)
            ->and(countQueries(fn () => $files->of($ids)))->toBe(1)
            ->and($files->of($ids))->toHaveCount(20)
            ->and(array_column($files->of($ids)[$ids[19]], 'name'))->toBe(['chung.pdf', 'phu-luc-20.pdf']);
    });
});

it('counts a document\'s file as used by its post: one place, the same on the tile, in the filter and in the drawer', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Nghị quyết');
        [$only, $both, $unused] = [ldFile('chi-van-ban'), ldFile('ca-hai', 'image/png'), ldFile('khong-dung')];
        ldAttach($post, [$only, $both], $editor);
        Mediable::query()->create(['media_id' => $both->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id, 'collection' => BlockMediaUsage::COLLECTION]);
        $locator = app(MediaUsageLocator::class);
        $ids = static function (bool $used, bool $live) use ($locator): array {
            $query = Media::query()->orderBy('id');
            $locator->constrain($query, $used, liveOwners: $live);

            return $query->pluck('id')->all();
        };

        expect($locator->countsFor([$only, $both, $unused]))->toBe([$only->id => 1, $both->id => 1, $unused->id => 0]);
        foreach ([$only, $both] as $file) {
            $places = $locator->placesOf($file, 'vi');
            expect($places['total'])->toBe(1)
                ->and($locator->usagesFor($file, 'vi'))->toBe($places['listed'])
                ->and(array_column($places['listed'], 'role'))->toBe(['content'])
                ->and($places['listed'][0]['kind'])->toBe('post')
                ->and($places['listed'][0]['label'])->toBe('Nghị quyết')
                ->and($places['listed'][0]['url'])->toBe(route('admin.entries.edit', ['ulid' => $post->ulid]));
        }
        foreach ([true, false] as $live) {
            expect($ids(true, $live))->toBe([$only->id, $both->id])->and($ids(false, $live))->toBe([$unused->id]);
        }

        // a post in the Trash no longer counts as a use, yet still keeps its file from an own-files delete
        $post->delete();
        expect($locator->countsFor([$only]))->toBe([$only->id => 0])
            ->and($ids(true, true))->toBe([])
            ->and($ids(true, false))->toBe([$only->id, $both->id]);
    });
});

it('filters the list by state and by category, with the dated documents first and the drafts with no day last', function (): void {
    ldSwitch(1, true);
    // 18:00 UTC is already 2 March in Vietnam
    $this->travelTo(CarbonImmutable::parse('2026-03-01 18:00:00', 'UTC'));
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $type = ldSection();
        $child = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $type->id]);
        $child->translations()->create(['locale' => 'vi', 'name' => 'Loại con', 'slug' => 'loai-con']);
        $other = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1, 'parent_id' => $type->parent_id]);
        $other->translations()->create(['locale' => 'vi', 'name' => 'Loại khác', 'slug' => 'loai-khac']);

        foreach ([
            ['today', $type, ldData('today', '2026-02-01', effective: '2026-03-02')],
            ['later', $child, ldData('later', '2026-02-02', effective: '2026-03-03')],
            ['nothing', $other, ldData('nothing', null)],
            ['draft-later', $child, ldData('draft-later', null, effective: '2026-04-01')],
            ['partial', $type, ldData('partial', '2026-01-01', effective: '2026-05-01', validity: LegalDocumentValidity::Partial)],
            ['expired', $other, ldData('expired', '2025-01-01', validity: LegalDocumentValidity::Expired)],
        ] as [$title, $category, $data]) {
            $post = ldPost($category, $title);
            $post->update(['status' => 'draft']);
            ldSave($post, $data, $editor);
        }
        $list = app(LegalDocumentList::class);
        $walk = static function (?string $state = null, ?int $category = null) use ($list): array {
            $seen = [];
            $after = null;
            do {
                $page = $list->page('vi', after: $after, limit: 1, state: $state, category: $category);
                $seen = [...$seen, ...$page['rows']->pluck('doc_number')->all()];
                $after = $page['cursor'];
            } while ($after !== null && count($seen) < 20);

            return $seen;
        };

        expect($walk())->toBe(['later', 'today', 'partial', 'expired', 'nothing', 'draft-later'])
            ->and($walk('in_force'))->toBe(['today', 'nothing'])
            ->and($walk('not_yet'))->toBe(['later', 'draft-later'])
            ->and($walk('partial'))->toBe(['partial'])
            ->and($walk('expired'))->toBe(['expired'])
            ->and($walk('unknown'))->toBe([])
            ->and($walk(category: $type->id))->toBe(['later', 'today', 'partial', 'draft-later'])
            ->and($walk(category: $child->id))->toBe(['later', 'draft-later'])
            ->and($walk('not_yet', $other->id))->toBe([]);

        foreach (LegalDocumentDetail::query()->get() as $row) {
            expect($row->notYetInForce())->toBe(in_array($row->doc_number, ['later', 'draft-later'], true), (string) $row->doc_number);
        }
    });
});

it('has a sentence in every language for each reason a file list is refused', function (): void {
    foreach (['vi', 'en', 'zh', 'ja'] as $locale) {
        foreach (['file_missing', 'file_type', 'file_size', 'file_twice', 'too_many_files'] as $reason) {
            expect(trans()->hasForLocale("legal_documents.{$reason}", $locale))->toBeTrue("{$locale} {$reason}");
        }
    }
});

it('finds a document numbered with the issuer\'s letters, on the website and in the admin search', function (): void {
    ldSwitch(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldEditor();
        $post = ldPost(ldSection(), 'Quy chế phối hợp');
        ldSave($post, ldData('15/2026/QĐ-TP'), $editor);
        $this->actingAs($editor);

        foreach (['15/2026', '15/2026/QĐ-TP', 'qd tp', 'QĐ-TP'] as $typed) {
            $admin = [];
            foreach (app(AdminSearch::class)->overview(SearchQuery::from($typed), $editor) as $group) {
                $admin = [...$admin, ...array_map(static fn (AdminHit $hit): string => $hit->title, $group->hits)];
            }
            expect(ldFound($typed))->toBe([$post->id], $typed)
                ->and($admin)->toContain('Quy chế phối hợp');
        }
    });
});
