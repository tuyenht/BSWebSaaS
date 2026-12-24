<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\EditSession;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * Who has what open in an editor (EditPresence, edit_sessions): a person counts while they were seen in
 * the last 90 seconds, the others are told in the order they came, one website never sees another's,
 * and a day-old row is deleted at night.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->travelTo('2026-12-24 03:42:00');
});

/** A person with a role on $site. */
function epsMember(string $name, int $site = 1): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'editor-test', ['entries.view', 'entries.edit.any']));
    app(TeamContext::class)->forget();

    return $user;
}

/** Run $do with the presence of website $site. */
function epsOn(Closure $do, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, fn (): mixed => $do(app(EditPresence::class)));
}

function epsEntry(int $site = 1): int
{
    return app(Tenancy::class)->enter($site, fn (): int => Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []])->id);
}

function epsTouch(int $entry, User $user, int $site = 1): void
{
    epsOn(fn (EditPresence $presence) => $presence->touch(EditTargetKind::Entry, $entry, $user), $site);
}

/** @return list<string> the others on $entry as $viewer sees them: «name 03:42:00» */
function epsOthers(int $entry, User $viewer, int $site = 1): array
{
    $others = epsOn(fn (EditPresence $presence): array => $presence->othersOn(EditTargetKind::Entry, [$entry], $viewer), $site);

    return array_map(fn (array $other): string => $other['name'].' '.$other['since']->utc()->format('H:i:s'), $others[$entry] ?? []);
}

/** Every row, whichever website's, read past the row security. */
function epsRows(): array
{
    return DB::connection('pgsql_admin')->table('edit_sessions')->orderBy('id')->get()->all();
}

it('shows two people on the same page each other, whoever came first ahead, and nobody themselves', function (): void {
    [$hoa, $minh, $ha] = [epsMember('Lê Hoa'), epsMember('Trần Minh'), epsMember('Vũ Hà')];
    [$page, $free] = [epsEntry(), epsEntry()];
    epsTouch($page, $minh);
    $this->travel(10)->seconds();
    epsTouch($page, $hoa);

    expect(epsOthers($page, $hoa))->toBe(['Trần Minh 03:42:00'])
        ->and(epsOthers($page, $minh))->toBe(['Lê Hoa 03:42:10'])
        ->and(epsOthers($page, $ha))->toBe(['Trần Minh 03:42:00', 'Lê Hoa 03:42:10'])
        ->and(epsOn(fn (EditPresence $p): ?string => $p->heldByOther(EditTargetKind::Entry, $page, $ha)))->toBe('Trần Minh')
        ->and(epsOn(fn (EditPresence $p): ?string => $p->heldByOther(EditTargetKind::Entry, $page, $minh)))->toBe('Lê Hoa')
        ->and(epsOn(fn (EditPresence $p): ?string => $p->heldByOther(EditTargetKind::Entry, $free, $minh)))->toBeNull();
});

it('counts a person as gone 90 seconds after they were last seen, not one second before', function (): void {
    [$hoa, $minh] = [epsMember('Lê Hoa'), epsMember('Trần Minh')];
    $page = epsEntry();
    epsTouch($page, $hoa);

    $this->travel(89)->seconds();
    expect(epsOthers($page, $minh))->toBe(['Lê Hoa 03:42:00']);
    $this->travel(1)->seconds();
    expect(epsOthers($page, $minh))->toBe([])
        ->and(epsOn(fn (EditPresence $p): ?string => $p->heldByOther(EditTargetKind::Entry, $page, $minh)))->toBeNull();
});

it('keeps «since» while the beats go on, and starts it again for somebody who had been gone', function (): void {
    [$hoa, $minh] = [epsMember('Lê Hoa'), epsMember('Trần Minh')];
    $page = epsEntry();
    epsTouch($page, $hoa);
    foreach ([30, 30, 89] as $wait) {
        $this->travel($wait)->seconds();
        epsTouch($page, $hoa);
    }
    expect(epsOthers($page, $minh))->toBe(['Lê Hoa 03:42:00']);

    $this->travel(90)->seconds();
    epsTouch($page, $hoa);
    expect(epsOthers($page, $minh))->toBe(['Lê Hoa 03:45:59'])
        ->and(epsRows())->toHaveCount(1);
});

it('records a beat with one statement, which purges nothing from the edge cache', function (): void {
    $hoa = epsMember('Lê Hoa');
    $page = epsEntry();
    $sql = [];
    epsOn(function (EditPresence $presence) use ($page, $hoa, &$sql): void {
        DB::listen(function (QueryExecuted $query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $presence->touch(EditTargetKind::Entry, $page, $hoa);
    });

    expect($sql)->toHaveCount(1)
        ->and($sql[0])->toStartWith('insert into "edit_sessions"')
        ->and(EdgeCachePurges::writesPublicTable($sql[0]))->toBeFalse()
        ->and(EdgeCachePurges::NOT_SHOWN)->toContain('edit_sessions');
});

it('shares one row between two tabs of a person: closing one frees the page only until the other\'s next beat', function (): void {
    [$hoa, $minh] = [epsMember('Lê Hoa'), epsMember('Trần Minh')];
    $page = epsEntry();
    epsTouch($page, $hoa);
    epsTouch($page, $hoa);
    expect(epsRows())->toHaveCount(1)->and(epsOthers($page, $hoa))->toBe([]);

    epsOn(fn (EditPresence $p) => $p->leave(EditTargetKind::Entry, $page, $hoa));
    expect(epsOthers($page, $minh))->toBe([]);
    $this->travel(30)->seconds();
    epsTouch($page, $hoa);
    expect(epsOthers($page, $minh))->toBe(['Lê Hoa 03:42:30']);
});

it('takes away only the row of the person who leaves, on that item only', function (): void {
    [$hoa, $minh, $ha] = [epsMember('Lê Hoa'), epsMember('Trần Minh'), epsMember('Vũ Hà')];
    [$page, $second] = [epsEntry(), epsEntry()];
    foreach ([[$page, $hoa], [$page, $minh], [$second, $hoa]] as [$entry, $user]) {
        epsTouch($entry, $user);
    }

    epsOn(fn (EditPresence $p) => $p->leave(EditTargetKind::Entry, $page, $hoa));

    expect(epsOthers($page, $ha))->toBe(['Trần Minh 03:42:00'])
        ->and(epsOthers($second, $ha))->toBe(['Lê Hoa 03:42:00']);
});

it('keeps a page and a product with the same number apart', function (): void {
    [$hoa, $minh] = [epsMember('Lê Hoa'), epsMember('Trần Minh')];
    $page = epsEntry();
    $product = app(Tenancy::class)->enter(1, fn (): int => Product::query()->forceCreate(['id' => $page, 'status' => 'draft'])->id);
    epsOn(fn (EditPresence $p) => $p->touch(EditTargetKind::Product, $product, $hoa));

    expect($product)->toBe($page)
        ->and(epsOthers($page, $minh))->toBe([])
        ->and(epsOn(fn (EditPresence $p): ?string => $p->heldByOther(EditTargetKind::Product, $product, $minh)))->toBe('Lê Hoa');
});

it('answers for a page of 50 rows with one query, and asks nothing for none', function (): void {
    [$hoa, $minh, $ha] = [epsMember('Lê Hoa'), epsMember('Trần Minh'), epsMember('Vũ Hà')];
    $ids = [];
    foreach (range(1, 50) as $_) {
        $ids[] = $id = epsEntry();
        epsTouch($id, $hoa);
        epsTouch($id, $minh);
    }

    epsOn(function (EditPresence $presence) use ($ids, $ha): void {
        $others = [];
        expect(countQueries(function () use ($presence, $ids, $ha, &$others): void {
            $others = $presence->othersOn(EditTargetKind::Entry, $ids, $ha);
        }))->toBe(1)
            ->and(array_map(count(...), $others))->toEqual(array_fill_keys($ids, 2))
            ->and(countQueries(fn () => $presence->othersOn(EditTargetKind::Entry, [], $ha)))->toBe(0);
    });
});

it('never shows or touches another website\'s row, in the application or in the database', function (): void {
    [$hoa, $binh] = [epsMember('Lê Hoa'), epsMember('Bình', 2)];
    $page = epsEntry();
    epsTouch($page, $hoa);

    expect(epsOthers($page, $binh, 2))->toBe([]);
    epsOn(fn (EditPresence $p) => $p->leave(EditTargetKind::Entry, $page, $hoa), 2);
    app(Tenancy::class)->enter(2, function () use ($page, $binh): void {
        expect(DB::table('edit_sessions')->count())->toBe(0)
            ->and(DB::table('edit_sessions')->update(['seen_at' => now()->addDay()]))->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('edit_sessions')->insert(['site_id' => 1, 'entry_id' => $page, 'user_id' => $binh->id])))
            ->toThrow(QueryException::class, 'row-level security');
    });
    expect(epsRows())->toHaveCount(1);
});

it('reads nothing and writes nothing with no website', function (): void {
    [$hoa, $minh] = [epsMember('Lê Hoa'), epsMember('Trần Minh')];
    $page = epsEntry();
    epsTouch($page, $hoa);

    $presence = app(EditPresence::class);
    expect(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and($presence->othersOn(EditTargetKind::Entry, [$page], $minh))->toBe([])
        ->and($presence->heldByOther(EditTargetKind::Entry, $page, $minh))->toBeNull()
        ->and(EditSession::query()->count())->toBe(0)
        ->and(DB::table('edit_sessions')->count())->toBe(0)
        ->and(fn () => $presence->touch(EditTargetKind::Entry, $page, $minh))->toThrow(RuntimeException::class, 'No current site');
    $presence->leave(EditTargetKind::Entry, $page, $hoa);
    expect(epsRows())->toHaveCount(1);
});

it('names the platform\'s staff by what they are, never by name or e-mail, and nobody who left the website', function (): void {
    [$hoa, $gone, $blank] = [epsMember('Lê Hoa'), epsMember('Người Cũ'), epsMember(' ')];
    $staff = User::factory()->create(['name' => 'Phúc Kỹ Thuật']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    $page = epsEntry();
    foreach ([$staff, $gone, $blank] as $user) {
        epsTouch($page, $user);
    }
    app(Tenancy::class)->enter(1, fn () => $gone->syncRoles([]));
    app(TeamContext::class)->forget();

    app()->setLocale('vi');
    expect(epsOthers($page, $hoa))->toBe(['Nhân viên hỗ trợ 03:42:00', '(không tên) 03:42:00']);
});

it('is made anew for every request', function (): void {
    $first = app(EditPresence::class);
    expect(app(EditPresence::class))->toBe($first);
    app()->forgetScopedInstances();

    expect(app(EditPresence::class))->not->toBe($first)
        ->and((new ReflectionClass(EditPresence::class))->getStaticProperties())->toBe([]);
});

it('goes with the page deleted for good', function (): void {
    $page = epsEntry();
    epsTouch($page, epsMember('Lê Hoa'));
    app(Tenancy::class)->enter(1, fn () => Entry::query()->findOrFail($page)->forceDelete());

    expect(epsRows())->toBe([]);
});

/** Leaves a row of $user on a new page of $site, last seen $minutes ago; returns the page. */
function epsLeft(User $user, int $minutes, int $site = 1): int
{
    $page = epsEntry($site);
    epsTouch($page, $user, $site);
    DB::connection('pgsql_admin')->table('edit_sessions')->where('entry_id', $page)->update(['seen_at' => now()->subMinutes($minutes)]);

    return $page;
}

it('deletes at night what was not renewed for a day, on every website, and nothing newer', function (): void {
    [$hoa, $binh] = [epsMember('Lê Hoa'), epsMember('Bình', 2)];
    $day = 24 * 60;
    epsLeft($hoa, $day + 1);
    epsLeft($binh, 2 * $day, 2);
    $kept = [epsLeft($hoa, $day - 1), epsLeft($binh, 0, 2)];

    $this->artisan('presence:purge')->expectsOutputToContain('Purged 2 editor row(s)')->assertSuccessful();
    expect(array_column(epsRows(), 'entry_id'))->toBe($kept);
    $this->artisan('presence:purge')->expectsOutputToContain('Purged 0 editor row(s)')->assertSuccessful();
});

it('skips a row somebody holds at that moment instead of waiting for it', function (): void {
    $page = epsLeft(epsMember('Lê Hoa'), 30 * 60);
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        // should the purge wait after all, the server lets go of the row here and the count below is 1
        $admin->statement("set local idle_in_transaction_session_timeout = '5s'");
        $admin->select('select 1 from edit_sessions where entry_id = ? for update', [$page]);
        $this->artisan('presence:purge')->expectsOutputToContain('Purged 0 editor row(s)')->assertSuccessful();
    } finally {
        $admin->rollBack();
    }

    $this->artisan('presence:purge')->expectsOutputToContain('Purged 1 editor row(s)')->assertSuccessful();
});

it('goes on with the other websites when one fails, and says so', function (): void {
    $first = epsLeft(epsMember('Lê Hoa'), 30 * 60);
    epsLeft(epsMember('Bình', 2), 30 * 60, 2);
    Exceptions::fake();
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'delete from "edit_sessions"') && app(CurrentSite::class)->id() === 1) {
            throw new RuntimeException('delete failed');
        }
    });

    $this->artisan('presence:purge')
        ->expectsOutputToContain('Site 1: its rows are left for the next run.')
        ->expectsOutputToContain('Purged 1 editor row(s)')
        ->assertFailed();

    expect(array_column(epsRows(), 'entry_id'))->toBe([$first]);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'delete failed');
});

it('runs the purge once a night at a minute of its own', function (): void {
    $events = collect(app(Schedule::class)->events());
    $purge = $events->sole(fn ($event): bool => str_contains((string) $event->command, 'presence:purge'));
    $sameMinute = $events->filter(fn ($event): bool => $event !== $purge && preg_match('/^(\d+,)*33[,\s]/', $event->expression) === 1);

    expect($purge->expression)->toBe('33 18 * * *')
        ->and($purge->timezone)->toBe('UTC')
        ->and($purge->withoutOverlapping)->toBeTrue()
        ->and($sameMinute)->toBeEmpty();
});

/** @return array<string, mixed> */
function epsShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'columns' => collect($db->select("select column_name, data_type, is_nullable from information_schema.columns where table_name = 'edit_sessions' order by ordinal_position"))
            ->mapWithKeys(fn ($r): array => [$r->column_name => $r->data_type.($r->is_nullable === 'YES' ? ' null' : '')])->all(),
        'indexes' => collect($db->select("select indexname, indexdef from pg_indexes where tablename = 'edit_sessions' order by indexname"))
            ->mapWithKeys(fn ($r): array => [$r->indexname => (string) preg_replace('/^.* USING /', '', $r->indexdef)])->all(),
        'table' => (array) $db->selectOne("select relrowsecurity, relforcerowsecurity, array_to_string(reloptions, ' ') as options from pg_class where relname = 'edit_sessions'"),
        'policies' => collect($db->select("select policyname, qual, with_check from pg_policies where tablename = 'edit_sessions'"))->map(fn ($r): array => (array) $r)->all(),
        'fks' => collect($db->select("select confrelid::regclass::text as parent, confdeltype from pg_constraint where conrelid = 'edit_sessions'::regclass and contype = 'f' order by 1"))->pluck('confdeltype', 'parent')->all(),
        'grants' => collect($db->select("select privilege_type from information_schema.role_table_grants where table_name = 'edit_sessions' and grantee = 'app_user' order by privilege_type"))->pluck('privilege_type')->all(),
    ];
}

it('builds a table a website keeps to itself, and takes it down and up again', function (): void {
    $migration = require base_path('database/migrations/2167_01_01_000000_create_edit_sessions_table.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = epsShape();
        expect($shape['columns'])->toBe([
            'id' => 'bigint', 'site_id' => 'bigint', 'entry_id' => 'bigint null', 'product_id' => 'bigint null', 'user_id' => 'bigint',
            'started_at' => 'timestamp with time zone', 'seen_at' => 'timestamp with time zone',
        ])
            // no index holds seen_at: a renewal can then stay a heap-only update
            ->and($shape['indexes'])->toEqual([
                'edit_sessions_entry_id_idx' => 'btree (entry_id) WHERE (entry_id IS NOT NULL)',
                'edit_sessions_pkey' => 'btree (id)',
                'edit_sessions_product_id_idx' => 'btree (product_id) WHERE (product_id IS NOT NULL)',
                'edit_sessions_site_entry_user_unique' => 'btree (site_id, entry_id, user_id)',
                'edit_sessions_site_product_user_unique' => 'btree (site_id, product_id, user_id)',
                'edit_sessions_user_id_idx' => 'btree (user_id)',
            ])
            ->and($shape['table']['relrowsecurity'])->toBeTrue()
            ->and($shape['table']['relforcerowsecurity'])->toBeTrue()
            ->and($shape['table']['options'])->toContain('fillfactor=70')
            ->and($shape['policies'])->toHaveCount(1)
            ->and($shape['policies'][0]['qual'])->toContain("NULLIF(current_setting('app.current_site_id'::text, true)")
            ->and($shape['policies'][0]['with_check'])->toBe($shape['policies'][0]['qual'])
            ->and($shape['fks'])->toEqual(['entries' => 'c', 'products' => 'c', 'sites' => 'c', 'users' => 'c'])
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE']);

        foreach ([1, 2] as $_) {    // twice is harmless
            DB::transaction(function () use ($migration): void {
                $migration->down();
                // dropping it locks the four tables it refers to, reads included: never for a long wait
                expect(DB::scalar("select current_setting('lock_timeout')"))->toBe('5s');
            });
        }
        expect(DB::scalar("select to_regclass('public.edit_sessions') is null"))->toBeTrue();
        foreach ([1, 2] as $_) {
            DB::transaction(fn () => $migration->up());
        }
        expect(epsShape())->toEqual($shape);
    } finally {
        DB::transaction(fn () => $migration->up());
        DB::setDefaultConnection($previous);
    }
});

it('refuses a row about nothing, or about a page and a product at once', function (): void {
    $user = epsMember('Lê Hoa');
    $page = epsEntry();
    $product = app(Tenancy::class)->enter(1, fn (): int => Product::query()->create(['status' => 'draft'])->id);

    foreach ([[], ['entry_id' => $page, 'product_id' => $product]] as $target) {
        expect(fn () => DB::connection('pgsql_admin')->table('edit_sessions')->insert(['site_id' => 1, 'user_id' => $user->id, ...$target]))
            ->toThrow(QueryException::class, 'edit_sessions_one_target_check');
    }
});
