<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Support\PageCap;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportEntryDrafts;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportedKind;
use App\Modules\Import\Enums\ImportSource;
use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Import\Exceptions\ImportTeamMismatch;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\StorefrontCards;

/*
 * An old website's pages and posts brought in as drafts: every item in its own transaction and through
 * the editor's checks, known by its old address so it is never made twice nor written over, a parent
 * found by its old address, a refusal kept with its sentence, a trial that leaves nothing, and one run
 * row and one audit row per import. Nothing in the old text chooses the website, the member, the status
 * or the category.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    app()->setLocale('vi');
});

/** A member of website $site with $permissions. */
function iedMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'ied-writer-'.$site, $permissions));

    return $user->fresh() ?? $user;
}

function iedCategory(string $slug, int $site = 1): Taxonomy
{
    return app(Tenancy::class)->enter($site, function () use ($slug): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'C '.$slug, 'slug' => $slug]);

        return $category;
    });
}

/** A page of the old website at /$path. */
function iedPage(string $path, string $title = 'Giới thiệu', string $html = '<p>Chào bạn</p>', ?string $parent = null, mixed ...$more): ImportedEntry
{
    return new ImportedEntry(...[
        'kind' => ImportedKind::Page, 'locale' => 'vi', 'sourceUrl' => 'https://old.example/'.$path, 'title' => $title, 'html' => $html,
        'parentSourceUrl' => $parent === null ? null : 'https://old.example/'.$parent, ...$more,
    ]);
}

/** @param  list<ImportedEntry>  $items */
function iedImport(array $items, User $actor, int $site = 1, bool $trial = false, string $host = 'www.old.example', mixed ...$more): ImportReport
{
    return app(ImportEntryDrafts::class)->handle($site, new ImportBatch(ImportSource::WpRest, ImportChannel::Mcp, $host, $items, $trial, ...$more), $actor);
}

/** @return list<array{0: string, 1: string|null}> each item's outcome and sentence */
function iedSaid(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): array => [$item->outcome->value, $item->problem], $report->items);
}

/** @return list<string|null> each item's code; null for one written */
function iedCodes(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): ?string => $item->code?->value, $report->items);
}

/** Turn languages on for website $site. */
function iedLanguages(array $locales = ['en', 'ja', 'zh'], int $site = 1): void
{
    foreach ($locales as $locale) {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => $site, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** The page at /$path in $locale, another language of the one at /$of. */
function iedLanguage(string $locale, string $path, string $of, ?string $title = null, mixed ...$more): ImportedEntry
{
    return iedPage($path, $title ?? $locale.' '.$path, ...['locale' => $locale, 'translationOf' => 'https://old.example/'.$of, ...$more]);
}

/** @return array<int, list<string>> the languages of each entry of website 1, by its id */
function iedTexts(): array
{
    return collect(iedRows('entry_translations'))->groupBy('entry_id')->map(static fn ($texts): array => $texts->pluck('locale')->sort()->values()->all())->all();
}

/** The rows of $table on website $site, read past row security. */
function iedRows(string $table, int $site = 1): array
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', $site)->orderBy('id')->get()->all();
}

/** Everything an import could leave behind on website 1, counted. */
function iedTraces(): array
{
    $counts = [];
    foreach (['import_runs', 'import_items', 'entries', 'entry_translations', 'entry_taxonomies', 'mediables', 'audit_logs', 'routes', 'entry_revisions'] as $table) {
        $counts[$table] = DB::connection('pgsql_admin')->table($table)->where('site_id', 1)->count();
    }
    $counts['totals'] = json_encode(DB::connection('pgsql_admin')->table('site_counters')->where('site_id', 1)->orderBy('metric')->orderBy('subject_id')->get());

    return $counts;
}

/** Run $then while website 1 is on a free trial that holds $max pages and posts, and $pages pages of its own when given. */
function iedCapped(int $max, Closure $then, ?int $pages = null): void
{
    deleteAllPlans();
    Cache::flush();
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'ied-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.entries_max', 'value' => json_encode($max)]);
    if ($pages !== null) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'site.pages_max', 'value' => json_encode($pages)]);
        config(['tenancy.writes_by_plan' => true]);
    }
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    try {
        $then();
    } finally {
        $admin->statement('truncate tenant_history restart identity cascade');
        deleteAllPlans();
        Cache::flush();
    }
}

/** Run $then once, the first time a draft titled $title is written, in the import's own transaction. */
function iedWhenWritten(string $title, Closure $then): void
{
    $done = false;
    Event::listen('eloquent.created: '.EntryTranslation::class, function (EntryTranslation $written) use ($title, $then, &$done): void {
        if ($written->title === $title && ! $done) {
            $done = true;
            $then();
        }
    });
}

describe('bringing items in', function (): void {
    it('writes a page and a post as drafts by the member, with one run and one audit row', function (): void {
        $writer = iedMember();
        $news = iedCategory('tin-tuc');
        $report = iedImport([
            iedPage('gioi-thieu', sourcePublishedAt: new DateTimeImmutable('2019-05-01T08:00:00+07:00')),
            new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/?p=12', 'Khai trương', '<p>Mở cửa</p><script>steal()</script>', 'khai-truong', 'Tóm tắt', 'Mô tả', $news->ulid),
        ], $writer);

        $entries = iedRows('entries');
        $items = iedRows('import_items');
        $run = iedRows('import_runs')[0];
        $texts = collect(iedRows('entry_translations'))->keyBy('entry_id');
        expect(iedSaid($report))->toBe([['created', null], ['created', null]])
            ->and([$report->trial, $report->notice, $report->runUlid])->toBe([false, null, $run->ulid])
            ->and(array_column($report->items, 'entryUlid'))->toBe(array_column($entries, 'ulid'))
            ->and(array_column($report->items, 'itemUlid'))->toBe(array_column($items, 'ulid'))
            ->and(array_unique(array_column($entries, 'status')))->toBe(['draft'])
            ->and(array_unique(array_column($entries, 'author_id')))->toBe([$writer->id])
            ->and(array_unique(array_column($entries, 'published_at')))->toBe([null])
            ->and(array_unique(array_column($entries, 'workflow_state')))->toBe([null])
            ->and(array_column($items, 'entry_id'))->toBe(array_column($entries, 'id'))
            ->and(array_unique(array_column($items, 'status')))->toBe(['created'])
            ->and(new DateTimeImmutable($items[0]->source_published_at) == new DateTimeImmutable('2019-05-01T01:00:00Z'))->toBeTrue()
            ->and($texts[$entries[1]->id]->slug)->toBe('khai-truong')
            ->and($texts[$entries[1]->id]->body)->not->toContain('script')
            ->and([$run->source_kind, $run->channel, $run->source_host, $run->started_by_id])->toBe(['wp_rest', 'mcp', 'old.example', $writer->id])
            ->and([$run->created_count, $run->skipped_count, $run->failed_count])->toBe([2, 0, 0])
            ->and($run->finished_at)->not->toBeNull();

        $audit = DB::connection('pgsql_admin')->table('audit_logs')->get()->all();
        expect($audit)->toHaveCount(1)
            ->and([$audit[0]->action, $audit[0]->actor_id, $audit[0]->site_id])->toBe(['import.run.finished', $writer->id, 1])
            ->and(json_decode((string) $audit[0]->meta, true))->toMatchArray(['host' => 'old.example', 'created' => 2, 'skipped' => 0, 'failed' => 0])
            ->and((string) $audit[0]->meta)->not->toContain('Khai trương');
    });

    it('brings in an item whose old date is none, and keeps no date for it', function (string $date): void {
        $writer = iedMember();
        $at = new DateTimeImmutable($date, new DateTimeZone('UTC'));

        // a page that is written and one that is refused
        $report = iedImport([iedPage('a', 'A', sourcePublishedAt: $at), iedPage('b', '', sourcePublishedAt: $at)], $writer);

        expect(array_column(iedSaid($report), 0))->toBe(['created', 'failed'])
            ->and($report->items[1]->problem)->not->toBe(__('import.fault'))
            ->and(array_column(iedRows('import_items'), 'source_published_at'))->toBe([null, null]);
    })->with(['the zero date of WordPress' => '0000-00-00 00:00:00', 'a year past 9999' => '9999-12-31 23:59:59 -01:00']);

    it('skips what is already here, whatever the spelling of its address, and says when the old text changed', function (): void {
        $writer = iedMember();
        $first = iedImport([iedPage('gi%E1%BB%9Bi-thi%E1%BB%87u/'), iedPage('lien-he', 'Liên hệ')], $writer);

        $again = iedImport([iedPage('giới-thiệu?utm_source=zalo'), iedPage('lien-he', 'Liên hệ', '<p>Số mới</p>')], $writer);

        expect(iedSaid($again))->toBe([['skipped', __('import.already_here')], ['skipped', __('import.source_changed')]])
            ->and(array_column($again->items, 'entryUlid'))->toBe(array_column($first->items, 'entryUlid'))
            ->and(iedRows('entries'))->toHaveCount(2)
            ->and((string) json_encode(array_column(iedRows('entry_translations'), 'body')))->not->toContain('mới')
            ->and(array_column(iedRows('import_items'), 'status'))->toBe(['created', 'created'])
            ->and(iedRows('import_runs')[1]->skipped_count)->toBe(2)
            // the old text is still compared with what was imported, not with what was seen last
            ->and(iedSaid(iedImport([iedPage('lien-he', 'Liên hệ', '<p>Số mới</p>')], $writer)))->toBe([['skipped', __('import.source_changed')]]);
    });

    it('never makes again a draft that was deleted here, and says where one in the Trash is', function (): void {
        $writer = iedMember();
        iedImport([iedPage('a', 'A'), iedPage('b', 'B')], $writer);
        app(Tenancy::class)->enter(1, function (): void {
            [$a, $b] = Entry::query()->orderBy('id')->get()->all();
            $a->forceDelete();
            $b->delete();
        });

        expect(iedSaid(iedImport([iedPage('a', 'A'), iedPage('b', 'B')], $writer)))
            ->toBe([['skipped', __('import.draft_deleted')], ['skipped', __('import.draft_in_trash')]])
            ->and(iedRows('entries'))->toHaveCount(1);
    });

    it('tries an item that failed again on the same row, and keeps the others apart from it', function (): void {
        $writer = iedMember();
        $first = iedImport([iedPage('a', ''), iedPage('b', 'B')], $writer);
        $row = iedRows('import_items')[0];

        expect(array_column(iedSaid($first), 0))->toBe(['failed', 'created'])
            ->and([$row->status, $row->entry_id, $row->problem, $row->source_text_hash])->toBe(['failed', null, $first->items[0]->problem, null])
            ->and($row->problem)->not->toBe('')
            ->and(iedRows('import_runs')[0]->failed_count)->toBe(1)
            ->and(iedRows('import_runs')[0]->finished_at)->not->toBeNull();

        $second = iedImport([iedPage('a', 'Có tiêu đề')], $writer);
        $after = collect(iedRows('import_items'))->firstWhere('id', $row->id);
        expect(iedSaid($second))->toBe([['created', null]])
            ->and($second->items[0]->itemUlid)->toBe($row->ulid)
            ->and([$after->status, $after->problem])->toBe(['created', null])
            ->and(iedRows('import_items'))->toHaveCount(2);
    });

    it('takes one language of an address apart from another', function (): void {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $writer = iedMember();

        expect(iedSaid(iedImport([iedPage('about', 'Giới thiệu'), iedPage('about', 'About', locale: 'en')], $writer)))->toBe([['created', null], ['created', null]]);
    });
});

describe('a parent page', function (): void {
    it('is found by its old address among the pages imported here, in the caller\'s order', function (): void {
        $writer = iedMember();
        $report = iedImport([iedPage('a', 'A'), iedPage('a/b', 'B', parent: 'a/'), iedPage('x/y', 'Y', parent: 'x'), iedPage('z', 'Z')], $writer);

        $entries = iedRows('entries');
        expect(iedSaid($report))->toBe([['created', null], ['created', null], ['failed', __('import.parent_missing')], ['created', null]])
            ->and($entries[1]->parent_id)->toBe($entries[0]->id)
            ->and($entries[2]->parent_id)->toBeNull();

        // brought in later, the child is tried again
        expect(iedSaid(iedImport([iedPage('x', 'X'), iedPage('x/y', 'Y', parent: 'x')], $writer)))->toBe([['created', null], ['created', null]]);
    });

    it('says why another parent does not do: a page in the Trash, a bad address, a fourth level, a parent on a post', function (): void {
        $writer = iedMember();
        $news = iedCategory('tin-tuc');
        $report = iedImport([iedPage('1', '1'), iedPage('2', '2', parent: '1'), iedPage('3', '3', parent: '2'), iedPage('4', '4', parent: '3'),
            iedPage('5', '5', parentSourceUrl: '/chi-duong-dan'),
            new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/p', 'P', '<p>x</p>', categoryUlid: $news->ulid, parentSourceUrl: 'https://old.example/1'),
        ], $writer);
        expect(array_slice(iedSaid($report), 3))->toBe([
            ['failed', __('entries.move_depth_page')], ['failed', __('import.parent_address_invalid')], ['failed', __('entries.post_parent_refused')],
        ]);

        app(Tenancy::class)->enter(1, fn () => Entry::query()->where('ulid', $report->items[2]->entryUlid)->sole()->delete());
        expect(iedSaid(iedImport([iedPage('6', '6', parent: '3')], $writer)))->toBe([['failed', __('entries.ed.par_gone')]]);
    });
});

describe('what is refused', function (): void {
    it('refuses text that still holds page-builder codes, naming the first ones, and takes plain brackets', function (): void {
        $report = iedImport([
            iedPage('a', 'A', '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_text]Chào[/et_pb_text]'),
            iedPage('b', 'B', '<p>Theo [1], kho [Hà Nội]</p>'),
        ], iedMember());

        expect(iedSaid($report))->toBe([
            ['failed', __('import.builder_codes', ['codes' => '[et_pb_section], [et_pb_row], [et_pb_column]'])], ['created', null],
        ]);
    });

    it('fails an item whose address or language cannot be kept, and goes on', function (): void {
        $report = iedImport([
            iedPage('', sourceUrl: '/gioi-thieu'), iedPage('l', 'L', locale: 'not a language'), iedPage('e', 'E', locale: 'en'), iedPage('ok', 'Được'),
        ], iedMember());

        expect(iedSaid($report))->toBe([
            ['failed', __('import.address_invalid')], ['failed', __('entries.change_err_locale_disabled')],
            ['failed', __('entries.change_err_locale_disabled')], ['created', null],
        ])
            // the language that is off is kept, to be tried again once it is on
            ->and(array_column(iedRows('import_items'), 'locale'))->toBe(['en', 'vi']);
    });

    it('writes nothing for a member who may not write here, or belongs to another website only', function (User $member): void {
        expect(fn () => iedImport([iedPage('a')], $member))->toThrow(AuthorizationException::class, __('entries.err_create_forbidden'))
            ->and(array_filter(iedTraces(), static fn ($n): bool => $n !== 0 && $n !== '[]'))->toBe([]);
    })->with([
        'may only look' => fn (): User => iedMember(['entries.view']),
        'a member of another website' => fn (): User => iedMember(site: 2),
    ]);

    it('reads the member\'s rights again for each item', function (): void {
        $writer = iedMember();
        iedWhenWritten('A', fn () => DB::connection('pgsql')->table('model_has_roles')->where('model_id', $writer->id)->where('site_id', 1)->delete());

        expect(iedSaid(iedImport([iedPage('a', 'A'), iedPage('b', 'B')], $writer)))->toBe([['created', null], ['failed', __('entries.err_create_forbidden')]])
            ->and(iedRows('entries'))->toHaveCount(1);
    });

    it('reads the member\'s category limits again for each item', function (): void {
        $writer = iedMember();
        [$news, $jobs] = [iedCategory('tin-tuc'), iedCategory('tuyen-dung')];
        $post = fn (string $at): ImportedEntry => new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/'.$at, $at, '<p>x</p>', categoryUlid: $news->ulid);
        iedImport([$post('truoc')], $writer);
        app(Tenancy::class)->enter(1, fn () => MemberCategoryScope::query()->create(['user_id' => $writer->id, 'taxonomy_id' => $jobs->id]));

        $refusal = app(Tenancy::class)->enter(1, function () use ($writer): string {
            app(CategoryScopes::class)->forget();

            return (string) app(CategoryScopes::class)->refusal($writer);
        });
        expect(iedSaid(iedImport([$post('sau')], $writer)))->toBe([['failed', $refusal]])
            ->and(collect(iedRows('import_items'))->last()->problem)->toBe($refusal);
    });

    it('turns away a website that is not open, as a whole', function (string $status): void {
        $writer = iedMember();
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);

        expect(fn () => iedImport([iedPage('a')], $writer))->toThrow(SiteNotActive::class)
            ->and(fn () => iedImport([iedPage('a')], $writer, trial: true))->toThrow(SiteNotActive::class)
            ->and(iedRows('import_runs'))->toBe([])
            ->and(iedRows('entries'))->toBe([]);
    })->with(['paused', 'suspended', 'archived', 'provisioning']);

    it('stops when the website is closed part-way, and says which items were not reached', function (): void {
        $writer = iedMember();
        iedWhenWritten('A', fn () => DB::connection('pgsql')->table('sites')->where('id', 1)->update(['status' => 'suspended']));

        $report = iedImport([iedPage('a', 'A'), iedPage('b', 'B'), iedPage('c', 'C')], $writer);
        expect(iedSaid($report))->toBe([['created', null], ['not_reached', __('import.website_closed')], ['not_reached', __('import.website_closed')]])
            ->and(iedRows('import_runs')[0]->finished_at)->not->toBeNull();
    });

    it('refuses an empty batch, one too big and a host that is not one, before anything is written', function (): void {
        $writer = iedMember();
        $many = array_map(static fn (int $n): ImportedEntry => iedPage('p'.$n), range(1, ImportEntryDrafts::MAX_ITEMS + 1));

        expect(fn () => iedImport([], $writer))->toThrow(ValidationException::class, __('import.batch_empty'))
            ->and(fn () => iedImport($many, $writer))->toThrow(ValidationException::class, __('import.batch_too_big', ['max' => 25]))
            ->and(fn () => iedImport([iedPage('a')], $writer, host: 'https://old.example'))->toThrow(ValidationException::class, __('import.host_invalid'))
            ->and(iedRows('import_runs'))->toBe([]);
    });

    it('is not run inside a transaction or a website context of the caller', function (): void {
        $writer = iedMember();

        expect(fn () => app(Tenancy::class)->enter(1, fn (): ImportReport => iedImport([iedPage('a')], $writer)))->toThrow(LogicException::class)
            ->and(fn () => DB::transaction(fn (): ImportReport => iedImport([iedPage('a')], $writer)))->toThrow(LogicException::class);
    });
});

describe('a trial', function (): void {
    it('says what an import would do and leaves nothing at all', function (): void {
        StorefrontCards::pinMediaConfig();
        $writer = iedMember();
        $news = iedCategory('tin-tuc');
        iedImport([iedPage('co-san', 'Có sẵn')], $writer);
        $image = app(Tenancy::class)->enter(1, fn (): string => '<p>x</p><img src="'.e(app(EntryProseBody::class)->editorUrl(StorefrontCards::media('may-tien')->storage_key)).'" alt="Máy">');
        $batch = [
            iedPage('co-san', 'Có sẵn'),
            iedPage('1', '1', $image), iedPage('2', '2', parent: '1'), iedPage('3', '3', parent: '2'), iedPage('4', '4', parent: '3'),
            iedPage('1/?utm_source=x', '1', $image), iedPage('1', '1 khác'),
            iedPage('6', '6', parent: 'khong-co'),
            new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/p', 'P', $image, categoryUlid: $news->ulid),
        ];
        $before = iedTraces();

        $trial = iedImport($batch, $writer, trial: true);

        expect(iedTraces())->toBe($before)
            ->and([$trial->trial, $trial->notice, $trial->runUlid])->toBe([true, __('import.trial_notice'), null])
            ->and(array_filter(array_column(array_slice($trial->items, 1), 'entryUlid')))->toBe([])
            ->and(array_filter(array_column(array_slice($trial->items, 1), 'itemUlid')))->toBe([])
            ->and(iedSaid($trial))->toBe([
                ['skipped', __('import.already_here')],
                ['created', null], ['created', null], ['created', null], ['failed', __('entries.move_depth_page')],
                ['skipped', __('import.already_here')], ['skipped', __('import.source_changed')],
                ['failed', __('import.parent_missing')],
                ['created', null],
            ])
            // and the import then does just that
            ->and(iedSaid(iedImport($batch, $writer)))->toBe(iedSaid($trial))
            ->and(iedTraces())->not->toBe($before);
    });

    it('counts the plan\'s cap over the whole batch, as the import meets it', function (): void {
        $writer = iedMember();

        iedCapped(3, function () use ($writer): void {
            $batch = [iedPage('a', 'A'), iedPage('b', 'B', parent: 'a'), iedPage('c', 'C', parent: 'b'), iedPage('d', 'D'), iedPage('e', '')];
            $trial = iedImport($batch, $writer, trial: true);

            expect(iedSaid($trial)[3])->toBe(['failed', __('entries.err_cap_full', ['max' => 3])])
                ->and(array_column(iedSaid($trial), 0))->toBe(['created', 'created', 'created', 'failed', 'failed'])
                ->and(iedSaid(iedImport($batch, $writer)))->toBe(iedSaid($trial));
        });
    });

    it('counts the plan\'s number of pages over the whole batch, and posts beside it', function (): void {
        $writer = iedMember();
        $category = iedCategory('tin');

        iedCapped(20, function () use ($writer, $category): void {
            $post = static fn (string $path): ImportedEntry => iedPage($path, 'Tin '.$path, kind: ImportedKind::Post, categoryUlid: $category->ulid);
            $batch = [$post('t1'), iedPage('a', 'A'), iedPage('b', 'B', parent: 'a'), iedPage('c', 'C', parent: 'b'), $post('t2'), iedPage('d', 'D')];
            $trial = iedImport($batch, $writer, trial: true);
            $full = ['failed', __('entries.err_pages_full', ['max' => 2, 'legal' => PageCap::LEGAL_FREE])];

            expect(iedSaid($trial))->toBe([['created', null], ['created', null], ['created', null], $full, ['created', null], $full])
                ->and(iedSaid(iedImport($batch, $writer)))->toBe(iedSaid($trial));
        }, pages: 2);
    });

    it('names the reason an import names when an item meets two', function (int $max, int $pages, Closure $items, string $why): void {
        $writer = iedMember();
        $category = iedCategory('tin');

        iedCapped($max, function () use ($writer, $category, $items, $why, $max, $pages): void {
            iedImport([iedPage('co-san', 'Có sẵn')], $writer);
            $batch = $items($category->ulid);
            $trial = iedSaid(iedImport($batch, $writer, trial: true));

            expect(end($trial))->toBe(['failed', __($why, ['max' => $why === 'entries.err_cap_full' ? $max : $pages, 'legal' => PageCap::LEGAL_FREE])])
                ->and(iedSaid(iedImport($batch, $writer)))->toBe($trial);
        }, $pages);
    })->with([
        'no entry left and no page either' => [2, 1, static fn (string $category): array => [
            iedPage('t', 'Tin', kind: ImportedKind::Post, categoryUlid: $category), iedPage('a', 'A'),
        ], 'entries.err_cap_full'],
        'no page left and a place too deep' => [20, 5, static fn (string $category): array => [
            iedPage('x', 'X'), iedPage('a', 'A'), iedPage('b', 'B', parent: 'a'), iedPage('c', 'C', parent: 'b'), iedPage('d', 'D', parent: 'c'),
        ], 'entries.err_pages_full'],
    ]);

    it('refuses a post for a section the plan does not give, once there is room for it', function (): void {
        $writer = iedMember();
        [$news, $open] = [iedCategory('tin'), iedCategory('khac')];
        app(Tenancy::class)->enter(1, fn () => ContentSection::query()->create([
            'key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $news->id, 'permission_prefix' => 'entries', 'sort_order' => 1,
        ]));

        iedCapped(2, function () use ($writer, $news, $open): void {
            $post = static fn (string $path, Taxonomy $category): ImportedEntry => iedPage($path, 'Tin '.$path, kind: ImportedKind::Post, categoryUlid: $category->ulid);
            $batch = [$post('t1', $news), $post('t2', $open), iedPage('a', 'A'), $post('t3', $news)];
            $trial = iedImport($batch, $writer, trial: true);
            $closed = ['failed', __('entries.err_plan_section_read_only', ['section' => 'Tin tức'])];

            expect(iedSaid($trial))->toBe([$closed, ['created', null], ['created', null], ['failed', __('entries.err_cap_full', ['max' => 2])]])
                ->and(iedCodes($trial))->toBe(['plan_full', null, null, 'plan_full'])
                ->and(iedSaid(iedImport($batch, $writer)))->toBe(iedSaid($trial))
                ->and(iedRows('entries'))->toHaveCount(2);
        }, pages: 5);
    });

    it('holds the items\' rows before the cap\'s lock, as an import does', function (): void {
        $writer = iedMember();
        config(['database.connections.ied_rival' => config('database.connections.pgsql_admin')]);
        $rival = DB::connection('ied_rival');
        // at each taking of the cap's lock: the items another import would have to wait for
        $held = [];
        DB::listen(function (QueryExecuted $query) use ($rival, &$held): void {
            if ($query->connectionName !== 'pgsql' || ! str_starts_with((string) json_encode($query->bindings), '["trial-cap:')) {
                return;
            }
            $waits = '';
            foreach (['a', 'b'] as $path) {
                $rival->beginTransaction();
                try {
                    $rival->statement("set local lock_timeout = '200ms'");
                    $rival->table('import_items')->insertOrIgnore([
                        'ulid' => (string) Str::ulid(), 'site_id' => 1, 'item_kind' => 'page', 'locale' => 'vi', 'source_url' => 'https://old.example/'.$path,
                        'source_key' => DB::raw("decode('".hash('sha256', 'old.example/'.$path)."', 'hex')"), 'status' => 'failed',
                    ]);
                } catch (QueryException $e) {
                    $waits .= $e->getCode() === '55P03' ? $path : '?';
                } finally {
                    $rival->rollBack();
                }
            }
            $held[] = $waits;
        });

        iedCapped(5, function () use ($writer, &$held): void {
            $batch = [iedPage('a', 'A'), iedPage('b', 'B', parent: 'a')];

            expect(array_column(iedSaid(iedImport($batch, $writer, trial: true)), 0))->toBe(['created', 'created'])
                // the first item, then the second one: the places the trial counts, its parent, itself
                ->and($held)->toBe(['a', 'ab', 'ab', 'ab']);

            $held = [];
            expect(array_column(iedSaid(iedImport($batch, $writer)), 0))->toBe(['created', 'created'])
                ->and($held)->toBe(['a', 'b']);
        });
        DB::purge('ied_rival');
    });

    it('leaves a page imported before alone without taking the cap\'s lock for it', function (): void {
        $writer = iedMember();
        iedImport([iedPage('b', 'B')], $writer);
        $taken = 0;
        DB::listen(function (QueryExecuted $query) use (&$taken): void {
            $taken += (int) str_starts_with((string) json_encode($query->bindings), '["trial-cap:');
        });

        iedCapped(5, function () use ($writer, &$taken): void {
            $trial = iedImport([iedPage('a', 'A'), iedPage('b', 'B', parent: 'a')], $writer, trial: true);

            expect(iedSaid($trial))->toBe([['created', null], ['skipped', __('import.already_here')]])
                ->and($taken)->toBe(1);
        });
    });
});

describe('a fault', function (): void {
    it('fails its item alone, in plain words, and logs no page text', function (): void {
        Exceptions::fake();
        $writer = iedMember();
        iedWhenWritten('Hỏng', fn () => DB::select('select cast(? as integer)', ['chữ của trang cũ']));

        $report = iedImport([iedPage('a', 'A'), iedPage('hong', 'Hỏng'), iedPage('c', 'C')], $writer);
        $row = iedRows('import_items')[1];

        expect(iedSaid($report))->toBe([['created', null], ['failed', __('import.fault')], ['created', null]])
            ->and([$row->status, $row->entry_id, $row->problem])->toBe(['failed', null, __('import.fault')])
            ->and($report->items[1]->itemUlid)->toBe($row->ulid)
            ->and(iedRows('entries'))->toHaveCount(2);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (ImportFault $e): bool => str_contains($e->getMessage(), '[22P02]')
            // the line that asked, not the connection class every statement passes
            && str_contains($e->getMessage(), ' at app/Modules/') && ! str_contains($e->getMessage(), '/Tenancy/Database/')
            && ! str_contains((string) $e, 'chữ của trang cũ') && $e->getPrevious() === null
            && $e->context() === ['site_id' => 1, 'run' => $report->runUlid, 'item' => 2]);

        expect(iedSaid(iedImport([iedPage('hong', 'Hỏng')], $writer)))->toBe([['created', null]]);
    });

    it('does not say created when the database quietly undid the item', function (): void {
        Exceptions::fake();
        iedWhenWritten('Hỏng', function (): void {
            try {
                DB::select('select 1/0');
            } catch (Throwable) {
                // swallowed: PostgreSQL has aborted the savepoint all the same
            }
        });

        $report = iedImport([iedPage('hong', 'Hỏng')], iedMember());

        expect(iedSaid($report))->toBe([['failed', __('import.fault')]])
            ->and(iedRows('entries'))->toBe([]);
    });

    it('reports a draft that was saved before the fault as created', function (): void {
        Exceptions::fake();
        iedWhenWritten('A', fn () => DB::afterCommit(fn () => throw new RuntimeException('after the commit')));

        $report = iedImport([iedPage('a', 'A')], iedMember());

        expect(iedSaid($report))->toBe([['created', null]])
            ->and($report->items[0]->entryUlid)->toBe(iedRows('entries')[0]->ulid)
            ->and(iedRows('import_runs')[0]->created_count)->toBe(1);
        Exceptions::assertReportedCount(1);
    });

    it('stops when the connection drops, and says which items were not reached', function (): void {
        Exceptions::fake();
        $writer = iedMember();
        iedWhenWritten('B', fn () => DB::select('select pg_terminate_backend(pg_backend_pid())'));

        $report = iedImport([iedPage('a', 'A'), iedPage('b', 'B'), iedPage('c', 'C')], $writer);

        expect(iedSaid($report))->toBe([['created', null], ['failed', __('import.connection_lost')], ['not_reached', __('import.not_reached')]])
            ->and(iedRows('entries'))->toHaveCount(1)
            // the import can simply be run again
            ->and(iedSaid(iedImport([iedPage('a', 'A'), iedPage('b', 'B'), iedPage('c', 'C')], $writer)))
            ->toBe([['skipped', __('import.already_here')], ['created', null], ['created', null]]);
    });

    it('goes no further when the website or the connection is gone after a fault', function (Closure $gone, array $codes): void {
        Exceptions::fake();
        $writer = iedMember();
        iedWhenWritten('Hỏng', function () use ($gone): void {
            $done = false;
            Event::listen(TransactionRolledBack::class, function () use ($gone, &$done): void {
                if (! $done) {
                    $done = true;
                    $gone();
                }
            });

            throw new RuntimeException('hỏng khi ghi');
        });

        expect(iedCodes(iedImport([iedPage('hong', 'Hỏng'), iedPage('b', 'B')], $writer)))->toBe($codes)
            ->and(iedRows('entries'))->toBe([])
            ->and(iedRows('import_items'))->toBe([])
            ->and(iedRows('import_runs')[0]->finished_at)->not->toBeNull();
    })->with([
        'the website' => [
            fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']),
            ['website_closed', 'website_closed'],
        ],
        'the connection' => [function (): void {
            $done = false;
            DB::listen(function (QueryExecuted $query) use (&$done): void {
                if (! $done && str_contains($query->sql, 'insert into "import_items"')) {
                    $done = true;
                    DB::select('select pg_terminate_backend(pg_backend_pid())');
                }
            });
        }, ['connection_lost', 'connection_lost']],
    ]);

    it('does not take a page that speaks of a lost connection for one', function (): void {
        Exceptions::fake();
        iedWhenWritten('Hỏng', fn () => DB::select('select cast(? as integer)', ['server closed the connection unexpectedly']));

        expect(array_column(iedSaid(iedImport([iedPage('hong', 'Hỏng'), iedPage('b', 'B')], iedMember())), 0))->toBe(['failed', 'created']);
    });
});

describe('two websites and two imports', function (): void {
    it('keeps the same old address apart on two websites, and finds nothing of the other one', function (): void {
        [$a, $b] = [iedMember(), iedMember(site: 2)];
        $foreign = iedCategory('tin-b', site: 2);
        iedImport([iedPage('cha', 'Cha'), iedPage('goc', 'Gốc')], $b, site: 2);

        $report = iedImport([
            iedPage('con', 'Con', parent: 'goc'), // only the other website has it
            new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/p', 'P', '<p>x</p>', categoryUlid: $foreign->ulid),
            iedPage('cha', 'Cha'),
        ], $a);

        expect(iedSaid($report))->toBe([['failed', __('import.parent_missing')], ['failed', __('entries.category_invalid')], ['created', null]])
            ->and(iedRows('entries', 2))->toHaveCount(2)
            ->and(iedRows('import_items', 2))->toHaveCount(2)
            ->and(iedRows('import_items'))->toHaveCount(3)
            ->and(app(CurrentSite::class)->hasId())->toBeFalse();
    });

    it('waits for another import of the same item, and skips what that one made', function (): void {
        Exceptions::fake();
        $writer = iedMember();
        config(['database.connections.ied_rival' => config('database.connections.pgsql_admin')]);
        $rival = DB::connection('ied_rival');
        $rival->beginTransaction();
        $entry = $rival->table('entries')->insertGetId(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'type' => 'page', 'status' => 'draft', 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $rival->table('import_items')->insert([
            'ulid' => (string) Str::ulid(), 'site_id' => 1, 'item_kind' => 'page', 'locale' => 'vi', 'source_url' => 'https://old.example/a',
            'source_key' => DB::raw("decode('".hash('sha256', 'old.example/a')."', 'hex')"), 'status' => 'created', 'entry_id' => $entry,
        ]);
        $hurry = true;
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $e) use (&$hurry): void {
            if ($hurry && $e->connectionName === 'pgsql') {
                $e->connection->statement("set local lock_timeout = '300ms'");
            }
        });

        try {
            // the other import holds the item: this one waits for it (here until its patience ends)
            expect(iedSaid(iedImport([iedPage('a', 'A')], $writer)))->toBe([['failed', __('import.fault')]]);
            Exceptions::assertReported(fn (ImportFault $e): bool => str_contains($e->getMessage(), '[55P03]'));
            $rival->commit();
        } finally {
            $hurry = false;
            $rival->transactionLevel() > 0 && $rival->rollBack();
            DB::purge('ied_rival');
        }

        expect(array_column(iedSaid(iedImport([iedPage('a', 'A')], $writer)), 0))->toBe(['skipped'])
            ->and(iedRows('entries'))->toHaveCount(1)
            ->and(iedRows('import_items'))->toHaveCount(1);
    });
});

describe('a category being moved', function (): void {
    beforeEach(function (): void {
        // the import waits 300 ms here, not its own three seconds
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $e): void {
            if ($e->connectionName === 'pgsql') {
                $e->connection->statement("set local lock_timeout = '300ms'");
            }
        });
        $this->waits = 0;
        DB::connection('pgsql')->beforeExecuting(function (string $sql, array $bindings): void {
            $this->waits += (int) in_array('document_sections:1', $bindings, true);
        });
        $this->writer = iedMember();
        $news = iedCategory('tin-tuc');
        $this->post = static fn (string $path): ImportedEntry => new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/'.$path, 'Bài '.$path, '<p>x</p>', categoryUlid: $news->ulid);
        Exceptions::fake();
        $this->move = DB::connection('pgsql_admin');
        $this->move->beginTransaction();
        $this->move->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['document_sections:1']);   // as the move holds it
    });
    afterEach(function (): void {
        $this->move->transactionLevel() > 0 && $this->move->rollBack();
    });

    it('writes a post at its second try when the move is done by then', function (): void {
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $e): void {
            if ($e->connectionName === 'pgsql' && $e->connection->transactionLevel() === 0 && $this->move->transactionLevel() > 0) {
                $this->move->rollBack();
            }
        });

        expect(iedSaid(iedImport([($this->post)('a'), ($this->post)('b')], $this->writer)))->toBe([['created', null], ['created', null]])
            ->and($this->waits)->toBe(3)
            ->and(iedRows('entries'))->toHaveCount(2)
            ->and(iedRows('import_items'))->toHaveCount(2);
        Exceptions::assertNothingReported();
    });

    it('says «try again» after the second try, does not wait for each post after it, and the same import brings the rest', function (bool $trial): void {
        $batch = [iedPage('p', 'P'), ($this->post)('a'), ($this->post)('b'), ($this->post)('c')];

        $report = iedImport($batch, $this->writer, trial: $trial);
        $left = ['not_reached', __('import.not_reached')];
        // in a trial nothing was saved, so it does not say that something was kept
        expect(iedSaid($report))->toBe([['created', null], ['failed', __($trial ? 'import.trial_conflict' : 'entries.conflict_again')], $left, $left])
            ->and(iedCodes($report))->toBe([null, 'fault', 'fault', 'fault'])   // never that the time was up
            ->and($this->waits)->toBe(2);
        Exceptions::assertNothingReported();

        $this->move->rollBack();
        expect(array_column(iedRows('entries'), 'type'))->toBe($trial ? [] : ['page'])
            ->and(array_map(static fn (object $row): array => [$row->status, $row->entry_id === null, $row->problem], iedRows('import_items')))
            ->toBe($trial ? [] : [['created', false, null], ['failed', true, __('entries.conflict_again')]])
            ->and(array_column(iedSaid(iedImport($batch, $this->writer)), 0))->toBe([$trial ? 'created' : 'skipped', 'created', 'created', 'created'])
            ->and(iedRows('entries'))->toHaveCount(4);
    })->with(['an import' => false, 'a trial' => true]);

    it('judges a post at its second try by the section its category is in by then', function (): void {
        $this->move->rollBack();
        $closed = iedCategory('muc-dong');
        app(Tenancy::class)->enter(1, fn () => ContentSection::query()->create([
            'key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $closed->id, 'permission_prefix' => 'entries', 'sort_order' => 1,
        ]));
        $post = ($this->post)('a');
        // the move brings the post's category under that of the section the plan does not give, and ends
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $e) use ($post, $closed): void {
            if ($e->connectionName === 'pgsql' && $e->connection->transactionLevel() === 0 && $this->move->transactionLevel() > 0) {
                $this->move->table('taxonomies')->where('ulid', $post->categoryUlid)->update(['parent_id' => $closed->id]);
                $this->move->commit();
            }
        });

        iedCapped(5, function () use ($post): void {
            $this->move->beginTransaction();
            try {
                $this->move->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['document_sections:1']);
                $report = iedImport([$post], $this->writer);
                expect($this->move->transactionLevel())->toBe(0);   // the first try met the move
            } finally {
                $this->move->transactionLevel() > 0 && $this->move->rollBack();
            }

            expect(iedSaid($report))->toBe([['failed', __('entries.err_plan_section_read_only', ['section' => 'Tin tức'])]])
                ->and(iedCodes($report))->toBe(['plan_full'])
                ->and(iedRows('entries'))->toBe([]);
        }, pages: 5);
    });
});

it('reads the website\'s languages again for each item', function (): void {
    $writer = iedMember();
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    // switched off by someone else while the first item is written
    iedWhenWritten('About', static fn () => DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]));

    $report = iedImport([iedPage('en/about', 'About', locale: 'en'), iedPage('en/contact', 'Contact', locale: 'en')], $writer);

    expect(array_column(iedSaid($report), 0))->toBe(['created', 'failed'])
        ->and(iedRows('entries'))->toHaveCount(1);
});

it('writes nothing while the rights would be read for another website', function (): void {
    $elsewhere = iedMember(site: 2);
    app(TeamContext::class)->force(2);
    try {
        expect(fn () => iedImport([iedPage('a')], $elsewhere))->toThrow(ImportTeamMismatch::class);
    } finally {
        app(TeamContext::class)->forget();
    }

    expect(iedRows('import_runs'))->toBe([])->and(iedRows('entries'))->toBe([]);
});

it('gives the member back without the website\'s roles, whatever came of the import', function (): void {
    $answers = static fn (User $member): array => [
        $member->relationLoaded('roles'), $member->relationLoaded('permissions'),
        app(Tenancy::class)->enter(2, static fn (): bool => $member->can('create', Entry::class)),
    ];
    $writer = iedMember();

    iedImport([iedPage('a', 'A')], $writer);
    expect($answers($writer))->toBe([false, false, false]);

    iedImport([iedPage('b', 'B')], $writer, trial: true);
    expect($answers($writer))->toBe([false, false, false]);

    $reader = iedMember(['entries.view']); // the same role, which may only look from now on
    expect(fn () => iedImport([iedPage('c', 'C')], $reader))->toThrow(AuthorizationException::class)
        ->and($answers($reader))->toBe([false, false, false]);
});

it('asks the database a fixed number of things per item', function (): void {
    $writer = iedMember();
    $batch = static fn (string $set): array => array_map(static fn (int $n): ImportedEntry => iedPage($set.$n, 'Trang '.$set.$n, parent: $n === 1 ? null : $set.'1'), range(1, 25));
    iedImport([iedPage('khoi-dong', 'Khởi động')], $writer);

    $full = countQueries(fn () => iedImport($batch('a'), $writer));
    $again = countQueries(fn () => iedImport($batch('a'), $writer));

    // measured: 757 for 25 new pages under one parent (30 each, three of them for the website's page and
    // storage totals), 261 when all are already here (10 each, three of them for the member's rights, which
    // say whether the draft may be named)
    expect($full)->toBeLessThanOrEqual(775)
        ->and($again)->toBeLessThanOrEqual(275);
});

describe('several languages of one item', function (): void {
    beforeEach(fn () => iedLanguages());

    it('are one draft, each with its own record of the import', function (): void {
        $writer = iedMember();
        $first = iedImport([iedPage('gioi-thieu')], $writer);
        $report = iedImport([
            iedLanguage('en', 'en/about', 'gioi-thieu/', 'About us', slug: 'about', excerpt: 'Short', seoDescription: 'For Google', sourcePublishedAt: new DateTimeImmutable('2020-01-02T00:00:00Z')),
        ], $writer);

        $entry = iedRows('entries');
        [$vi, $en] = iedRows('import_items');
        $text = collect(iedRows('entry_translations'))->firstWhere('locale', 'en');
        expect(iedSaid($report))->toBe([['created', null]])
            ->and($entry)->toHaveCount(1)
            ->and([$report->items[0]->entryUlid, $report->items[0]->itemUlid])->toBe([$first->items[0]->entryUlid, $en->ulid])
            ->and([$vi->locale, $en->locale, $vi->entry_id, $en->entry_id])->toBe(['vi', 'en', $entry[0]->id, $entry[0]->id])
            ->and([$en->status, $en->source_url, $en->item_kind])->toBe(['created', 'https://old.example/en/about', 'page'])
            ->and($en->source_text_hash)->not->toBeNull()
            ->and($en->source_published_at)->not->toBeNull()
            ->and([$text->title, $text->slug, $text->excerpt, $text->seo_description, $text->status])->toBe(['About us', 'about', 'Short', 'For Google', 'draft'])
            ->and(iedRows('import_runs')[1]->created_count)->toBe(1);
    });

    it('come in whatever the order of the call, four of them, one naming the next', function (array $order): void {
        $items = [
            'vi' => iedPage('a', 'A'), 'en' => iedLanguage('en', 'en/a', 'a'), 'ja' => iedLanguage('ja', 'ja/a', 'en/a'), 'zh' => iedLanguage('zh', 'zh/a', 'ja/a'),
        ];
        $report = iedImport(array_map(static fn (string $locale): ImportedEntry => $items[$locale], $order), iedMember());

        expect(iedSaid($report))->toBe(array_fill(0, 4, ['created', null]))
            // the report keeps the caller's order
            ->and(array_column($report->items, 'position'))->toBe([1, 2, 3, 4])
            ->and(array_column($report->items, 'source'))->toBe(array_map(static fn (string $locale): string => $items[$locale]->sourceUrl, $order))
            ->and(array_values(iedTexts()))->toBe([['en', 'ja', 'vi', 'zh']])
            ->and(iedRows('import_items'))->toHaveCount(4)
            ->and(array_unique(array_column(iedRows('import_items'), 'entry_id')))->toHaveCount(1);
    })->with([
        'the first language first' => [['vi', 'en', 'ja', 'zh']],
        'the first language last' => [['zh', 'ja', 'en', 'vi']],
        'mixed' => [['ja', 'vi', 'zh', 'en']],
    ]);

    it('come in with the pages they stand under, whatever the order', function (): void {
        $report = iedImport([
            iedLanguage('en', 'en/cha/con', 'cha/con'), iedPage('cha/con', 'Con', parent: 'cha'), iedLanguage('en', 'en/cha', 'cha'), iedPage('cha', 'Cha'),
        ], iedMember());

        [$parent, $child] = iedRows('entries');
        expect(iedSaid($report))->toBe(array_fill(0, 4, ['created', null]))
            ->and($child->parent_id)->toBe($parent->id)
            ->and(iedTexts())->toBe([$parent->id => ['en', 'vi'], $child->id => ['en', 'vi']]);
    });

    it('are added to a post in the category of its first language', function (): void {
        $news = iedCategory('tin-tuc');
        $report = iedImport([
            new ImportedEntry(ImportedKind::Post, 'en', 'https://old.example/en/p', 'Opening', '<p>Open</p>', translationOf: 'https://old.example/p'),
            new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/p', 'Khai trương', '<p>Mở cửa</p>', categoryUlid: $news->ulid),
            // a page is not another language of a post
            iedLanguage('ja', 'ja/p', 'p'),
        ], iedMember());

        expect(iedCodes($report))->toBe([null, null, 'translation_missing'])
            ->and(array_values(iedTexts()))->toBe([['en', 'vi']])
            ->and(iedRows('entry_taxonomies'))->toHaveCount(1);
    });

    it('may share one address, told apart by the language', function (): void {
        $report = iedImport([iedLanguage('en', 'a', 'a'), iedPage('a', 'A')], iedMember());

        expect(iedSaid($report))->toBe([['created', null], ['created', null]])
            ->and(array_values(iedTexts()))->toBe([['en', 'vi']]);
    });

    it('wait for the first one: not named here, refused in this call, or named in a ring', function (): void {
        $writer = iedMember();
        $missing = ['failed', __('import.translation_missing')];
        $report = iedImport([
            iedLanguage('en', 'en/x', 'x'),
            iedPage('b', ''), iedLanguage('en', 'en/b', 'b'),
            iedLanguage('vi', 'c', 'en/c'), iedLanguage('en', 'en/c', 'ja/c'), iedLanguage('ja', 'ja/c', 'c'),
            iedLanguage('en', 'en/d', 'en/d'),
        ], $writer);

        expect(array_values(array_diff_key(iedSaid($report), [1 => true])))->toBe(array_fill(0, 6, $missing))
            ->and(iedCodes($report))->toBe(['translation_missing', 'fields_invalid', ...array_fill(0, 5, 'translation_missing')])
            ->and(iedRows('entries'))->toBe([])
            ->and(array_unique(array_column(iedRows('import_items'), 'problem')))->toContain(__('import.translation_missing'));

        // two that name each other, as WordPress lists them, once one of them is here
        iedImport([iedPage('c', 'C')], $writer);
        expect(iedSaid(iedImport([iedLanguage('en', 'en/c', 'c'), iedLanguage('vi', 'c', 'en/c')], $writer)))->toBe([['created', null], ['skipped', __('import.source_changed')]])
            ->and(array_values(iedTexts()))->toBe([['en', 'vi']]);
    });

    it('are refused with their own reason: a bad address, a language the website lacks, a text already there', function (): void {
        $writer = iedMember();
        $report = iedImport([
            iedPage('a', 'A'), iedPage('en/a', 'A', locale: 'en', translationOf: '/a'), iedLanguage('fr', 'fr/a', 'a'),
            iedLanguage('en', 'en/a-1', 'a'), iedLanguage('en', 'en/a-2', 'a'), iedLanguage('vi', 'a-khac', 'a'),
            iedLanguage('ja', 'ja/a', 'a', html: '[vc_row]x[/vc_row]'), iedLanguage('ja', 'ja/a', 'a', title: ''),
        ], $writer);

        expect(iedCodes($report))->toBe([null, 'fields_invalid', 'language_off', null, 'language_mismatch', 'language_mismatch', 'leftover_codes', 'fields_invalid'])
            ->and($report->items[1]->problem)->toBe(__('import.translation_address_invalid'))
            ->and($report->items[4]->problem)->toBe(__('entries.lang_err_language_exists'))
            ->and(array_values(iedTexts()))->toBe([['en', 'vi']])
            ->and(collect(iedRows('entry_translations'))->firstWhere('locale', 'en')->title)->toBe('en en/a-1');
    });

    it('are not added to a page that is, or was, on the website, waits for review, is in the Trash or was deleted', function (array|string $state, string $code, string $reason): void {
        $writer = iedMember();
        $entry = iedImport([iedPage('a', 'A')], $writer)->items[0]->entryUlid;
        if (is_array($state)) {
            DB::connection('pgsql_admin')->table('entries')->where('ulid', $entry)->update($state);
        } else {
            app(Tenancy::class)->enter(1, fn () => Entry::query()->where('ulid', $entry)->sole()->{$state}());
        }

        $report = iedImport([iedLanguage('en', 'en/a', 'a')], $writer);
        expect([$report->items[0]->outcome->value, iedCodes($report)])->toBe(['failed', [$code]])
            ->and($report->items[0]->problem)->toBe(__('entries.lang_err_'.$reason))
            ->and(collect(iedRows('entry_translations'))->where('locale', 'en'))->toHaveCount(0);
    })->with([
        'on the website' => [['status' => 'published', 'published_at' => '2026-01-01T00:00:00Z'], 'entry_live', 'live'],
        'a draft again' => [['published_at' => '2026-01-01T00:00:00Z'], 'entry_live', 'has_address'],
        'waiting for review' => [['status' => 'pending'], 'entry_live', 'not_draft'],
        'in the Trash' => ['delete', 'draft_in_trash', 'trashed'],
        'deleted for good' => ['forceDelete', 'draft_deleted', 'gone'],
    ]);

    it('need the right to edit the draft they go into, not only to write a new one', function (): void {
        iedImport([iedPage('a', 'A'), iedPage('b', 'B')], iedMember());
        app(Tenancy::class)->enter(1, fn () => Entry::query()->orderByDesc('id')->firstOrFail()->delete());
        $author = iedMember(['entries.view', 'entries.create', 'entries.edit.own']);

        $report = iedImport([iedLanguage('en', 'en/a', 'a'), iedLanguage('en', 'en/b', 'b'), iedPage('c', 'C'), iedLanguage('en', 'en/c', 'c')], $author);
        // one in the Trash is not told apart to a member who may not edit it
        expect(iedSaid($report))->toBe([['failed', __('entries.err_update_forbidden')], ['failed', __('entries.err_update_forbidden')], ['created', null], ['created', null]])
            ->and(iedCodes($report))->toBe(['forbidden', 'forbidden', null, null]);

        // nor is one deleted for good, to a member who may not see the website's pages
        app(Tenancy::class)->enter(1, fn () => Entry::onlyTrashed()->sole()->forceDelete());
        $languages = [iedLanguage('en', 'en/a', 'a'), iedLanguage('en', 'en/b', 'b')];
        $unreadable = [iedLanguage('en', 'en/a', 'a', title: "A\xFF"), iedLanguage('en', 'en/b', 'b', title: "B\xFF")];
        expect(iedCodes(iedImport($languages, iedMember(['entries.create']))))->toBe(['forbidden', 'forbidden'])
            ->and(iedCodes(iedImport($unreadable, iedMember(['entries.create']))))->toBe(['fields_invalid', 'fields_invalid'])
            ->and(iedCodes(iedImport($languages, iedMember(['entries.view', 'entries.create']))))->toBe(['forbidden', 'draft_deleted']);
    });

    it('find a first language that is switched off now, and do not blame the item for a category its post lost', function (): void {
        $writer = iedMember();
        $news = iedCategory('tin-tuc');
        $post = static fn (string $locale, mixed ...$more): ImportedEntry => iedPage($locale.'/p', 'Tin '.$locale, ...['kind' => ImportedKind::Post, 'locale' => $locale, ...$more]);
        iedImport([iedPage('en/a', 'A', locale: 'en'), $post('vi', categoryUlid: $news->ulid)], $writer);
        DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
        DB::connection('pgsql_admin')->table('entry_taxonomies')->where('site_id', 1)->delete();

        $report = iedImport([iedLanguage('ja', 'ja/a', 'en/a'), $post('ja', translationOf: 'https://old.example/vi/p')], $writer);
        expect(iedSaid($report))->toBe([['created', null], ['failed', __('entries.category_required')]])
            ->and(iedCodes($report))->toBe([null, 'fields_invalid']);
    });

    it('are not counted as pages of the plan', function (): void {
        $writer = iedMember();
        iedCapped(2, function () use ($writer): void {
            $batch = [iedPage('a', 'A'), iedLanguage('en', 'en/a', 'a'), iedLanguage('ja', 'ja/a', 'a'), iedPage('b', 'B'), iedLanguage('zh', 'zh/a', 'a'), iedPage('c', 'C'), iedLanguage('en', 'en/c', 'c')];
            $trial = iedImport($batch, $writer, trial: true);

            expect(iedCodes($trial))->toBe([null, null, null, null, null, 'plan_full', 'translation_missing'])
                ->and(iedSaid(iedImport($batch, $writer)))->toBe(iedSaid($trial));
        });
    });

    it('are the same on a second call, which changes nothing', function (): void {
        $writer = iedMember();
        $batch = [iedLanguage('en', 'en/a', 'a'), iedPage('a', 'A')];
        $first = iedImport($batch, $writer);
        $left = [iedRows('entries'), iedRows('entry_translations')];

        $again = iedImport($batch, $writer);
        expect(iedSaid($again))->toBe([['skipped', __('import.already_here')], ['skipped', __('import.already_here')]])
            ->and(iedCodes($again))->toBe(['already_here', 'already_here'])
            ->and(array_column($again->items, 'entryUlid'))->toBe(array_column($first->items, 'entryUlid'))
            ->and([iedRows('entries'), iedRows('entry_translations')])->toEqual($left);
    });

    it('are tried out with the first one of the same trial, and nothing is left', function (): void {
        $writer = iedMember();
        iedImport([iedPage('co-san', 'Có sẵn')], $writer);
        $batch = [
            iedLanguage('zh', 'zh/a', 'ja/a'), iedLanguage('ja', 'ja/a', 'a'), iedPage('a', 'A', parent: 'cha'), iedPage('cha', 'Cha'), iedLanguage('en', 'en/cha', 'cha'),
            // added to a page that was here before; the language is then taken, through whichever name of the page
            iedLanguage('en', 'en/co-san', 'co-san'), iedLanguage('ja', 'ja/co-san', 'en/co-san'), iedLanguage('ja', 'ja/khac', 'co-san'), iedLanguage('ja', 'ja/khac-nua', 'en/co-san', title: ''),
            // taken too on a page of this very call
            iedLanguage('ja', 'ja/a-khac', 'zh/a'), iedLanguage('vi', 'a-khac', 'a'),
            // text that is not text is refused before the page is looked at
            iedLanguage('ja', 'ja/hong', 'a', title: "\xB1\x31"),
            // free on another page
            iedLanguage('zh', 'zh/cha', 'en/cha'),
            iedLanguage('fr', 'fr/a', 'a'), iedLanguage('en', 'en/khong-co', 'khong-co'), iedLanguage('ja', 'ja/a', 'a'),
        ];
        $before = iedTraces();
        $trial = iedImport($batch, $writer, trial: true);

        expect(iedTraces())->toBe($before)
            ->and(iedCodes($trial))->toBe([
                null, null, null, null, null, null, null, 'language_mismatch', 'language_mismatch', 'language_mismatch', 'language_mismatch', 'fields_invalid', null,
                'language_off', 'translation_missing', 'already_here',
            ])
            ->and(array_filter(array_column($trial->items, 'entryUlid')))->toBe([])
            ->and(array_filter(array_column($trial->items, 'itemUlid')))->toBe([]);

        $done = iedImport($batch, $writer);
        expect(iedSaid($done))->toBe(iedSaid($trial))
            ->and(iedCodes($done))->toBe(iedCodes($trial));
    });

    it('find nothing of another website', function (): void {
        iedLanguages(site: 2);
        iedImport([iedPage('a', 'A')], iedMember(site: 2), site: 2);

        expect(iedCodes(iedImport([iedLanguage('en', 'en/a', 'a')], iedMember())))->toBe(['translation_missing'])
            ->and(iedRows('entry_translations', 2))->toHaveCount(1)
            ->and(iedRows('entry_translations'))->toBe([])
            ->and(iedRows('entries'))->toBe([]);
    });

    it('wait for another import that writes to the same draft or the same language', function (string $holds): void {
        Exceptions::fake();
        $writer = iedMember();
        iedImport([iedPage('a', 'A')], $writer);
        $entry = iedRows('entries')[0]->id;
        config(['database.connections.ied_rival' => config('database.connections.pgsql_admin')]);
        $rival = DB::connection('ied_rival');
        $rival->beginTransaction();
        $rival->table('entries')->where('id', $entry)->lockForUpdate()->get();
        $locale = $holds === 'the same language' ? 'en' : 'ja';
        $rival->table('entry_translations')->insert(['site_id' => 1, 'entry_id' => $entry, 'locale' => $locale, 'title' => 'Rival', 'slug' => 'rival', 'status' => 'draft', 'body' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $rival->table('import_items')->insert([
            'ulid' => (string) Str::ulid(), 'site_id' => 1, 'item_kind' => 'page', 'locale' => $locale, 'source_url' => "https://old.example/{$locale}/a",
            'source_key' => DB::raw("decode('".hash('sha256', "old.example/{$locale}/a")."', 'hex')"), 'status' => 'created', 'entry_id' => $entry,
        ]);
        $hurry = true;
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $e) use (&$hurry): void {
            if ($hurry && $e->connectionName === 'pgsql') {
                $e->connection->statement("set local lock_timeout = '300ms'");
            }
        });

        try {
            expect(iedCodes(iedImport([iedLanguage('en', 'en/a', 'a')], $writer)))->toBe(['fault']);
            Exceptions::assertReported(fn (ImportFault $e): bool => str_contains($e->getMessage(), '[55P03]'));
            $rival->commit();
        } finally {
            $hurry = false;
            $rival->transactionLevel() > 0 && $rival->rollBack();
            DB::purge('ied_rival');
        }

        $after = iedImport([iedLanguage('en', 'en/a', 'a')], $writer);
        expect($after->items[0]->outcome->value)->toBe($holds === 'the same language' ? 'skipped' : 'created')
            ->and(array_values(iedTexts()))->toBe([$holds === 'the same language' ? ['en', 'vi'] : ['en', 'ja', 'vi']])
            ->and(iedRows('entries'))->toHaveCount(1);
    })->with(['the same language', 'another language']);
});

describe('the code of an answer', function (): void {
    it('says why each item was left alone or refused, in a trial as in an import', function (): void {
        $writer = iedMember();
        iedImport([iedPage('y', 'Y'), iedPage('s', 'S'), iedPage('t', 'T'), iedPage('d', 'D')], $writer);
        app(Tenancy::class)->enter(1, function (): void {
            $entries = Entry::query()->orderBy('id')->get();
            $entries[2]->delete();
            $entries[3]->forceDelete();
        });
        $batch = [
            iedPage('y', 'Y'), iedPage('s', 'S', '<p>Khác</p>'), iedPage('t', 'T'), iedPage('d', 'D'),
            iedPage('p', 'P', parent: 'khong-co'), iedPage('p2', 'P', parent: 't'),
            iedPage('b', 'B', '[vc_row]x[/vc_row]'), iedPage('l', 'L', locale: 'en'), iedPage('l2', 'L', locale: 'not a language'),
            iedPage('n', 'N', kind: ImportedKind::Post), iedPage('n2', 'N', kind: ImportedKind::Post, categoryUlid: (string) Str::ulid()),
            iedPage('n3', '', kind: ImportedKind::Post), iedPage('e', ''), iedPage('', sourceUrl: '/e'), iedPage('ok', 'Được'),
        ];
        $codes = [
            'already_here', 'source_changed', 'draft_in_trash', 'draft_deleted', 'parent_missing', 'parent_missing', 'leftover_codes', 'language_off', 'language_off',
            'category_invalid', 'category_invalid', 'fields_invalid', 'fields_invalid', 'fields_invalid', null,
        ];

        foreach ([true, false] as $trial) {
            $report = iedImport($batch, $writer, trial: $trial);
            expect(iedCodes($report))->toBe($codes)
                // a sentence and a code go together
                ->and(array_filter($report->items, static fn (ImportItemResult $item): bool => ($item->problem === null) !== ($item->code === null)))->toBe([]);
        }
    });

    it('does not tell what became of an item to a member who may not see it', function (): void {
        $batch = [iedPage('a', 'A'), iedPage('t', 'T'), iedPage('d', 'D')];
        $first = iedImport($batch, iedMember());
        app(Tenancy::class)->enter(1, function (): void {
            $entries = Entry::query()->orderBy('id')->get();
            $entries[1]->delete();
            $entries[2]->forceDelete();
        });
        // the role is the same one, with other rights each time
        $answers = static function (array $permissions, bool $trial = false) use ($batch): array {
            $report = iedImport($batch, iedMember($permissions), trial: $trial);

            return [iedCodes($report), array_column($report->items, 'entryUlid')];
        };
        [$a, $t] = array_column($first->items, 'entryUlid');

        // the Trash of a colleague is not theirs to see
        expect($answers(['entries.view', 'entries.create', 'entries.edit.own', 'entries.delete.own']))->toBe([['already_here', 'already_here', 'draft_deleted'], [$a, null, null]])
            ->and($answers(['entries.create'], trial: true))->toBe([['already_here', 'already_here', 'already_here'], [null, null, null]])
            ->and($answers(['entries.view', 'entries.create', 'entries.delete.any']))->toBe([['already_here', 'draft_in_trash', 'draft_deleted'], [$a, $t, null]])
            ->and($answers(['entries.view', 'entries.create', 'entries.edit.any']))->toBe([['already_here', 'draft_in_trash', 'draft_deleted'], [$a, $t, null]]);

        // a text changed at the source gives no hint either
        $batch = [iedPage('a', 'A 2'), iedPage('t', 'T 2'), iedPage('d', 'D 2')];
        $report = iedImport($batch, iedMember(['entries.create']));
        expect([iedCodes($report), array_column($report->items, 'entryUlid')])->toBe([['source_changed', 'source_changed', 'source_changed'], [null, null, null]]);
    });

    it('tells the plan, the member\'s rights, a closed website, a fault and a lost connection apart', function (): void {
        Exceptions::fake();
        $writer = iedMember();
        iedCapped(1, fn () => expect(iedCodes(iedImport([iedPage('1', '1'), iedPage('2', '2')], $writer)))->toBe([null, 'plan_full']));

        iedWhenWritten('Hỏng', fn () => DB::select('select 1/0'));
        iedWhenWritten('Mất', fn () => DB::select('select pg_terminate_backend(pg_backend_pid())'));
        expect(iedCodes(iedImport([iedPage('h', 'Hỏng'), iedPage('m', 'Mất'), iedPage('s', 'Sau')], $writer)))->toBe(['fault', 'connection_lost', 'connection_lost']);

        iedWhenWritten('Quyền', fn () => DB::connection('pgsql')->table('model_has_roles')->where('model_id', $writer->id)->where('site_id', 1)->delete());
        expect(iedCodes(iedImport([iedPage('q', 'Quyền'), iedPage('q2', 'Sau')], $writer)))->toBe([null, 'forbidden']);

        iedWhenWritten('Đóng', fn () => DB::connection('pgsql')->table('sites')->where('id', 1)->update(['status' => 'suspended']));
        expect(iedCodes(iedImport([iedPage('dong', 'Đóng'), iedPage('d2', 'Sau'), iedPage('d3', 'Sau')], iedMember())))->toBe([null, 'website_closed', 'website_closed']);
    });
});

it('compares the old text the caller read, not the text it sent, when it gives its hash', function (): void {
    iedLanguages(['en']);
    $writer = iedMember();
    [$old, $new] = [hash('sha256', 'bản cũ'), hash('sha256', 'bản cũ đã sửa')];
    $items = static fn (string $text, string $hash): array => [
        iedPage('a', 'A', '<p>'.$text.'</p>', sourceHash: $hash), iedLanguage('en', 'en/a', 'a', html: '<p>'.$text.'</p>', sourceHash: $hash),
    ];

    expect(iedCodes(iedImport($items('Viết lại', $old), $writer)))->toBe([null, null])
        ->and(iedCodes(iedImport($items('Viết lại lần nữa', $old), $writer)))->toBe(['already_here', 'already_here'])
        ->and(iedCodes(iedImport($items('Viết lại', $new), $writer)))->toBe(['source_changed', 'source_changed'])
        // still compared with what was imported
        ->and(iedCodes(iedImport($items('Viết lại', $old), $writer)))->toBe(['already_here', 'already_here'])
        ->and(DB::connection('pgsql_admin')->table('import_items')->selectRaw("encode(source_text_hash, 'hex') as hash")->pluck('hash')->unique()->all())->toBe([$old]);
});

describe('a call with a time to stop', function (): void {
    it('finishes the item it is at, begins no other, and goes on when it is sent again', function (bool $trial): void {
        iedLanguages(['en']);
        $writer = iedMember();
        $batch = [iedLanguage('en', 'en/a', 'a'), iedPage('a', 'A'), iedPage('b', 'B')];
        iedWhenWritten('A', fn () => $this->travel(1)->minutes());

        $report = iedImport($batch, $writer, trial: $trial, stopAt: now()->addSeconds(20));
        $left = ['not_reached', __('import.not_reached')];
        expect(iedSaid($report))->toBe([$left, ['created', null], $left])
            ->and(iedCodes($report))->toBe(['not_reached', null, 'not_reached'])
            ->and(iedRows('entries'))->toHaveCount($trial ? 0 : 1);
        if (! $trial) {
            expect(iedRows('import_runs')[0]->finished_at)->not->toBeNull()
                ->and(json_decode((string) DB::connection('pgsql_admin')->table('audit_logs')->value('meta'), true))->toMatchArray(['created' => 1, 'not_reached' => 2])
                ->and(iedCodes(iedImport($batch, $writer, stopAt: now()->addSeconds(20))))->toBe([null, 'already_here', null])
                ->and(iedRows('entries'))->toHaveCount(2);
        }
    })->with(['an import' => false, 'a trial' => true]);

    it('begins none when the time is over already', function (): void {
        expect(iedCodes(iedImport([iedPage('a', 'A')], iedMember(), stopAt: now()->subSecond())))->toBe(['not_reached'])
            ->and(iedRows('import_items'))->toBe([]);
    });
});

it('keeps the connection that sent the call in the audit, and takes only a ulid for one', function (): void {
    $writer = iedMember();
    $connection = (string) Str::ulid();
    iedImport([iedPage('a', 'A')], $writer, connection: $connection);
    iedImport([iedPage('b', 'B')], $writer);

    $meta = DB::connection('pgsql_admin')->table('audit_logs')->orderBy('id')->pluck('meta')->map(static fn ($meta): array => json_decode((string) $meta, true))->all();
    expect($meta[0]['connection'])->toBe($connection)
        ->and($meta[1])->not->toHaveKey('connection')
        ->and(fn () => iedImport([iedPage('c', 'C')], $writer, connection: '12'))->toThrow(InvalidArgumentException::class);
});

it('asks the database a fixed number of things per language', function (): void {
    iedLanguages();
    $writer = iedMember();
    iedImport([iedPage('khoi-dong', 'Khởi động')], $writer);
    // $n pages in four languages each, the languages first
    $batch = static function (string $set, int $n): array {
        $items = [];
        foreach (['zh', 'ja', 'en'] as $locale) {
            foreach (range(1, $n) as $i) {
                $items[] = iedLanguage($locale, "{$locale}/{$set}{$i}", $set.$i);
            }
        }
        foreach (range(1, $n) as $i) {
            $items[] = iedPage($set.$i, "Trang {$set}{$i}");
        }

        return $items;
    };

    foreach (['an import' => false, 'a trial' => true] as $what => $trial) {
        $asked = array_map(static fn (int $n): int => countQueries(fn () => iedImport($batch(($trial ? 't' : 'i').$n.'-', $n), $writer, trial: $trial)), [2, 4, 6]);
        $perPage = ($asked[2] - $asked[1]) / 2;

        // a page in four languages costs the same however many came before it (a little is allowed for
        // what a website asks once); measured: 107 for an import, 164 for a trial
        expect(abs($asked[2] - 2 * $asked[1] + $asked[0]))->toBeLessThanOrEqual(4, $what.': '.implode(', ', $asked))
            ->and($perPage)->toBeLessThanOrEqual($trial ? 175 : 115, $what.': '.implode(', ', $asked));
    }
});
