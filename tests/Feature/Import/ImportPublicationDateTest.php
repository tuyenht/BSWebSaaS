<?php

use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\PublishScheduledEntry;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportEntryDrafts;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportedKind;
use App\Modules\Import\Enums\ImportSource;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Models\Workflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * An entry brought from an old website is dated by the day it was first published there when a person
 * puts it live and it has no date of its own here: the earliest of its languages, never a day to come,
 * never another website's row.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->travelTo(CarbonImmutable::parse('2026-06-15T09:00:00Z'));
});

/** A member of website 1 who imports, edits and publishes. */
function ipdEditor(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'ipd-editor', [
        'entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit', 'entries.approve', 'entries.review',
    ]));

    return $user->fresh() ?? $user;
}

/** A page of the old website at /$path, first published there at $date. */
function ipdPage(string $path, ?string $date, string $locale = 'vi', ?string $of = null): ImportedEntry
{
    return new ImportedEntry(
        kind: ImportedKind::Page, locale: $locale, sourceUrl: 'https://old.example/'.$path, title: 'Trang '.$path, html: '<p>Chào bạn</p>',
        translationOf: $of === null ? null : 'https://old.example/'.$of,
        sourcePublishedAt: $date === null ? null : new DateTimeImmutable($date),
    );
}

/**
 * Bring the pages in as drafts of website 1; returns the entry of the first.
 *
 * @param  list<ImportedEntry>  $pages
 */
function ipdImport(array $pages, User $actor): int
{
    app(ImportEntryDrafts::class)->handle(1, new ImportBatch(ImportSource::WpRest, ImportChannel::Mcp, 'www.old.example', $pages, false), $actor);

    return (int) DB::connection('pgsql_admin')->table('import_items')->where('site_id', 1)->whereNotNull('entry_id')->orderBy('id')->value('entry_id');
}

function ipdPublish(int $entry, User $actor, string $locale = 'vi'): void
{
    app(Tenancy::class)->enter(1, fn () => app(PublishEntry::class)->handle(Entry::query()->findOrFail($entry), $locale, $actor));
}

/** The stored publication date, in UTC. */
function ipdDate(int $entry): ?string
{
    $date = DB::connection('pgsql_admin')->table('entries')->where('id', $entry)->value('published_at');

    return $date === null ? null : CarbonImmutable::parse($date)->utc()->format('Y-m-d H:i:s');
}

/** Run $then and count the reads of the imported rows. */
function ipdReads(Closure $then): int
{
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += str_contains($query->sql, 'import_items') ? 1 : 0;
    });
    $then();

    return $reads;
}

it('dates an imported page by its original day when it is published', function (): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', '2019-05-01T08:00:00+07:00')], $editor);

    expect(ipdDate($entry))->toBeNull()
        ->and(ipdReads(fn () => ipdPublish($entry, $editor)))->toBe(1)
        ->and(ipdDate($entry))->toBe('2019-05-01 01:00:00');
});

it('dates it the same when a workflow stage puts it live', function (): void {
    $editor = ipdEditor();
    // a post: a workflow governs a content section, which a post joins through its category
    $category = app(Tenancy::class)->enter(1, function (): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id]);

        return $category;
    });
    $entry = ipdImport([new ImportedEntry(
        ImportedKind::Post, 'vi', 'https://old.example/a', 'Tin cũ', '<p>Chào bạn</p>',
        categoryUlid: $category->ulid, sourcePublishedAt: new DateTimeImmutable('2019-05-01T01:00:00Z'),
    )], $editor);

    app(Tenancy::class)->enter(1, function () use ($entry, $editor): void {
        $workflow = Workflow::query()->create(['key' => 'ipd', 'name' => 'Duyệt', 'applies_to_type' => 'tin-tuc', 'template' => 'editorial', 'is_active' => true]);
        foreach ([['key' => 'draft', 'label' => 'Bản nháp', 'is_initial' => true], ['key' => 'published', 'label' => 'Đã đăng', 'is_published' => true]] as $state) {
            $workflow->states()->create($state);
        }
        $workflow->transitions()->create(['key' => 'approve', 'label' => 'Duyệt đăng', 'from_state' => 'draft', 'to_state' => 'published', 'required_permission' => 'entries.approve']);

        app(ApplyEntryWorkflowTransition::class)->handle(Entry::query()->findOrFail($entry), 'vi', $editor, 'approve');
    });

    expect(ipdDate($entry))->toBe('2019-05-01 01:00:00');
});

it('takes the earliest day of the languages, whichever is published', function (): void {
    $editor = ipdEditor();
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $entry = ipdImport([
        ipdPage('a', '2020-03-02T00:00:00Z'),
        ipdPage('en/a', '2018-01-01T00:00:00Z', 'en', 'a'),
    ], $editor);

    ipdPublish($entry, $editor);

    expect(DB::connection('pgsql_admin')->table('import_items')->where('entry_id', $entry)->count())->toBe(2)
        ->and(ipdDate($entry))->toBe('2018-01-01 00:00:00');
});

it('takes today when the old website’s day is still to come or unknown', function (?string $original): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', '2019-05-01T00:00:00Z')], $editor);
    DB::connection('pgsql_admin')->table('import_items')->where('entry_id', $entry)->update(['source_published_at' => $original]);

    ipdPublish($entry, $editor);

    expect(ipdDate($entry))->toBe('2026-06-15 09:00:00');
})->with(['to come' => ['2027-01-01T00:00:00Z'], 'none' => [null]]);

it('takes today for an entry that was not imported', function (): void {
    $editor = ipdEditor();
    $entry = app(Tenancy::class)->enter(1, function (): int {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft']);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Mới', 'slug' => 'moi', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry->id;
    });

    ipdPublish($entry, $editor);

    expect(ipdDate($entry))->toBe('2026-06-15 09:00:00');
});

it('never reads the row of another website', function (): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', null)], $editor);
    DB::connection('pgsql_admin')->table('import_items')->insert([
        'ulid' => (string) Str::ulid(), 'site_id' => 2, 'item_kind' => 'page', 'locale' => 'vi', 'source_url' => 'https://other.example/a',
        'source_key' => DB::raw("decode('".hash('sha256', 'other')."', 'hex')"), 'source_published_at' => '2001-01-01T00:00:00Z', 'entry_id' => $entry, 'status' => 'created',
    ]);

    ipdPublish($entry, $editor);

    expect(ipdDate($entry))->toBe('2026-06-15 09:00:00');
});

it('keeps a date of its own, or replaces one to come by today, without asking the old website', function (string $own, string $stored): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', '2019-05-01T00:00:00Z')], $editor);
    DB::connection('pgsql_admin')->table('entries')->where('id', $entry)->update(['published_at' => $own]);

    expect(ipdReads(fn () => ipdPublish($entry, $editor)))->toBe(0)
        ->and(ipdDate($entry))->toBe($stored);
})->with([
    'past' => ['2024-02-03T04:05:06Z', '2024-02-03 04:05:06'],
    'to come' => ['2027-01-01T00:00:00Z', '2026-06-15 09:00:00'],
]);

it('leaves a scheduled publish on the slot a person chose', function (): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', '2019-05-01T00:00:00Z')], $editor);
    app(Tenancy::class)->enter(1, fn () => app(TransitionEntryStatus::class)
        ->handle(Entry::query()->findOrFail($entry), EntryStatus::Scheduled, $editor, now()->addDay()));
    $this->travel(2)->days();

    app(Tenancy::class)->enter(1, fn () => app(PublishScheduledEntry::class)->handle(Entry::query()->findOrFail($entry)));

    expect(ipdDate($entry))->toBe('2026-06-16 09:00:00');
});

it('keeps the original day when it is taken back to a draft and published again', function (): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', '2019-05-01T00:00:00Z')], $editor);
    ipdPublish($entry, $editor);
    app(Tenancy::class)->enter(1, fn () => app(TransitionEntryStatus::class)->handle(Entry::query()->findOrFail($entry), EntryStatus::Draft, $editor));
    expect(ipdDate($entry))->toBe('2019-05-01 00:00:00');

    expect(ipdReads(fn () => ipdPublish($entry, $editor)))->toBe(0)
        ->and(ipdDate($entry))->toBe('2019-05-01 00:00:00');
});

it('takes the original day when a schedule is called off and it is published by hand', function (): void {
    $editor = ipdEditor();
    $entry = ipdImport([ipdPage('a', '2019-05-01T00:00:00Z')], $editor);
    app(Tenancy::class)->enter(1, function () use ($entry, $editor): void {
        app(TransitionEntryStatus::class)->handle(Entry::query()->findOrFail($entry), EntryStatus::Scheduled, $editor, now()->addDay());
        app(TransitionEntryStatus::class)->unschedule(Entry::query()->findOrFail($entry), $editor);
    });
    expect(ipdDate($entry))->toBeNull();

    ipdPublish($entry, $editor);

    expect(ipdDate($entry))->toBe('2019-05-01 00:00:00');
});
