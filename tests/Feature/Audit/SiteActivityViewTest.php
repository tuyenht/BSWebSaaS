<?php

declare(strict_types=1);

use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\SiteActivity;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A website's own activity log is read through the view `site_activity`: only the rows of the website
 * the transaction is for, none without one, never writable; and through AuditLogFilter::forSite(),
 * which no value from the browser can widen, with an allow-list of codes and details.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
});

/** @param  array<string, mixed>  $attributes */
function saRow(string $action, ?int $site, array $attributes = []): AuditLog
{
    return AuditLog::query()->create($attributes + ['action' => $action, 'site_id' => $site, 'actor_label' => null, 'meta' => []]);
}

function saOn(int $site, Closure $read): mixed
{
    return app(Tenancy::class)->enter($site, $read);
}

/** @param  array<string, mixed>  $with */
function saFilter(int $site, array $with = []): AuditLogFilter
{
    $v = $with + ['q' => '', 'groups' => [], 'sites' => [], 'people' => [], 'session' => '', 'support' => false, 'when' => '', 'from' => ''];

    return AuditLogFilter::of($v['q'], $v['groups'], $v['sites'], $v['people'], $v['when'], $v['from'], '', $v['support'], $v['session'], '')->forSite($site);
}

/**
 * @param  array<string, mixed>  $with
 * @return list<string> the codes found, in the order written
 */
function saCodes(int $site, array $with = []): array
{
    return saOn($site, fn (): array => saFilter($site, $with)->query(app(AuditCatalog::class))->orderBy('id')->pluck('action')->all());
}

function saMember(int $site, string $name, string $email): User
{
    // users outlive a test on the shared test database: a tag of its own keeps the address free
    $user = User::factory()->create(['name' => $name, 'email' => str_replace('@', '.'.Str::lower(Str::random(8)).'@', $email)]);
    $admin = DB::connection('pgsql_admin');
    $role = $admin->table('roles')->where('site_id', $site)->value('id')
        ?? $admin->table('roles')->insertGetId(['site_id' => $site, 'name' => 'nhom-'.$site, 'guard_name' => 'web', 'level' => 10]);
    $admin->table('model_has_roles')->insert(['role_id' => $role, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'site_id' => $site]);

    return $user;
}

it('holds only the rows of the website the transaction is for, and none without one', function (): void {
    saRow('cms.menu.saved', 1);
    saRow('cms.menu.deleted', 2);
    saRow('cms.menu.moved', null);

    $read = fn (string $where = ''): array => array_column(DB::select('select action from site_activity '.$where), 'action');

    expect($read())->toBe([])
        ->and(DB::transaction(function () use ($read): array {
            DB::statement("SET LOCAL app.current_site_id = ''");

            return $read();
        }))->toBe([])
        ->and(saOn(1, fn (): array => $read()))->toBe(['cms.menu.saved'])
        ->and(saOn(2, fn (): array => $read()))->toBe(['cms.menu.deleted'])
        ->and(saOn(1, fn (): array => $read('where site_id = 2')))->toBe([])
        ->and(saOn(1, fn (): array => $read('where site_id is null or true')))->toBe(['cms.menu.saved'])
        ->and(SiteActivity::query()->count())->toBe(0);
});

it('is read only, reads as the log\'s own role and lists no internal column', function (): void {
    $row = saRow('cms.menu.saved', 1);
    $may = fn (string $right): bool => (bool) DB::scalar("select has_table_privilege('app_user', 'public.site_activity', ?)", [$right]);

    expect($may('SELECT'))->toBeTrue()
        ->and(array_filter(['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'], $may))->toBe([])
        ->and(DB::scalar("select pg_get_userbyid(relowner) || ' ' || coalesce(array_to_string(reloptions, ','), 'plain') from pg_class where oid = 'public.site_activity'::regclass"))
        ->toBe('audit_owner plain')
        ->and(DB::scalar("select rolsuper or rolbypassrls or rolcanlogin from pg_roles where rolname = 'audit_owner'"))->toBeFalse()
        ->and(DB::getSchemaBuilder()->getColumnListing('site_activity'))->toEqualCanonicalizing(['id', 'ulid', 'created_at', 'action', 'site_id', 'actor_id',
            'actor_label', 'impersonator_id', 'impersonator_label', 'support_session_ulid', 'ip_address', 'user_agent', 'meta'])
        ->and(fn () => saOn(1, fn () => SiteActivity::query()->whereKey($row->id)->update(['action' => 'x'])))->toThrow(QueryException::class)
        ->and(fn () => saOn(1, fn () => SiteActivity::query()->whereKey($row->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => saOn(1, fn () => SiteActivity::query()->first()?->delete()))->toThrow(LogicException::class)
        ->and(fn () => saOn(1, fn () => (new SiteActivity(['action' => 'x']))->save()))->toThrow(LogicException::class);
});

it('cannot be widened to another website by any filter value, nor by a query for one inside another', function (): void {
    $other = (string) DB::connection('pgsql_admin')->table('sites')->where('id', 2)->value('ulid');
    $b = saMember(2, 'Trần Bình', 'binh@example.test');
    $session = str_repeat('0', 25).'1';
    saRow('cms.menu.saved', 1);
    saRow('cms.menu.deleted', 2, ['actor_id' => $b->id, 'support_session_ulid' => $session, 'impersonator_id' => $b->id, 'ip_address' => '203.0.113.9', 'meta' => ['name' => 'Bí mật']]);

    expect(saFilter(1, ['sites' => [$other, 'platform']])->sites)->toBe([])
        ->and(saCodes(1, ['sites' => [$other, 'platform']]))->toBe(['cms.menu.saved'])
        ->and(saCodes(1, ['session' => $session]))->toBe([])
        ->and(saCodes(1, ['people' => [$b->ulid]]))->toBe([])
        ->and(saCodes(1, ['support' => true]))->toBe([])
        ->and(saCodes(1, ['q' => 'bí mật']))->toBe([])
        ->and(saCodes(1, ['q' => 'Trần Bình']))->toBe([])
        ->and(saCodes(1, ['q' => '203.0.113']))->toBe([])
        ->and(saCodes(2, ['q' => 'bi mat']))->toBe(['cms.menu.deleted'])
        // a filter made for one website, run inside another's transaction
        ->and(saOn(1, fn (): int => saFilter(2)->query(app(AuditCatalog::class))->count()))->toBe(0);
});

it('shows only the codes a website may see, and never one the catalog does not know', function (): void {
    $member = saMember(1, 'Nguyễn An', 'an@example.test');
    foreach ([...array_merge(...array_values(AuditCatalog::GROUPS)), 'some.new.code'] as $code) {
        saRow($code, 1, ['actor_id' => $member->id]);
    }

    expect(saCodes(1))->toEqualCanonicalizing(array_keys(AuditCatalog::SITE_VISIBLE))
        ->and(saCodes(1, ['groups' => ['plans']]))->toEqualCanonicalizing(array_keys(AuditCatalog::SITE_VISIBLE))
        ->and(saCodes(1, ['groups' => ['new_site']]))->toBe(['provisioning.site.provisioned']);
});

it('does not name a person of another website who signed in here', function (): void {
    $stranger = saMember(2, 'Trần Bình', 'binh@example.test');
    $member = saMember(1, 'Nguyễn An', 'an@example.test');
    saRow('auth.login.succeeded', 1, ['actor_id' => $stranger->id, 'actor_label' => 'binh@example.test']);
    saRow('auth.password.changed', 1, ['actor_id' => $member->id]);

    expect(saCodes(1))->toBe(['auth.password.changed']);
});

it('takes every detail a website may not read off the row, whatever columns are read', function (): void {
    $member = saMember(1, 'Nguyễn An', 'an@example.test');
    saRow('auth.passkey.removed', 1, ['actor_id' => $member->id, 'meta' => ['hostname' => 'khach-khac.vn', 'name' => 'Khóa']]);
    saRow('tenancy.domain.taken_over', 1, ['meta' => ['hostname' => 'anvinh.vn', 'was' => 'Website khác', 'reason' => 'ghi chú', 'site' => 2]]);

    $read = fn (array $columns): array => saOn(1, fn (): array => saFilter(1)->rows()->orderBy('id')->get($columns)->map(fn (AuditLog $r): array => $r->meta)->all());

    expect($read(['*']))->toBe([[], ['hostname' => 'anvinh.vn']])
        // read without its code a row gives no detail rather than all of them
        ->and($read(['meta']))->toBe([[], []])
        ->and(saOn(1, fn (): ?AuditLog => saFilter(1)->rows()->orderByDesc('id')->first())?->meta)->toBe(['hostname' => 'anvinh.vn']);
});

it('searches only what the screen shows: no hidden detail, no email behind a name', function (): void {
    $member = saMember(1, 'Nguyễn An', 'an.rieng@example.test');
    saRow('auth.passkey.removed', 1, ['actor_id' => $member->id, 'actor_label' => 'an.rieng@example.test', 'meta' => ['hostname' => 'khach-khac.vn']]);
    saRow('tenancy.domain.verified', 1, ['actor_label' => 'console', 'meta' => ['hostname' => 'anvinh.vn', 'reason' => 'ghi chú nội bộ']]);
    saRow('cms.menu.saved', 1, ['actor_id' => 999999, 'actor_label' => 'da-xoa@example.test', 'meta' => ['name' => 'Đầu trang']]);

    expect(saCodes(1, ['q' => 'khach-khac']))->toBe([])
        ->and(saCodes(1, ['q' => 'noi bo']))->toBe([])
        ->and(saCodes(1, ['q' => 'an.rieng']))->toBe([])
        ->and(saCodes(1, ['q' => 'console']))->toBe([])
        ->and(saCodes(1, ['q' => 'nguyen an']))->toBe(['auth.passkey.removed'])
        ->and(saCodes(1, ['q' => 'anvinh.vn']))->toBe(['tenancy.domain.verified'])
        ->and(saCodes(1, ['q' => 'dau trang']))->toBe(['cms.menu.saved'])
        // the account is gone, so its label is what the list shows
        ->and(saCodes(1, ['q' => 'da-xoa@']))->toBe(['cms.menu.saved']);
});

it('stops a slow read inside the website\'s transaction and leaves both the transaction and its limit as they were', function (): void {
    saOn(1, function (): void {
        $limit = fn (): mixed => DB::scalar("select current_setting('statement_timeout')");
        $before = $limit();
        $thrown = null;
        try {
            app(BoundedRead::class)->within(fn () => DB::select('select pg_sleep(1)'), 50);
        } catch (QueryException $e) {
            $thrown = $e;
        }

        expect($thrown !== null && BoundedRead::timedOut($thrown))->toBeTrue()
            ->and($limit())->toBe($before)
            ->and(app(BoundedRead::class)->within($limit, 1234))->toBe('1234ms')
            ->and($limit())->toBe($before);
    });
    expect(fn () => app(BoundedRead::class)->within(fn (): int => 1))->toThrow(LogicException::class);
});

it('reads the list, a next page and a span of days by the website\'s index, and only the months of the span', function (): void {
    // mid-afternoon at the website: just after its midnight «today» holds a row or two, and the time index alone is
    // then the cheaper way to them. Mid-month too: on its first days the month's own part of the log holds so few
    // rows that reading all of it is the cheaper way.
    $this->travelTo(CarbonImmutable::now('Asia/Ho_Chi_Minh')->day(15)->setTime(15, 0));
    $admin = DB::connection('pgsql_admin');
    $admin->statement(<<<'SQL'
        insert into audit_logs (ulid, action, actor_id, site_id, meta, created_at)
        select lpad(g::text, 26, '0'), 'cms.menu.saved', 1000000000 + g % 500, 1 + g % 50, '{}', ?::timestamptz - g * interval '4 minutes'
        from generate_series(1, 20000) g
    SQL, [now()->utc()->format('Y-m-d H:i:sP')]);
    $admin->statement('analyze audit_logs');

    $plan = fn (Closure $shape): string => saOn(1, function () use ($shape): string {
        $query = $shape(saFilter(1))->orderByDesc('created_at')->orderByDesc('id')->limit(21)->select(['id', 'ulid', 'created_at', 'action', 'meta']);

        return implode("\n", array_map(fn (object $line): string => (string) current((array) $line), DB::select('explain (costs off) '.$query->toSql(), $query->getBindings())));
    });
    $catalog = app(AuditCatalog::class);
    $at = now()->subDay()->format('Y-m-d H:i:sP');
    $months = fn (string $text): int => (int) preg_match_all('/audit_logs_y\d{4}m\d{2}_site_id_created_at_idx/', $text);

    $list = $plan(fn (AuditLogFilter $f) => $f->query($catalog));
    $next = $plan(fn (AuditLogFilter $f) => AuditLogFilter::past($f->query($catalog), $at, 5, false));
    $days = $plan(fn () => saFilter(1, ['when' => 'today'])->query($catalog));
    $all = (int) DB::connection('pgsql_admin')->scalar("select count(*) from pg_inherits where inhparent = 'public.audit_logs'::regclass");

    foreach ([$list, $next, $days] as $text) {
        // the website and the time bound the index; nothing reads a whole month
        expect($text)->toMatch('/audit_logs_y\d{4}m\d{2}_site_id_created_at_idx[^\n]*\n\s*Index Cond: \(+site_id = /')->not->toContain('Seq Scan on audit_logs_'.now('UTC')->format('\yY\mm'));
    }
    expect($next)->toContain('created_at <= ')
        ->and($days)->toContain('created_at >= ')
        ->and($months($list))->toBeGreaterThan(0)
        ->and(substr_count($days, 'audit_logs_y'))->toBeLessThan($all);
});

it('reads a page of a long log, either way round, and a chunk of its file from the index, never the whole log', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement(<<<'SQL'
        insert into audit_logs (ulid, action, actor_id, site_id, meta, created_at)
        select lpad(g::text, 26, '0'), 'cms.menu.saved', 1000000000 + g % 500, 1 + (g % 10 = 0)::int, '{}', now() - g * interval '90 seconds'
        from generate_series(1, 60000) g
    SQL);
    $admin->statement('analyze audit_logs');
    $catalog = app(AuditCatalog::class);
    $page = ['id', 'ulid', 'created_at', 'action', 'actor_id', 'actor_label', 'ip_address', 'user_agent', 'meta'];

    foreach (['desc' => 21, 'asc' => 21, 'chunk' => 1000] as $shape => $limit) {
        $direction = $shape === 'asc' ? 'asc' : 'desc';
        $read = saOn(1, function () use ($catalog, $page, $direction, $limit): object {
            $query = saFilter(1)->query($catalog)->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($limit)->select($page);
            $plan = json_decode((string) DB::scalar('explain (analyze, timing off, format json) '.$query->toSql(), $query->getBindings()), true, flags: JSON_THROW_ON_ERROR);
            $rows = 0;
            $sorted = 0;
            $walk = function (array $node) use (&$walk, &$rows, &$sorted): void {
                if (str_starts_with((string) ($node['Relation Name'] ?? ''), 'audit_logs')) {
                    $rows += ($node['Actual Rows'] + ($node['Rows Removed by Filter'] ?? 0)) * $node['Actual Loops'];
                }
                if ($node['Node Type'] === 'Sort') {
                    $sorted = max($sorted, $node['Plans'][0]['Actual Rows']);
                }
                array_map($walk, $node['Plans'] ?? []);
            };
            $walk($plan[0]['Plan']);

            return (object) ['rows' => $rows, 'sorted' => $sorted];
        });

        // 54,000 rows are the website's; the index gives them in order, so only the page is read, and at
        // most the few rows of a month that has just begun are sorted
        expect($read->sorted)->toBeLessThan($limit * 3, $shape)->and($read->rows)->toBeLessThan($limit * 3, $shape);
    }
});
