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
function iedImport(array $items, User $actor, int $site = 1, bool $trial = false, string $host = 'www.old.example'): ImportReport
{
    return app(ImportEntryDrafts::class)->handle($site, new ImportBatch(ImportSource::WpRest, ImportChannel::Mcp, $host, $items, $trial), $actor);
}

/** @return list<array{0: string, 1: string|null}> each item's outcome and sentence */
function iedSaid(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): array => [$item->outcome->value, $item->problem], $report->items);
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
        expect(iedSaid($report))->toBe([['created', null], ['not_reached', __('import.not_reached')], ['not_reached', __('import.not_reached')]])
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
        iedImport([iedPage('cha', 'Cha')], $b, site: 2);

        $report = iedImport([
            iedPage('con', 'Con', parent: 'cha'),
            new ImportedEntry(ImportedKind::Post, 'vi', 'https://old.example/p', 'P', '<p>x</p>', categoryUlid: $foreign->ulid),
            iedPage('cha', 'Cha'),
        ], $a);

        expect(iedSaid($report))->toBe([['failed', __('import.parent_missing')], ['failed', __('entries.category_invalid')], ['created', null]])
            ->and(iedRows('entries', 2))->toHaveCount(1)
            ->and(iedRows('import_items', 2))->toHaveCount(1)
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
    // storage totals), 186 when all are already here (7 each)
    expect($full)->toBeLessThanOrEqual(775)
        ->and($again)->toBeLessThanOrEqual(200);
});
