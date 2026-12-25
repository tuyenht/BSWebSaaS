<?php

use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Support\Entries\EntryListFilter;
use App\Modules\Admin\Support\Entries\EntryListQuery;
use App\Modules\Admin\Support\Entries\LegalDocumentFilter;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\LegalDocumentList;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The «Văn bản» section's list in the admin: ordered by the day issued, filtered by the facts of the
 * documents, searched by number, and every other list left as it was.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->withoutMiddleware(PreventRequestForgery::class);
    foreach ([1, 2] as $site) {
        ldlSwitch($site, true);
        app(Tenancy::class)->enter($site, fn (): bool => app(OpenLegalDocumentSection::class)->handle());
    }
});

function ldlSwitch(int $siteId, bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

function ldlEditor(): User
{
    $user = User::factory()->create();
    grantRole($user, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any']);

    return $user->fresh();
}

function ldlKind(string $name): Taxonomy
{
    $root = ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail()->taxonomy_id;

    return Taxonomy::query()->where('parent_id', $root)
        ->whereHas('translations', fn ($t) => $t->where('locale', 'vi')->where('name', $name))->firstOrFail();
}

/** A draft of the section; its facts are saved unless $number, $issued and $issuer are all null. */
function ldlDoc(User $user, string $title, string $kind, ?string $number, ?string $issued, ?string $issuer, ?string $effective = null, LegalDocumentValidity $validity = LegalDocumentValidity::InForce): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'vb-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => []]]);
    $entry->assignCategories([ldlKind($kind)->id]);
    if ($number !== null || $issued !== null || $issuer !== null) {
        app(SaveLegalDocument::class)->handle($entry->fresh(), new LegalDocumentData($number, $issued === null ? null : CarbonImmutable::parse($issued), $issuer,
            $effective === null ? null : CarbonImmutable::parse($effective), $validity), $user);
    }

    return $entry;
}

/** @return list<string> the titles the list shows, in its order */
function ldlTitles(mixed $test): array
{
    return array_values(array_map(static fn (array $row): string => $row['entry']->translations->first()->title, $test->viewData('rows')->items()));
}

/** Four documents and a post with no facts. */
function ldlSeed(User $user): void
{
    ldlDoc($user, 'Mua sắm vật tư', 'Quyết định', '15/2026/QĐ-TP', '2026-03-01', 'UBND Thành phố', '2099-01-01');
    ldlDoc($user, 'Đào tạo an toàn', 'Kế hoạch', '7/2025/KH-CT', '2025-06-10', 'Công ty Mẫu', null, LegalDocumentValidity::Expired);
    ldlDoc($user, 'Bản nháp chưa có ngày', 'Nghị định', '20/NĐ-CP', null, 'Chính phủ');
    ldlDoc($user, 'Trực sản xuất', 'Quyết định', '8/2026/QĐ-CT', '2026-03-01', 'Công ty Mẫu');
    ldlDoc($user, 'Chưa điền gì', 'Thông báo', null, null, null);
}

/** A section of ordinary posts, «Tin tức». */
function ldlPosts(): void
{
    ContentSection::query()->firstOrCreate(['key' => 'posts'], ['label' => 'Tin tức', 'entry_type' => 'post', 'permission_prefix' => 'entries', 'sort_order' => 1]);
}

function ldlList(User $user, array $query = []): mixed
{
    return Livewire::actingAs($user)->withQueryParams($query)->test(EntriesIndex::class, ['section' => LegalDocumentSection::KEY]);
}

it('lists the newest issued first, then the drafts with no day, and turns round without moving those up', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        $test = ldlList($user);

        expect(ldlTitles($test))->toBe(['Mua sắm vật tư', 'Trực sản xuất', 'Đào tạo an toàn', 'Bản nháp chưa có ngày', 'Chưa điền gì'])
            // the same order as the section's own list, for the posts that carry facts
            ->and(app(LegalDocumentList::class)->page('vi')['rows']->map(fn ($row) => $row->entry->translations->first()->title)->all())
            ->toBe(array_slice(ldlTitles($test), 0, 4))
            ->and(ldlTitles(ldlList($user, ['sort' => 'issued', 'dir' => 'asc'])))
            ->toBe(['Đào tạo an toàn', 'Trực sản xuất', 'Mua sắm vật tư', 'Chưa điền gì', 'Bản nháp chưa có ngày']);
    });
});

it('leaves no row out and repeats none from page to page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldlEditor();
        for ($i = 1; $i <= 23; $i++) {
            ldlDoc($user, "Văn bản {$i}", 'Thông báo', "{$i}/TB", $i > 17 ? null : '2026-0'.(1 + $i % 3).'-05', 'Công ty Mẫu');
        }
        $test = ldlList($user, ['per_page' => 10]);
        $seen = ldlTitles($test);
        foreach ([2, 3] as $page) {
            $seen = [...$seen, ...ldlTitles($test->call('gotoPage', $page))];
        }

        expect($seen)->toHaveCount(23)->and(array_unique($seen))->toHaveCount(23);
    });
});

it('meets every document once by offset and by cursor, with days shared and days missing', function (string $dir): void {
    app(Tenancy::class)->enter(1, function () use ($dir): void {
        $user = ldlEditor();
        for ($i = 1; $i <= 23; $i++) {
            // a day shared by several, six with facts and no day, two with no facts at all
            ldlDoc($user, "Văn bản {$i}", 'Thông báo', $i > 21 ? null : "{$i}/TB", $i > 15 ? null : '2026-0'.(1 + $i % 3).'-05', $i > 21 ? null : 'Công ty Mẫu');
        }
        $section = ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail();
        $filter = new EntryListFilter('post', 'all', $section->id, '', [], [], [], [], ['vi'], 'vi', null, null, documents: new LegalDocumentFilter);
        $list = new EntryListQuery($filter, 1, fn (Builder $rows) => $rows->select(array_map(fn (string $c): string => 'entries.'.$c, EntryListQuery::COLUMNS)));
        $groups = $list->groups('issued', $dir, []);

        $whole = $list->rows($groups, 0, 100)->modelKeys();
        expect($whole)->toHaveCount(23)->and(array_unique($whole))->toHaveCount(23);

        $byOffset = [];
        foreach (range(0, 5) as $page) {
            $byOffset = [...$byOffset, ...$list->rows($groups, $page * 4, 4)->modelKeys()];
        }
        $byCursor = [];
        $anchor = null;
        do {
            $rows = $list->rows($groups, 0, 4, $anchor);
            $byCursor = [...$byCursor, ...$rows->modelKeys()];
            $last = $rows->last();
            $anchor = $last === null ? null : ['g' => (int) $last->getAttribute('__g'), 'v' => $last->getAttribute('__sv'), 'id' => $last->id];
        } while ($anchor !== null);

        expect($byOffset)->toBe($whole)->and($byCursor)->toBe($whole);
    });
})->with(['newest issued first' => 'desc', 'oldest issued first' => 'asc']);

it('finds an issuer by a part of its name once there are more than the filter lists', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        $offered = static fn (mixed $test): array => array_column($test->viewData('documents')['issuers'], 'value');
        $label = __('legal_documents.list.issuer_search');
        $test = ldlList($user)->assertDontSee($label);
        expect($offered($test))->toHaveCount(3);

        // the choices are narrowed, the list is not; case and accents do not matter
        $test->set('issuerQuery', 'CHINH');
        expect($offered($test))->toBe(['Chính phủ'])->and(ldlTitles($test))->toHaveCount(5);
        $test->assertSee($label)->set('issuerQuery', '%');
        expect($offered($test))->toBe([]);

        for ($i = 0; $i < LegalDocumentList::MAX_CHOICES; $i++) {
            ldlDoc($user, "Số {$i}", 'Thông báo', "{$i}/TB", '2026-01-05', sprintf('An %03d', $i));
        }
        $many = ldlList($user)->assertSee($label);
        expect($offered($many))->toHaveCount(LegalDocumentList::MAX_CHOICES)->not->toContain('UBND Thành phố')
            ->and($offered($many->set('issuerQuery', 'ubnd')))->toBe(['UBND Thành phố']);
    });
});

it('writes the kind, number, days, issuer and state on the row, and no picture', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        $test = ldlList($user);

        $test->assertSeeInOrder(['Quyết định số', '15/2026/QĐ-TP', 'Mua sắm vật tư', 'Ban hành 01/03/2026 · UBND Thành phố · hiệu lực từ 01/01/2099', 'Chưa có hiệu lực'])
            ->assertSee('Loại văn bản')->assertDontSeeHtml('class="list-th"');
        expect(collect($test->viewData('documents')['rows'])->pluck('state')->all())->toBe(['not_yet', null, 'expired', null, null]);
    });
});

it('filters by year, issuer and validity from the address, and drops what cannot be a value', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());

        expect(ldlTitles(ldlList($user, ['year' => ['2026']])))->toBe(['Mua sắm vật tư', 'Trực sản xuất'])
            ->and(ldlTitles(ldlList($user, ['year' => ['2025', '2026'], 'issuer' => ['CÔNG TY  mẫu']])))->toBe(['Trực sản xuất', 'Đào tạo an toàn'])
            ->and(ldlTitles(ldlList($user, ['validity' => ['not_yet']])))->toBe(['Mua sắm vật tư'])
            ->and(ldlTitles(ldlList($user, ['validity' => ['in_force', 'expired']])))->toBe(['Trực sản xuất', 'Đào tạo an toàn', 'Bản nháp chưa có ngày'])
            ->and(ldlTitles(ldlList($user, ['issuer' => ['Cơ quan không có']])))->toBe([]);

        $test = ldlList($user, ['year' => ['20x6', '99999'], 'validity' => ['gone']]);
        expect($test->get('yearF'))->toBe([])->and($test->get('validityF'))->toBe([])->and(ldlTitles($test))->toHaveCount(5);

        $test->call('toggleFilterValue', 'year', '2025')->assertSee('Năm ban hành: 2025');
        expect(ldlTitles($test))->toBe(['Đào tạo an toàn'])
            ->and(ldlTitles($test->call('clearAllFilters')))->toHaveCount(5);
    });
});

it('offers only the years and issuers that list something here', function (): void {
    app(Tenancy::class)->enter(2, function (): void {
        ldlDoc(ldlEditor(), 'Của website khác', 'Quyết định', '1/QĐ', '2019-01-01', 'Cơ quan website khác');
    });
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        ldlDoc($user, 'Đã bỏ', 'Quyết định', '3/QĐ', '2011-01-01', 'Cơ quan cũ')->delete();
        $values = static fn (mixed $test, string $group): array => array_column($test->viewData('documents')[$group], 'value');

        $live = ldlList($user);
        $trash = ldlList($user, ['tab' => 'trash']);
        expect($values($live, 'years'))->toBe(['2026', '2025'])
            ->and($values($live, 'issuers'))->toBe(['Chính phủ', 'Công ty Mẫu', 'UBND Thành phố'])
            ->and($values($trash, 'years'))->toBe(['2011'])
            ->and($values($trash, 'issuers'))->toBe(['Cơ quan cũ'])
            ->and(ldlTitles(ldlList($user, ['year' => ['2019']])))->toBe([]);
    });
});

it('finds a document by its number, in part, without accents and after its kind', function (string $typed, array $titles): void {
    app(Tenancy::class)->enter(1, function () use ($typed, $titles): void {
        ldlSeed($user = ldlEditor());

        expect(ldlTitles(ldlList($user, ['q' => $typed])))->toBe($titles);
    });
})->with([
    'part of the number' => ['15/2026', ['Mua sắm vật tư']],
    'letters of the number, no accents' => ['qd tp', ['Mua sắm vật tư']],
    'letters with Đ' => ['QĐ-CT', ['Trực sản xuất']],
    'words in any order' => ['nd cp 20', ['Bản nháp chưa có ngày']],
    'a kind, then a number' => ['quyet dinh so 8', ['Trực sản xuất']],
    'a kind alone' => ['Quyết định', ['Mua sắm vật tư', 'Trực sản xuất']],
    'the title' => ['dao tao', ['Đào tạo an toàn']],
    'nothing' => ['99/1999', []],
    'signs only' => ['%_', []],
]);

it('marks what the search found in the number', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());

        expect(ldlList($user, ['q' => '15/2026'])->html())->toMatch('~<mark[^>]*>15/2026</mark>/QĐ-TP~u');
    });
});

it('reads as many statements for many documents as for few', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        $count = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            ldlList($user);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count(); // the first draw also fills what a request keeps
        $few = $count();
        for ($i = 1; $i <= 14; $i++) {
            ldlDoc($user, "Thêm {$i}", 'Thông báo', "{$i}/TB", '2024-01-05', "Cơ quan {$i}");
        }

        expect($count())->toBeLessThanOrEqual($few);
    });
});

it('keeps the document filters and order out of every other list', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlPosts();
        $test = Livewire::actingAs(ldlEditor())->withQueryParams(['year' => ['2026'], 'sort' => 'issued'])->test(EntriesIndex::class, ['section' => 'posts']);

        expect($test->get('yearF'))->toBe([])->and($test->get('sortKey'))->toBe('')
            ->and($test->viewData('documents'))->toBeNull()
            ->and($test->viewData('sorts'))->not->toContain('issued')
            ->and($test->viewData('sortOn'))->toBe('updated');
    });
});

it('refuses the open list once the section is switched off', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        $test = ldlList($user);
        ldlSwitch(1, false);
        app()->forgetInstance(Entitlement::class);

        $test->call('setTab', 'draft')->assertNotFound();
    });
});

it('names the kinds in this section only, and falls back to the general word', function (): void {
    expect(SectionWords::text(LegalDocumentSection::KEY, 'admin.categories'))->toBe('Loại văn bản')
        ->and(SectionWords::text('posts', 'admin.categories'))->toBe(__('admin.categories'))
        ->and(SectionWords::text(LegalDocumentSection::KEY, 'entries.col_creator'))->toBe(__('entries.col_creator'))
        ->and(SectionWords::text(null, 'admin.categories'))->toBe(__('admin.categories'));
});

it('speaks of documents, not posts, in the button, the menus and the messages, and of posts everywhere else', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldlEditor();
        $entry = ldlDoc($user, 'Quyết định giao đất', 'Quyết định', '15/2026/QĐ-UBND', '2026-03-01', 'UBND tỉnh');

        Livewire::actingAs($user)->test(EntriesIndex::class, ['section' => LegalDocumentSection::KEY])
            ->assertSee('Thêm văn bản')->assertDontSee('Thêm bài viết')
            ->assertSee('sửa được mọi văn bản')->assertDontSee('sửa được mọi bài')
            ->set('selected', [$entry->ulid])
            ->call('bulkDuplicate')
            ->assertDispatched('bs-toast', text: 'Đã nhân bản 1 văn bản.');
        ldlPosts();
        Livewire::actingAs($user)->test(EntriesIndex::class, ['section' => 'posts'])
            ->assertSee('Thêm bài viết')->assertDontSee('Thêm văn bản');
    });
});

it('heads the column by number and summary, and names each filter in short on its button and in full in its panel', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ldlSeed($user = ldlEditor());
        ldlPosts();
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Tin mới', 'slug' => 'tin-moi', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $html = ldlList($user)->html();
        $button = static function (string $key) use ($html): array {
            preg_match('~<button[^>]*data-fsec="'.$key.'".*?</button>~s', $html, $found);

            return [trim(strip_tags($found[0] ?? '')), preg_match('~ title="([^"]*)"~', $found[0] ?? '', $title) === 1 ? $title[1] : null];
        };

        expect($html)->toContain('Số hiệu · trích yếu')
            ->and($button('cat'))->toBe(['Loại', 'Loại văn bản'])
            ->and($button('years'))->toBe(['Năm', 'Năm ban hành'])
            ->and($button('issuers'))->toBe(['Cơ quan', 'Cơ quan ban hành'])
            ->and($button('validity'))->toBe(['Hiệu lực', 'Tình trạng hiệu lực'])
            ->and($html)->toMatch('~id="lfs-[^"]*-years" role="group" aria-label="Năm ban hành"~')
            ->and(Livewire::actingAs($user)->test(EntriesIndex::class, ['section' => 'posts'])->html())->not->toContain('Số hiệu · trích yếu');
    });
});

it('shows the list at work for every filter it has', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $filters = array_values(array_filter(
            array_map(static fn (ReflectionProperty $property): string => $property->getName(), (new ReflectionClass(EntriesIndex::class))->getProperties(ReflectionProperty::IS_PUBLIC)),
            static fn (string $name): bool => preg_match('/^[a-z]+F$/', $name) === 1,
        ));
        ldlSeed($user = ldlEditor());
        preg_match('~wire:target="([^"]*\bcatF\b[^"]*)"~', ldlList($user)->html(), $busy);

        expect($filters)->toContain('catF', 'yearF', 'issuerF', 'validityF')
            ->and(array_diff([...$filters, 'when', 'from', 'to', 'search', 'tab'], explode(',', $busy[1] ?? '')))->toBe([]);
    });
});

it('keeps the same documents by a filter in every order', function (array $filter, array $titles): void {
    app(Tenancy::class)->enter(1, function () use ($filter, $titles): void {
        ldlSeed($user = ldlEditor());

        foreach ([[], ['sort' => 'issued', 'dir' => 'asc'], ['sort' => 'name'], ['sort' => 'updated']] as $order) {
            expect(ldlTitles(ldlList($user, [...$filter, ...$order])))->toEqualCanonicalizing($titles);
        }
    });
})->with([
    'an issuer' => [['issuer' => ['Công ty Mẫu']], ['Đào tạo an toàn', 'Trực sản xuất']],
    'an issuer of a draft with no day' => [['issuer' => ['Chính phủ']], ['Bản nháp chưa có ngày']],
    'a year and a state' => [['year' => ['2026'], 'validity' => ['not_yet']], ['Mua sắm vật tư']],
    'two states' => [['validity' => ['not_yet', 'expired']], ['Mua sắm vật tư', 'Đào tạo an toàn']],
]);

it('has a general text behind each of the section\'s own, with no blank it does not fill', function (string $locale): void {
    $texts = (array) json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
    $blanks = static function (string $text): array {
        preg_match_all('/:[a-z]+/', $text, $found);
        $names = array_unique($found[0]);
        sort($names);

        return $names;
    };
    $own = array_filter($texts, static fn (string $key): bool => str_starts_with($key, 'sections.legal_documents.'), ARRAY_FILTER_USE_KEY);
    expect($own)->not->toBe([]);
    foreach ($own as $key => $text) {
        $general = $texts[substr($key, strlen('sections.legal_documents.'))] ?? null;
        expect($general)->toBeString($key)
            ->and(array_diff($blanks($text), $blanks($general)))->toBe([], $key);
    }
})->with(['vi', 'en', 'ja', 'zh']);
