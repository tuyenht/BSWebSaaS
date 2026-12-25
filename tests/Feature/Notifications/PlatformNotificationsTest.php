<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Registry\PlatformNotificationKinds;
use App\Modules\Notifications\Support\PlatformNotificationFeed;
use App\Modules\Notifications\Support\PlatformNotify;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The platform console's own notices: a table without RLS, so one reader and one sender keep a person to
 * their own rows and to the kinds whose right they hold, at sending and again at reading; a notice that
 * cannot be written never stops, or quietly undoes, the work that caused it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_notifications restart identity');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function pntStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** @param  array<string, mixed>  $data */
function pntRow(User $user, string $kind = 'promotion.submitted', array $data = [], ?string $at = null): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('platform_notifications')->insert([
        'ulid' => $ulid, 'user_id' => $user->id, 'kind' => $kind, 'created_at' => $at ?? now(),
        'data' => json_encode($data + ['promotion' => (string) Str::ulid(), 'name' => 'Chào hè', 'actor' => 'Chị Hà', 'starts_at' => '2026-12-31T17:30:00+00:00']),
    ]);

    return $ulid;
}

function pntFeed(): PlatformNotificationFeed
{
    return app(PlatformNotificationFeed::class);
}

/** @return list<int> who has a row, in order */
function pntReceivers(): array
{
    return DB::connection('pgsql_admin')->table('platform_notifications')->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
}

it('keeps the kinds the table accepts, the registry and the words in step', function (): void {
    $check = (string) DB::connection('pgsql_admin')->scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'platform_notifications_kind_check'");
    preg_match_all("/'([a-z_.]+)'/", $check, $found);
    $kinds = array_keys(PlatformNotificationKinds::all());

    expect($found[1])->toEqualCanonicalizing($kinds);
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (PlatformNotificationKinds::all() as $kind => $spec) {
            expect(trans()->has("notifications.{$kind}", $locale, false))->toBeTrue("{$locale} {$kind}")
                ->and(trans()->has('admin.ntf.group.'.$spec['group'], $locale, false))->toBeTrue("{$locale} {$spec['group']}");
        }
    }
});

it('answers who holds a right the same for one person and for everyone, and nobody for a right that does not exist', function (): void {
    $people = collect(['super_admin', 'billing', 'support'])->mapWithKeys(fn (string $role): array => [$role => pntStaff($role)]);
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'owner', ['billing.manage']));
    $everyone = $people->values()->push($owner->fresh());
    $access = app(PlatformAccess::class);

    foreach ([PlatformAccess::SUPER_ADMIN, ...PermissionRegistry::PLATFORM_PERMISSIONS, 'billing.manage', 'platform.promotions.approve', ''] as $right) {
        $one = $everyone->filter(fn (User $user): bool => $access->holds($user, $right))->map(fn (User $user): int => $user->id)->values()->all();
        expect($access->holderIds($right))->toEqualCanonicalizing($one, $right);
    }
    expect($access->holderIds(PlatformAccess::SUPER_ADMIN))->toBe([$people['super_admin']->id])
        ->and($access->holderIds('platform.billing.manage'))->toEqualCanonicalizing([$people['super_admin']->id, $people['billing']->id])
        ->and($access->holderIds('platform.promotions.approve'))->toBe([])
        ->and($access->holds($people['super_admin'], 'platform.promotions.approve'))->toBeFalse();
});

it('tells everyone who holds the right but whoever did it, in one insert', function (): void {
    [$ha, $nam, $minh] = [pntStaff('super_admin'), pntStaff('super_admin'), pntStaff('super_admin')];
    pntStaff('billing');
    pntStaff('support');
    $inserts = 0;
    DB::listen(function ($query) use (&$inserts): void {
        $inserts += str_starts_with($query->sql, 'insert into "platform_notifications"') ? 1 : 0;
    });

    $told = app(PlatformNotify::class)->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', ['name' => 'Chào hè'], except: [$ha->id]);

    expect($told)->toBe(2)->and(pntReceivers())->toBe([$nam->id, $minh->id])->and($inserts)->toBe(1);
    $row = DB::connection('pgsql_admin')->table('platform_notifications')->first();
    expect(Str::isUlid((string) $row->ulid))->toBeTrue()->and($row->read_at)->toBeNull();
});

it('leaves out everyone it is told to, whatever they hold', function (): void {
    [$creator, $editor, $sender, $approver] = [pntStaff('super_admin'), pntStaff('super_admin'), pntStaff('super_admin'), pntStaff('super_admin')];
    $notify = app(PlatformNotify::class);

    expect($notify->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', [], except: [$creator->id, $editor->id, $sender->id, null]))->toBe(1)
        ->and(pntReceivers())->toBe([$approver->id])
        // one person in every part, or a part nobody is known for: still everyone else
        ->and($notify->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', [], except: [$creator->id, null, $creator->id]))->toBe(3)
        ->and($notify->user($creator->id, 'promotion.approved', [], except: [$editor->id, $creator->id]))->toBe(0);
});

it('tells nobody through a right that does not exist, nor anyone who could not read the kind', function (): void {
    pntStaff('super_admin');
    $billing = pntStaff('billing');
    $support = pntStaff('support');
    $notify = app(PlatformNotify::class);

    expect($notify->holdersOf('platform.promotions.approve', 'promotion.submitted', []))->toBe(0)
        // billing staff hold this right, but only a super admin reads the kind
        ->and($notify->holdersOf('platform.billing.manage', 'promotion.submitted', []))->toBe(1)
        ->and($notify->user($billing->id, 'promotion.submitted', []))->toBe(0)
        ->and($notify->user($support->id, 'promotion.approved', []))->toBe(0)
        ->and($notify->user(null, 'promotion.approved', []))->toBe(0)
        ->and($notify->user($billing->id, 'promotion.approved', [], except: [$billing->id]))->toBe(0)
        ->and($notify->user($billing->id, 'promotion.approved', []))->toBe(1);
});

it('takes its notices back with the work that is rolled back', function (): void {
    $super = pntStaff('super_admin');

    expect(fn () => DB::transaction(function (): void {
        app(PlatformNotify::class)->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', ['name' => 'Chào hè']);
        throw new RuntimeException('stop');
    }))->toThrow(RuntimeException::class);

    expect(pntReceivers())->toBe([])->and(pntFeed()->unreadCountUpTo($super, 100))->toBe(0);
});

it('saves the work even when its notice cannot be written, and reports the notice', function (string $kind, array $data, string $error): void {
    Exceptions::fake();
    pntStaff('super_admin');
    [$before, $after] = [Str::lower(Str::random(12)).'@example.test', Str::lower(Str::random(12)).'@example.test'];

    $told = DB::transaction(function () use ($kind, $data, $before, $after): int {
        User::factory()->create(['email' => $before]);
        $told = app(PlatformNotify::class)->holdersOf(PlatformAccess::SUPER_ADMIN, $kind, $data);
        User::factory()->create(['email' => $after]);

        return $told;
    });

    // read on another connection: the work before and after the notice was really committed
    expect($told)->toBe(0)->and(pntReceivers())->toBe([])
        ->and(DB::connection('pgsql_admin')->table('users')->whereIn('email', [$before, $after])->count())->toBe(2)
        ->and(DB::transactionLevel())->toBe(0);
    Exceptions::assertReported($error);
})->with([
    'refused by the database' => ['promotion.submitted', ['name' => "Chào\0hè"], QueryException::class],
    'an unknown kind' => ['promotion.unknown', [], InvalidArgumentException::class],
]);

it('reports a notice whose own transaction is lost, and throws nothing', function (string $lost): void {
    pntStaff('super_admin');
    Exceptions::fake();
    $fail = static fn () => throw new RuntimeException('server gone');
    $mock = Mockery::mock(DB::getFacadeRoot())->makePartial();
    if ($lost === 'at the start') {
        $mock->shouldReceive('beginTransaction')->andReturnUsing($fail);
    } else {
        $mock->shouldReceive('beginTransaction')->andReturnNull();
        $mock->shouldReceive('transactionLevel')->andReturn(1);
        $mock->shouldReceive('table')->andReturnUsing($fail);
        $mock->shouldReceive('commit')->andReturnUsing($fail);
        $mock->shouldReceive('rollBack')->andReturnUsing($fail);
    }
    DB::swap($mock);

    expect(app(PlatformNotify::class)->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', ['name' => 'Chào hè']))->toBe(0);
    Exceptions::assertReported(RuntimeException::class);
})->with(['at the start', 'half-way']);

it('leaves the caller\'s transaction alone when something fails after the notice\'s savepoint has closed', function (): void {
    Exceptions::fake();
    pntStaff('super_admin');
    $email = Str::lower(Str::random(12)).'@example.test';

    DB::transaction(function () use ($email): void {
        User::factory()->create(['email' => $email]);
        $thrown = false;
        Event::listen(TransactionCommitted::class, function () use (&$thrown): void {
            if (! $thrown && DB::transactionLevel() === 1) {
                $thrown = true;
                throw new RuntimeException('a listener failed');
            }
        });
        app(PlatformNotify::class)->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', ['name' => 'Chào hè']);

        expect($thrown)->toBeTrue()->and(DB::transactionLevel())->toBe(1);
    });

    expect(DB::connection('pgsql_admin')->table('users')->where('email', $email)->count())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

it('reads the sentence in the reader\'s language, with the day on the console\'s clock', function (): void {
    $super = pntStaff('super_admin');
    pntRow($super);
    $notice = pntFeed()->latest($super)->sole();

    expect($notice->summary())->toBe('Chị Hà gửi khuyến mại «Chào hè» chờ duyệt, bắt đầu ngày 01/01/2027.');
    app()->setLocale('en');
    expect($notice->summary())->toBe('Chị Hà sent the promotion «Chào hè» for approval. It starts on 01/01/2027.');
});

it('never reads, counts or marks another person\'s notice, even by its public id', function (): void {
    [$me, $other] = [pntStaff('super_admin'), pntStaff('super_admin')];
    $mine = pntRow($me);
    $theirs = pntRow($other);
    $feed = pntFeed();

    expect($feed->latest($me)->pluck('ulid')->all())->toBe([$mine])
        ->and($feed->page($me, null, false, 8)->pluck('ulid')->all())->toBe([$mine])
        ->and($feed->countsUpTo($me, 100, ['all' => ['kinds' => null, 'unread' => false]]))->toBe(['all' => 1])
        ->and($feed->unreadCountUpTo($me, 100))->toBe(1)
        ->and($feed->find($me, $theirs))->toBeNull()
        ->and($feed->idOfUlid($me, $theirs))->toBeNull()
        ->and($feed->page($me, null, false, 8, after: $theirs)->all())->toBe([])
        ->and($feed->matches($me, null, false, ['chao'], 100))->toHaveCount(1)
        ->and($feed->markRead($me, $theirs))->toBe(0)
        ->and($feed->markAllReadForUndo($me, now()->format('Y-m-d H:i:sP')))->toBe([1, [$mine]])
        ->and($feed->markUnreadMany($me, [$theirs]))->toBe(0)
        ->and($feed->markAllRead($me))->toBe(0)
        ->and($feed->unreadCountUpTo($other, 100))->toBe(1);
});

it('asks the right again at reading: a lost one hides its notices from every list, count and mark', function (): void {
    $person = pntStaff('super_admin');
    $asked = pntRow($person, 'promotion.submitted');
    $answered = pntRow($person, 'promotion.approved');
    expect(pntFeed()->unreadCountUpTo($person, 100))->toBe(2);

    $become = function (string $role) use ($person): User {
        app(PlatformAccess::class)->onPlatform(fn () => $person->fresh()->syncRoles([$role]));
        app(PlatformAccess::class)->forgetMemo();

        return $person->fresh();
    };

    $billing = $become('billing');
    expect(pntFeed()->latest($billing)->pluck('ulid')->all())->toBe([$answered])
        ->and(pntFeed()->unreadCountUpTo($billing, 100))->toBe(1)
        ->and(pntFeed()->find($billing, $asked))->toBeNull()
        ->and(pntFeed()->markRead($billing, $asked))->toBe(0);

    $support = $become('support');
    expect(pntFeed()->latest($support)->all())->toBe([])->and(pntFeed()->markAllRead($support))->toBe(0)
        ->and(countQueries(fn () => expect(pntFeed()->unreadCountUpTo($support, 100))->toBe(0)))->toBeLessThanOrEqual(3);
});

it('shows nothing under a website, whoever asks', function (): void {
    $super = pntStaff('super_admin');
    pntRow($super);

    app(Tenancy::class)->enter(1, function () use ($super): void {
        expect(pntFeed()->latest($super)->all())->toBe([])->and(pntFeed()->unreadCountUpTo($super, 100))->toBe(0);
    });
    expect(pntFeed()->unreadCountUpTo($super, 100))->toBe(1);
});

it('pages by keyset when every notice was written in the same moment', function (): void {
    $me = pntStaff('super_admin');
    $ulids = array_map(fn (): string => pntRow($me, at: '2026-12-20 08:00:00+00'), range(1, 20));
    $seen = [];
    $after = null;
    do {
        $page = pntFeed()->page($me, null, false, 8, after: $after)->pluck('ulid')->all();
        $seen = [...$seen, ...$page];
        $after = end($page);
    } while ($page !== []);

    expect($seen)->toBe(array_reverse($ulids));
});

it('finds a notice by its facts past the first step of the search', function (): void {
    $me = pntStaff('super_admin');
    $old = pntRow($me, data: ['name' => 'Tết Đinh Mùi']);
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        INSERT INTO platform_notifications (ulid, user_id, kind, data)
        SELECT lpad(i::text, 26, '0'), ?, 'promotion.submitted', '{"name":"Chào hè"}' FROM generate_series(1, 1000) i
        SQL, [$me->id]);

    $hits = pntFeed()->matches($me, null, false, ['tet', 'mui'], 100);
    expect(pntFeed()->rows($me, $hits)->pluck('ulid')->all())->toBe([$old])
        ->and(pntFeed()->matches($me, null, false, ['chao'], 100))->toHaveCount(100);
});

it('removes notices after 90 days, every day', function (): void {
    $me = pntStaff('super_admin');
    pntRow($me, at: now()->subDays(91)->toIso8601String());
    $kept = pntRow($me, at: now()->subDays(89)->toIso8601String());

    $this->artisan('platform-notifications:prune')->expectsOutputToContain('Removed 1 platform notices')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'platform-notifications:prune'));
    expect(PlatformNotification::query()->pluck('ulid')->all())->toBe([$kept])
        ->and($event->expression)->toBe('0 0 * * *');
});

it('removes nothing when the number of days is not a whole number from 1', function (string $command, string $days): void {
    $old = pntRow(pntStaff('super_admin'), at: now()->subDays(30)->toIso8601String());

    $this->artisan($command, ['--days' => $days])->expectsOutputToContain('Nothing was removed')->assertFailed();

    expect(PlatformNotification::query()->pluck('ulid')->all())->toBe([$old]);
})->with(['platform-notifications:prune', 'notifications:prune'])->with(['abc', '0', '1.5']);

it('lets the app change nothing of a notice but the time it was read', function (): void {
    $ulid = pntRow(pntStaff('super_admin'));
    $row = fn () => DB::table('platform_notifications')->where('ulid', $ulid);
    $other = pntStaff('support');

    foreach ([['user_id' => $other->id], ['kind' => 'promotion.approved'], ['data' => '{}']] as $change) {
        expect(fn () => DB::transaction(fn () => $row()->update($change)))->toThrow(QueryException::class, 'permission denied');
    }
    expect($row()->update(['read_at' => now()]))->toBe(1);
});

it('reads the list, the unread count and the clean-up through their indexes', function (): void {
    $me = pntStaff('super_admin');
    $newcomer = pntStaff('super_admin'); // no notice yet: without the list's index, every row of the table is read to find that out
    $others = User::factory()->count(5)->create()->pluck('id')->implode(',');
    DB::connection('pgsql_admin')->statement(<<<SQL
        INSERT INTO platform_notifications (ulid, user_id, kind, data, read_at, created_at)
        SELECT lpad(i::text, 26, '0'), CASE WHEN i % 50 = 0 THEN {$me->id} ELSE (ARRAY[{$others}])[1 + i % 5] END, 'promotion.submitted', '{}',
               CASE WHEN i % 100 > 0 THEN now() END, now() - i * interval '6 minutes'
        FROM generate_series(1, 20000) i
        SQL);
    DB::connection('pgsql_admin')->statement('ANALYZE platform_notifications');
    $plan = fn (string $sql, array $bindings): string => collect(DB::select('EXPLAIN '.$sql, $bindings))->map(fn ($line): string => (string) current((array) $line))->implode("\n");
    $ran = [];
    DB::listen(function ($query) use (&$ran): void {
        if (str_contains($query->sql, 'platform_notifications') && ! str_starts_with($query->sql, 'EXPLAIN')) {
            $ran[] = [$query->sql, $query->bindings];
        }
    });
    pntFeed()->page($newcomer, null, false, 8);
    pntFeed()->unreadCountUpTo($me, 100);
    PlatformNotification::query()->where('created_at', '<', now()->subDays(83))->delete();

    expect($ran)->toHaveCount(3)
        ->and($plan(...$ran[0]))->toContain('platform_notifications_feed')->not->toContain('Seq Scan')
        ->and($plan(...$ran[1]))->toContain('platform_notifications_unread')->not->toContain('Seq Scan')
        ->and($plan(...$ran[2]))->toContain('platform_notifications_created_at_index')->not->toContain('Seq Scan');
});

it('goes with its reader\'s account', function (): void {
    $me = pntStaff('super_admin');
    pntRow($me);
    DB::connection('pgsql_admin')->table('users')->where('id', $me->id)->delete();

    expect(pntReceivers())->toBe([]);
});

it('is dropped by down() and made again by up()', function (): void {
    $migration = require database_path('migrations/2143_01_01_000000_create_platform_notifications_table.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    DB::beginTransaction();
    try {
        $migration->down();
        $dropped = Schema::hasTable('platform_notifications');
        $migration->up();
        $made = Schema::hasTable('platform_notifications');
    } finally {
        DB::rollBack(); // the shared table itself stays as it was
        DB::setDefaultConnection($default);
    }

    expect($dropped)->toBeFalse()->and($made)->toBeTrue();
});
