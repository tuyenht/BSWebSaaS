<?php

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\RegisterMediaUpload;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\EnsureMediaFromKey;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\ObjectClaims;
use App\Modules\Media\Support\RawAddresses;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * The later look at a stored object a website seems to need no more. It deletes the object only when
 * no row of the website names it, no text holds its address and nobody is storing a file there;
 * whatever else happens the object stays, and it is looked at again a fixed number of times.
 */

const DFO_KEY = 'a/library/may-aaaaaaaaaaaa.png';

beforeEach(function (): void {
    seedTenancy();
    Storage::fake('r2');
    Queue::fake([DropFreedObjects::class]);
    Storage::disk('r2')->put(DFO_KEY, 'binary');
});

/** A row of the website naming $key. @param array<string, mixed> $attrs */
function dfoRow(string $key, array $attrs = [], int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create(array_merge([
        'collection' => 'library', 'hash' => hash('sha256', $key), 'storage_key' => $key, 'disk' => 'r2', 'mime' => 'image/png', 'size' => 6,
    ], $attrs)));
}

/** @param  list<string>  $keys */
function dfoJob(array $keys = [DFO_KEY], ?int $rowId = null, bool $texts = true, int $try = 0, int $siteId = 1, int $notBefore = 0): DropFreedObjects
{
    return new DropFreedObjects($siteId, 'r2', $keys, $rowId, $texts, $try, $notBefore);
}

function dfoRun(DropFreedObjects $job): void
{
    app()->call([$job, 'handle']);
}

/** Inserts $values into $table of the website, past every model, with only what the table requires. */
function dfoInsert(string $table, array $values, int $site = 1): int
{
    $now = $table === 'entry_revisions' ? [] : ['created_at' => now(), 'updated_at' => now()];

    return (int) DB::connection('pgsql_admin')->table($table)->insertGetId(['site_id' => $site, ...$now, ...$values]);
}

function dfoKept(string $key = DFO_KEY): bool
{
    return Storage::disk('r2')->exists($key);
}

it('deletes an object nothing names, and looks no more', function (): void {
    dfoRow('a/library/khac-bbbbbbbbbbbb.png', ['meta' => ['moved_from' => 'a/library/cu.png', 'seed_source' => 'seed/x.png']]);

    dfoRun(dfoJob());

    expect(dfoKept())->toBeFalse();
    Queue::assertNothingPushed();
});

it('does no harm when it runs twice', function (): void {
    $job = dfoJob();
    dfoRun($job);
    dfoRow(DFO_KEY); // taken again by an upload between the two
    Storage::disk('r2')->put(DFO_KEY, 'mới');

    dfoRun($job);

    expect(Storage::disk('r2')->get(DFO_KEY))->toBe('mới');
});

it('does nothing before its time, on a queue that runs its jobs at once', function (): void {
    dfoRun(dfoJob(notBefore: now()->addMinute()->getTimestamp()));

    expect(dfoKept())->toBeTrue();
    Queue::assertNothingPushed();
});

it('keeps an object a row names', function (string $how): void {
    $row = match ($how) {
        'its file' => dfoRow(DFO_KEY),
        'its file, in the Trash' => dfoRow(DFO_KEY, ['deleted_at' => now()]),
        'its old address' => dfoRow('a/library/khac.png', ['meta' => ['moved_from' => DFO_KEY]]),
        'its seed source' => dfoRow('a/library/khac.png', ['meta' => ['seed_source' => DFO_KEY]]),
        // the row the object belonged to names it again, or still as what it was made from
        'the former row, its file again' => dfoRow(DFO_KEY),
        default => dfoRow('a/library/khac.png', ['meta' => ['seed_source' => DFO_KEY]]),
    };

    dfoRun(dfoJob(rowId: str_starts_with($how, 'the former row') ? $row->id : null));

    expect(dfoKept())->toBeTrue()
        ->and(Queue::pushed(DropFreedObjects::class)->sole()->try)->toBe(1);
})->with(['its file', 'its file, in the Trash', 'its old address', 'its seed source', 'the former row, its file again', 'the former row, its seed source']);

it('does not count the former row’s own old address, nor the keys it gave up', function (): void {
    $row = dfoRow('a/library/khac.png', ['meta' => ['moved_from' => DFO_KEY, MediaKey::PREVIOUS_KEYS => [['key' => DFO_KEY, 'at' => now()->subHour()->getTimestamp()]]]]);

    dfoRun(dfoJob(rowId: $row->id));

    expect(dfoKept())->toBeFalse();
});

it('waits when the row gave the key up a moment ago', function (): void {
    $row = dfoRow('a/library/khac.png', ['meta' => [MediaKey::PREVIOUS_KEYS => [['key' => DFO_KEY, 'at' => now()->subMinutes(2)->getTimestamp()]]]]);

    dfoRun(dfoJob(rowId: $row->id));

    expect(dfoKept())->toBeTrue();
    Queue::assertPushed(DropFreedObjects::class, 1);
});

it('asks nothing of another website’s rows and texts', function (): void {
    dfoRow(DFO_KEY, [], 2);
    dfoInsert('product_translations', ['product_id' => dfoInsert('products', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz2', 'status' => 'draft'], 2),
        'locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => '<img src="/'.DFO_KEY.'">'], 2);

    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = [$query->sql, $query->bindings];
    });
    dfoRun(dfoJob());

    expect(dfoKept())->toBeFalse();
    // each look names the website itself, besides RLS
    $media = array_filter($sql, static fn (array $q): bool => str_contains($q[0], 'from "media"'));
    expect($media)->toHaveCount(2)->each(fn ($q) => $q->{0}->toContain('"site_id" = ?'));
    $search = collect($sql)->sole(static fn (array $q): bool => str_contains($q[0], 'strpos('));
    $places = count(RawAddresses::PLACES + RawAddresses::HISTORY);
    expect(preg_match_all('/select 1 from [a-z_]+ where site_id = \? and \(strpos/', $search[0]))->toBe($places)
        ->and(array_filter($search[1], static fn (mixed $b): bool => $b === 1))->toHaveCount($places)
        ->and(preg_match_all('/ limit 1\)/', $search[0]))->toBe($places + 1);
});

it('keeps an object while a text of the website holds its address', function (Closure $write): void {
    $write('https://files.example.test/cdn-cgi/image/width=800/'.DFO_KEY);

    dfoRun(dfoJob());
    expect(dfoKept())->toBeTrue();
    Queue::assertPushed(DropFreedObjects::class, 1);

    // of a file deleted for good only the rows count
    dfoRun(dfoJob(texts: false));
    expect(dfoKept())->toBeFalse();
})->with([
    'a product description' => [fn (string $a) => dfoInsert('product_translations', ['product_id' => dfoInsert('products', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz1', 'status' => 'draft', 'deleted_at' => now()]),
        'locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => '<img src="'.$a.'">'])],
    'a product translation waiting to be taken' => [fn (string $a) => dfoInsert('product_translation_drafts', ['product_id' => dfoInsert('products', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz8', 'status' => 'draft']),
        'locale' => 'en', 'name' => 'Machine', 'summary' => '<img src="'.$a.'">'])],
    'a menu link' => [fn (string $a) => dfoInsert('menu_items', ['menu_id' => dfoInsert('menus', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz3', 'handle' => 'm', 'name' => 'M']),
        'ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz4', 'link_type' => 'url', 'url' => $a])],
    'a setting, slashes escaped' => [fn (string $a) => dfoInsert('site_settings', ['group_name' => 'mail', 'key' => 'signature', 'value' => json_encode(['html' => '<a href="'.$a.'">x</a>'])])],
    'a post' => [fn (string $a) => dfoInsert('entry_translations', ['entry_id' => dfoInsert('entries', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz5', 'type' => 'post', 'status' => 'draft']),
        'locale' => 'vi', 'title' => 'T', 'slug' => 't', 'body' => json_encode(['blocks' => [['props' => ['html' => '<a href="'.$a.'">x</a>']]]])])],
    'an older version of a post' => [fn (string $a) => dfoInsert('entry_revisions', ['entry_id' => dfoInsert('entries', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz6', 'type' => 'post', 'status' => 'draft']),
        'ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz7', 'locale' => 'vi', 'kind' => 'edit', 'snapshot' => json_encode(['x' => $a])])],
]);

it('looks for the name in the address as it is, never as a pattern', function (): void {
    $key = 'a/library/may_a%-aaaa.png';
    $like = 'a/library/mayXaYY-aaaa.png';
    app(Tenancy::class)->enter(1, function () use ($key, $like): void {
        DB::table('site_settings')->insert(['site_id' => 1, 'group_name' => 'x', 'key' => 'x', 'value' => json_encode($like), 'created_at' => now(), 'updated_at' => now()]);
        expect(RawAddresses::held([$key], 5000))->toBeFalse()
            ->and(RawAddresses::held([$key, $like], 5000))->toBeTrue()
            ->and(RawAddresses::held([], 5000))->toBeFalse()
            // only the name counts: the text may hold escaped slashes, or an address from before a move
            ->and(RawAddresses::held(['b/library/'.basename($like)], 5000))->toBeTrue();
    });
});

it('counts places up to a limit, older versions left out, and gives the caller its own time limit back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        foreach (range(1, 4) as $n) {
            DB::table('site_settings')->insert(['site_id' => 1, 'group_name' => 'x', 'key' => "x{$n}", 'value' => json_encode('/'.DFO_KEY), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::statement("set local statement_timeout = '7s'");
        expect(RawAddresses::count([DFO_KEY], 5000))->toBe(4)
            ->and(RawAddresses::count([DFO_KEY], 5000, 3))->toBe(3)
            ->and(DB::scalar('show statement_timeout'))->toBe('7s');
    });
    DB::connection('pgsql_admin')->table('site_settings')->delete();
    dfoInsert('entry_revisions', ['entry_id' => dfoInsert('entries', ['ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz8', 'type' => 'post', 'status' => 'draft']),
        'ulid' => '01hzzzzzzzzzzzzzzzzzzzzzz9', 'locale' => 'vi', 'kind' => 'edit', 'snapshot' => json_encode(['x' => DFO_KEY])]);
    app(Tenancy::class)->enter(1, fn () => expect(RawAddresses::count([DFO_KEY], 5000))->toBe(0)->and(RawAddresses::held([DFO_KEY], 5000))->toBeTrue());
});

it('keeps an object when the search is stopped by its time, and the caller’s transaction goes on', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $admin->statement('lock table site_settings in access exclusive mode');
        $since = microtime(true);
        app(Tenancy::class)->enter(1, fn () => expect(RawAddresses::held([DFO_KEY], 50))->toBeNull()->and(DB::scalar('select 1'))->toBe(1));
        expect(microtime(true) - $since)->toBeLessThan(2.0);

        DB::connection()->beforeExecuting(function (string $sql, array $bindings, $connection): void {
            if (str_contains($sql, 'strpos(')) {
                $connection->getPdo()->exec('set local statement_timeout = 50');
            }
        });
        dfoRun(dfoJob());
    } finally {
        $admin->rollBack();
    }

    expect(dfoKept())->toBeTrue();
    Queue::assertPushed(DropFreedObjects::class, 1);
});

it('keeps every object when a look fails, reports it and looks again', function (string $at): void {
    Exceptions::fake();
    Storage::disk('r2')->put('a/library/hai.png', 'x');
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$armed, $at): void {
        if ($armed && str_contains($sql, $at)) {
            $armed = false;
            throw new RuntimeException('the look fails');
        }
    });

    dfoRun(dfoJob([DFO_KEY, 'a/library/hai.png']));

    // the other object of the same job has its own look
    expect(dfoKept())->toBeTrue()->and(dfoKept('a/library/hai.png'))->toBeFalse()
        ->and(Queue::pushed(DropFreedObjects::class)->sole()->keys)->toBe([DFO_KEY]);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the look fails');
})->with(['the texts' => ['strpos('], 'the claims' => ['pg_try_advisory'], 'the rows' => ['"storage_key" =']]);

it('looks again after longer and longer, then leaves the object for good', function (): void {
    dfoRow(DFO_KEY);
    $delays = [];
    $job = dfoJob();
    for ($n = 0; $n < 10; $n++) {
        dfoRun($job);
        $next = Queue::pushed(DropFreedObjects::class)->last();
        if ($next === null || $next->try !== $job->try + 1) {
            break;
        }
        $delays[] = $next->notBefore - now()->getTimestamp();
        $job = dfoJob(try: $next->try);
    }

    $sorted = $delays;
    sort($sorted);
    expect($delays)->toBe($sorted)->and(count($delays))->toBeGreaterThan(2)->toBeLessThan(10)->and(dfoKept())->toBeTrue();
});

it('never deletes a shared seed file', function (): void {
    config(['media.seed_folders' => ['a']]);

    dfoRun(dfoJob());
    DropFreedObjects::later(1, 'r2', [DFO_KEY]);

    expect(dfoKept())->toBeTrue();
    Queue::assertNothingPushed();
});

it('never fails the work that asks for it', function (): void {
    Exceptions::fake();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('the queue is down'));

    DropFreedObjects::later(1, 'r2', [DFO_KEY]);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the queue is down');
});

it('looks again when storage does not delete', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->andReturn(false);
    Storage::set('r2', $disk);

    dfoRun(dfoJob());

    Queue::assertPushed(DropFreedObjects::class, 1);
});

/*
 * A row being written cannot be seen yet. Its writer claims the key first, and an object somebody holds
 * a claim on is not deleted.
 */
it('keeps an object somebody is storing for a row not written yet', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $admin->select("select pg_advisory_xact_lock_shared(hashtext('media-object:1'), hashtext(?) & 255)", [DFO_KEY]);
        dfoRun(dfoJob());
        expect(dfoKept())->toBeTrue();
    } finally {
        $admin->rollBack();
    }
    Queue::assertPushed(DropFreedObjects::class, 1);

    dfoRun(dfoJob());
    expect(dfoKept())->toBeFalse();
});

it('holds the key while it looks at the rows and deletes', function (): void {
    $free = [];
    $admin = DB::connection('pgsql_admin');
    DB::listen(function (QueryExecuted $query) use (&$free, $admin): void {
        if (str_contains($query->sql, '"storage_key" =')) {
            $free[] = (bool) $admin->scalar("select pg_try_advisory_xact_lock_shared(hashtext('media-object:1'), hashtext(?) & 255)", [DFO_KEY]);
        }
    });

    dfoRun(dfoJob());

    expect($free)->toBe([false])->and(dfoKept())->toBeFalse();
});

it('takes only keys nobody claims, and keeps websites apart', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    $admin->select("select pg_advisory_xact_lock_shared(hashtext('media-object:1'), hashtext(?) & 255)", [DFO_KEY]);
    try {
        $taken = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => ObjectClaims::take([DFO_KEY, 'a/library/hai.png']));
        expect($taken(1))->toBe(['a/library/hai.png' => true])
            ->and($taken(2))->toBe([DFO_KEY => true, 'a/library/hai.png' => true])
            ->and(app(Tenancy::class)->enter(1, fn (): array => ObjectClaims::take([])))->toBe([]);
    } finally {
        $admin->rollBack();
    }
});

it('is told of every file being stored for a new row', function (Closure $store): void {
    $admin = DB::connection('pgsql_admin');
    $claimed = [];
    DB::listen(function (QueryExecuted $query) use (&$claimed, $admin): void {
        if (str_starts_with($query->sql, 'insert into "media"')) {
            $key = collect($query->bindings)->first(fn (mixed $b): bool => is_string($b) && str_starts_with($b, siteCode(1).'/'));
            $claimed[] = Storage::disk('r2')->exists((string) $key)
                && ! $admin->scalar("select pg_try_advisory_xact_lock(hashtext('media-object:1'), hashtext(?) & 255)", [$key]);
        }
    });

    app(Tenancy::class)->enter(1, $store);

    expect($claimed)->toBe([true]);
})->with([
    'an upload' => [fn () => app(UploadMedia::class)->handle(UploadedFile::fake()->image('may.png', 4, 4))],
    'a direct upload' => [function (): void {
        Storage::disk('r2')->put('_incoming/s1/01x.png', (string) UploadedFile::fake()->image('x.png', 5, 5)->getContent());
        Cache::put(PresignMediaUpload::ownershipKey('_incoming/s1/01x.png'), 1, 300);
        app(RegisterMediaUpload::class)->handle('_incoming/s1/01x.png', 'x.png');
    }],
    'a seed file' => [function (): void {
        Storage::disk('r2')->put('seed/nen-abcd1234.png', 'x');
        app(EnsureMediaFromKey::class)->fromSeedSource('seed/nen-abcd1234.png');
    }],
]);

it('gets the copy of an upload that rolls back, which deletes nothing itself', function (Closure $store): void {
    $before = Storage::disk('r2')->allFiles();
    expect(fn () => app(Tenancy::class)->enter(1, function () use ($store): never {
        $store();
        throw new LogicException('later work failed');
    }))->toThrow(LogicException::class, 'later work failed');

    $job = Queue::pushed(DropFreedObjects::class)->sole();
    expect(array_diff(Storage::disk('r2')->allFiles(), $before))->toContain($job->keys[0])
        ->and($job->siteId)->toBe(1)->and($job->disk)->toBe('r2');

    $this->travel(16)->minutes();
    dfoRun($job);
    expect(dfoKept($job->keys[0]))->toBeFalse();
})->with([
    'an upload' => [fn () => app(UploadMedia::class)->handle(UploadedFile::fake()->image('may.png', 4, 4))],
    'a direct upload' => [function (): void {
        Storage::disk('r2')->put('_incoming/s1/01x.png', (string) UploadedFile::fake()->image('x.png', 5, 5)->getContent());
        Cache::put(PresignMediaUpload::ownershipKey('_incoming/s1/01x.png'), 1, 300);
        app(RegisterMediaUpload::class)->handle('_incoming/s1/01x.png', 'x.png');
    }],
]);

/*
 * Every column of a website's tables that can hold text is either searched or left out for a reason:
 * a new column fails here until somebody says which.
 */
it('searches every column that can hold a file’s address, or says why not', function (): void {
    $words = 'short plain words, a name, a code or a slug: never drawn as a picture or a link';
    $derived = 'written by the platform from other data';
    $sent = 'what a visitor or a colleague sent or an event recorded: no page shows it as a picture or a link';
    $left = [
        'audit_logs' => $sent, 'form_submissions' => $sent, 'form_submission_files' => 'private lead files, another disk folder', 'workflow_log' => $sent,
        'site_notifications' => $sent, 'invitations' => $sent, 'mail_logs' => $sent, 'ai_usage_events' => $sent,
        'entry_search_words' => $derived, 'product_search_words' => $derived, 'product_site_words' => $derived, 'taxonomy_search_words' => $derived,
        'lead_search_terms' => $derived, 'contact_click_daily' => $derived, 'page_view_daily' => $derived, 'mail_daily' => $derived, 'ai_usage_holds' => $derived, 'site_counters' => $derived, 'site_near_limits' => $derived, 'routes' => $derived,
        'block_usages' => $words, 'content_blocks' => $words, 'form_placements' => $words, 'form_setting_placements' => $words, 'menu_assignments' => $words, 'menu_item_translations' => $words,
        'mediables' => $words, 'media_folders' => $words, 'model_has_permissions' => $words, 'model_has_roles' => $words, 'roles' => $words,
        'site_locales' => $words, 'workflow_states' => $words, 'workflow_transitions' => $words, 'workflows' => $words, 'tenant_probes' => $words,
        'domains' => 'host names', 'reserved_site_codes' => 'website codes', 'site_features' => 'limits and switches the platform sets',
        'site_integrations' => 'tag ids, codes and sealed keys', 'consent_notices' => $derived, 'consent_records' => $sent, 'lead_attributions' => $sent,
        'subscriptions' => 'codes and states of what a website pays for',
        'billing_checkouts' => 'codes, states and the payment gateway\'s own pay link for one payment: never a file of the media library',
        'ai_post_drafts' => 'texts AI drafted for one person, gone after seven days: no page shows them, and no picture stands in them',
        'ai_text_runs' => 'a copy of a text for AI to edit, gone after seven days: a picture in it is one of the post itself, which holds it',
        'site_exports' => 'private export files, another disk folder',
        'trial_claims' => 'a kind word and a keyed hash of an email or a phone number: never a file of the media library',
        'abuse_reports' => 'what a visitor wrote to the platform about a website: no page shows it as a picture or a link',
        'ai_topup_requests' => 'a customer\'s message and the staff\'s one line of answer, shown as plain text: never a file of the media library',
        'legal_document_details' => 'a document\'s number, the name of the body that issued it and a state word: never a file of the media library',
        'import_runs' => 'a record of one import: the old website\'s host, kinds and states: never a file of the media library',
        'import_items' => 'one page or file of an import: its address on the old website, a kind, a state and a problem word; the file it brings becomes a media row',
        'mcp_grants' => 'an outside application a member let work in the website: a public id and scope words: never a file of the media library',
        'media' => 'the rows themselves, asked by key (storage_key, moved_from, seed_source); the rest is plain words',
        'content_sections.*' => $words, 'entries.*' => $words, 'entry_drafts.*' => $words, 'entry_revisions.*' => $words, 'entry_translations.*' => $words,
        'content_block_translations.*' => $words, 'forms.*' => $words, 'form_fields.*' => $words, 'mail_templates.*' => $words, 'menu_items.*' => $words,
        'menus.*' => $words, 'product_translations.*' => $words, 'product_translation_drafts.*' => $words, 'products.*' => $words, 'redirects.*' => $words, 'site_modules.*' => $words,
        'site_profiles.*' => $words, 'site_profile_translations.*' => $words, 'site_settings.*' => $words, 'site_chrome_versions.*' => $words, 'taxonomies.*' => $words, 'taxonomy_translations.*' => $words,
    ];
    $searched = RawAddresses::PLACES + RawAddresses::HISTORY;
    // of a searched table, the columns that can hold more than short plain words, or an address, are all searched
    $long = ['text', 'jsonb', 'json'];
    $address = '/url|path|link|href|src|image|logo|avatar/';

    $rows = DB::connection('pgsql_admin')->select(<<<'SQL'
        select c.table_name as t, c.column_name as n, c.udt_name as u from information_schema.columns c
        join information_schema.columns s on s.table_schema = c.table_schema and s.table_name = c.table_name and s.column_name = 'site_id'
        join information_schema.tables x on x.table_schema = c.table_schema and x.table_name = c.table_name and x.table_type = 'BASE TABLE'
        where c.table_schema = 'public' and c.udt_name in ('text', 'varchar', 'citext', 'jsonb', 'json', 'bpchar', '_text', '_varchar')
        SQL);
    $there = [];
    $unsaid = [];
    foreach ($rows as $row) {
        $table = preg_replace('/_y\d{4}m\d{2}$/', '', $row->t);
        $there["{$table}.{$row->n}"] = true;
        if (in_array($row->n, $searched[$table] ?? [], true) || isset($left[$table])) {
            continue;
        }
        if (! isset($left["{$table}.*"]) || in_array($row->u, $long, true) || preg_match($address, $row->n) === 1) {
            $unsaid[] = "{$table}.{$row->n}";
        }
    }

    // redirects.from_path is a page's own old address, menu_items.link_type a kind;
    // name and notify_emails of a form, and a menu's languages, are words in several languages or plain lists
    // more_phones of a business is numbers and their names; the links to its app lead to Apple's and Google's stores
    expect(array_values(array_diff($unsaid, ['redirects.from_path', 'menu_items.link_type', 'forms.name', 'forms.notify_emails', 'menus.locales', 'site_profiles.business_hours', 'site_profiles.more_phones', 'site_profiles.app_store_url', 'site_profiles.google_play_url'])))->toBe([]);
    foreach ($searched as $table => $columns) {
        foreach ($columns as $column) {
            expect($there)->toHaveKey("{$table}.{$column}");
        }
    }
});
