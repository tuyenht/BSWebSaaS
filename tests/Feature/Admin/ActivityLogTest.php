<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\AuditExportController;
use App\Modules\Admin\Livewire\Activity\Index;
use App\Modules\Admin\Livewire\Platform\Audit\Index as ConsoleIndex;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\AuditCsvExport;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Admin\Support\SiteDomains;
use App\Modules\Audit\AuditService;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Jobs\ProbeDomain;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\FakeDns;

/*
 * «Nhật ký hoạt động» of a website and its spreadsheet: website A's reader never meets a row, a name or
 * a detail of website B or of the platform, nor an action the platform keeps to itself, wherever they
 * look; and every request asks again whether they may read the log.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    // what the browser sends for the screen's own link; the tests that check this header unset it
    $this->withHeader('Sec-Fetch-Site', 'same-origin');
});

/** @param  list<string>  $permissions */
function actMember(int $site, string $name, array $permissions = ['activity.view']): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'nhom-'.Str::lower(Str::random(6)), $permissions));

    return $user->fresh() ?? $user;
}

/** @param  array<string, mixed>  $attributes */
function actRow(string $action, ?int $site, array $attributes = []): AuditLog
{
    return AuditLog::query()->create($attributes + ['action' => $action, 'site_id' => $site, 'actor_label' => null, 'meta' => []]);
}

/**
 * The screen of website 1 as $user has it open, inside its transaction as a request is.
 *
 * @param  Closure(Testable<Index>): mixed  $look
 */
function actScreen(User $user, Closure $look): mixed
{
    return app(Tenancy::class)->enter(1, fn () => $look(Livewire::actingAs($user)->test(Index::class)));
}

/** @param  array<string, mixed>  $query */
function actCsv(User $user, array $query = [], string $host = 'a.test'): TestResponse
{
    return test()->actingAs($user)->get('http://'.$host.'/admin/activity/export'.($query === [] ? '' : '?'.http_build_query($query)));
}

function actText(TestResponse $file): string
{
    return mb_convert_encoding(substr($file->assertOk()->streamedContent(), 2), 'UTF-8', 'UTF-16LE');
}

/** Takes every permission of $user away on website 1, as an owner editing the role does. */
function actRevoke(User $user): void
{
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $user->id)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    auth()->setUser($user->fresh() ?? $user);
}

/**
 * Website A's rows beside those it must never show: website B's, the platform's, and an action of A
 * the platform keeps to itself.
 *
 * @return array{reader: User, bob: User, staff: User, own: AuditLog, b: AuditLog, platform: AuditLog, hidden: AuditLog, session: string}
 */
function actTwoSites(): array
{
    $reader = actMember(1, 'Ngọc Anh');
    $bob = actMember(2, 'Bùi Văn Bờ');
    $staff = User::factory()->create(['name' => 'Phan Nền Tảng']);
    $session = (string) Str::ulid();

    return [
        'reader' => $reader, 'bob' => $bob, 'staff' => $staff, 'session' => $session,
        'own' => actRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'ip_address' => '10.1.1.1', 'meta' => ['name' => 'menu-của-a']]),
        'b' => actRow('cms.menu.saved', 2, ['actor_id' => $bob->id, 'ip_address' => '10.2.2.2', 'support_session_ulid' => $session, 'meta' => ['name' => 'menu-của-b']]),
        'platform' => actRow('cms.menu.deleted', null, ['actor_id' => $staff->id, 'ip_address' => '10.3.3.3', 'meta' => ['name' => 'menu-nền-tảng']]),
        'hidden' => actRow('auth.login.failed', 1, ['actor_id' => $staff->id, 'ip_address' => '10.4.4.4', 'meta' => ['name' => 'việc-ẩn']]),
    ];
}

const ACT_FOREIGN = ['menu-của-b', 'menu-nền-tảng', 'việc-ẩn', 'Bùi Văn Bờ', 'Phan Nền Tảng', '10.2.2.2', '10.3.3.3', '10.4.4.4'];

it('shows a website its own rows only, on the list, in the filters and to every search', function (): void {
    $s = actTwoSites();

    actScreen($s['reader'], function (Testable $page) use ($s): void {
        $page->assertSee('menu-của-a')->assertSee('Ngọc Anh');
        foreach (ACT_FOREIGN as $text) {
            $page->assertDontSee($text);
        }
        expect($page->viewData('rows')->pluck('ulid')->all())->toBe([$s['own']->ulid])
            ->and(array_column($page->viewData('peopleChoices'), 'label'))->toBe(['Ngọc Anh'])
            ->and($page->viewData('siteChoices'))->toBe([]);

        // a word only a foreign or hidden row holds finds nothing at all
        foreach (['menu-của-b', 'menu-nền-tảng', 'việc-ẩn', 'Bùi Văn', 'Phan Nền', '10.2.2', '10.3.3', '10.4.4'] as $q) {
            expect($page->set('q', $q)->viewData('rows')->count())->toBe(0, $q);
        }
        expect($page->set('q', 'menu-của')->viewData('rows')->pluck('ulid')->all())->toBe([$s['own']->ulid]);
    });
});

it('has no Website column, filter or detail, no «Dọn nhật ký» and no plans group', function (): void {
    $s = actTwoSites();

    actScreen($s['reader'], function (Testable $page) use ($s): void {
        $page->call('openDetail', $s['own']->ulid)
            ->assertSee(__('admin.audit.d_target'))
            ->assertDontSee(__('admin.audit.purge.open'))
            ->assertDontSee(__('admin.audit.group.plans'))
            ->assertDontSee(__('admin.audit.site_search'));
        expect($page->html())->not->toMatch('/<(dt|span)[^>]*>\s*Website\s*</u')
            ->and($page->viewData('openRow')->ulid)->toBe($s['own']->ulid);
    });
});

it('opens no foreign or hidden row, and answers as it does for a row that does not exist', function (): void {
    $s = actTwoSites();

    actScreen($s['reader'], function (Testable $page) use ($s): void {
        foreach ([$s['b']->ulid, $s['platform']->ulid, $s['hidden']->ulid, (string) Str::ulid()] as $ulid) {
            $page->call('openDetail', $ulid)->assertSet('open', '');
            expect($page->viewData('openRow'))->toBeNull();
            // a page cannot start from one either: the first page shows
            foreach (['older', 'newer'] as $page_) {
                $page->call($page_, $ulid)->assertSet('after', '')->assertSet('before', '');
                expect($page->viewData('rows')->pluck('ulid')->all())->toBe([$s['own']->ulid]);
            }
        }
        // nor does another website's support session list anything
        expect($page->set('session', $s['session'])->viewData('rows')->count())->toBe(0);
    });
});

it('tells nothing about a person whose rows this website may not see', function (): void {
    $s = actTwoSites();

    actScreen($s['reader'], function (Testable $page) use ($s): void {
        $answers = [];
        foreach ([$s['bob']->ulid, $s['staff']->ulid, (string) Str::ulid()] as $ulid) {
            $page->set('people', [$ulid]);
            $answers[] = [$page->viewData('rows')->count(), $page->viewData('peopleChoices'), str_replace($ulid, 'X', strip_tags($page->html()))];
            $page->assertSee(__('admin.audit.chip_person', ['name' => '—']));
        }
        expect($answers[0])->toBe($answers[2])->and($answers[1])->toBe($answers[2])
            ->and($answers[2][0])->toBe(0);

        // one whose rows are here keeps the name even when the other filters leave no row
        $page->set('people', [$s['reader']->ulid])->set('q', 'không-có-gì');
        $page->assertSee(__('admin.audit.chip_person', ['name' => 'Ngọc Anh']));
    });
});

it('puts no database id in the page or in what the browser keeps', function (): void {
    $admin = DB::connection('pgsql_admin');
    foreach (['users' => 880000000, 'audit_logs' => 770000000] as $table => $from) {
        $admin->select("select setval(pg_get_serial_sequence('{$table}', 'id'), greatest((select coalesce(max(id), 0) from {$table}), {$from}))");
    }
    $s = actTwoSites();
    actRow('cms.menu.saved', 1, ['actor_id' => $s['reader']->id, 'meta' => ['name' => 'thứ hai', 'menu_id' => 660000001]]);
    $ids = ['660000001', (string) $s['reader']->id, (string) $s['own']->id, (string) $s['bob']->id];
    expect($ids[1])->toStartWith('88')->and($ids[2])->toStartWith('77');

    $query = ['open' => $s['own']->ulid, 'people' => [$s['reader']->ulid]];
    $html = $this->actingAs($s['reader'])->get('http://a.test/admin/activity?'.http_build_query($query))->assertOk()->getContent();
    $file = actText(actCsv($s['reader']));
    expect($file)->toContain('menu-của-a');
    foreach ($ids as $id) {
        expect($html)->not->toContain($id)->and($file)->not->toContain($id);
    }
});

it('draws the board\'s card and reads no row for a member without the permission', function (): void {
    $s = actTwoSites();
    $editor = actMember(1, 'Biên Tập', ['entries.view']);

    DB::enableQueryLog();
    $html = $this->actingAs($editor)->get('http://a.test/admin/activity?open='.$s['own']->ulid)->assertOk()->getContent();
    $reads = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'site_activity') || str_contains($sql, 'audit_logs'));
    DB::disableQueryLog();

    expect($html)->toContain('Bạn chưa được xem nhật ký', 'Chỉ Chủ website và Quản trị xem được nhật ký hoạt động. Nhờ chủ website nếu bạn cần xem.')
        ->not->toContain('menu-của-a')
        ->and($reads)->toBe([]);
    actCsv($editor)->assertForbidden();
    // a member of website B holds the permission there, not here
    actCsv($s['bob'])->assertForbidden();
    expect(AuditLog::query()->where('action', 'like', '%export%')->count())->toBe(0);
});

it('refuses every action once the permission is taken away, and the file with it', function (string $method, array $arguments): void {
    $s = actTwoSites();

    actScreen($s['reader'], function (Testable $page) use ($s, $method, $arguments): void {
        actRevoke($s['reader']);
        $page->call($method, ...$arguments)->assertForbidden();
    });
    actCsv($s['reader']->fresh())->assertForbidden();
})->with([
    ['$refresh', []], ['$set', ['q', 'menu']], ['setSort', ['old']], ['older', ['x']], ['newer', ['x']], ['clearFilters', []], ['clearSearch', []],
    ['clearWhen', []], ['removeGroup', ['content']], ['removePerson', ['x']], ['clearSupport', []], ['clearSession', []],
    ['openDetail', ['x']], ['closeDetail', []], ['showSession', []],
]);

it('lists every action of the screen in the check above', function (): void {
    $own = array_filter((new ReflectionClass(Index::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $m): bool => str_contains((string) $m->getFileName(), 'app/Modules/Admin/Livewire'));

    expect(array_map(fn (ReflectionMethod $m): string => $m->getName(), $own))->toEqualCanonicalizing([
        'boot', 'hydrate', 'render', 'updated', // Livewire's own hooks: never called from the browser
        'setSort', 'older', 'newer', 'clearFilters', 'clearSearch', 'clearWhen', 'removeGroup', 'removePerson', 'clearSupport', 'clearSession',
        'openDetail', 'closeDetail', 'showSession',
    ]);
});

it('drops what the screen does not know, whatever type the browser sends', function (): void {
    $s = actTwoSites();

    actScreen($s['reader'], function (Testable $page) use ($s): void {
        $page->set('groups', ['plans', 'nope', ['x'], 5])->assertSet('groups', [])
            ->set('people', [['x'], 7, 'not-a-ulid', $s['reader']->ulid])->assertSet('people', [$s['reader']->ulid])
            ->call('removePerson', $s['reader']->ulid)->assertSet('people', [])
            ->set('when', 'forever')->assertSet('when', '')
            ->set('per', 5000)->assertSet('per', 20)
            ->set('open', '1')->assertSet('open', '')
            ->set('q', str_repeat('a', 500))->assertSet('q', str_repeat('a', 100));
    });
    // the console's Website filter means nothing in this address
    $html = $this->actingAs($s['reader'])->get('http://a.test/admin/activity?'.http_build_query(['sites' => ['platform', 'SITEB000000000000000000001']]))->assertOk()->getContent();
    expect($html)->toContain('menu-của-a')->not->toContain('menu-của-b')->not->toContain('menu-nền-tảng');
});

it('pages by the last row seen, never counting the log', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    foreach (range(1, 25) as $i) {
        actRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => sprintf('dòng-%02d', $i)], 'created_at' => now()->subMinutes(100 - $i)]);
        actRow('cms.menu.saved', 2, ['meta' => ['name' => 'của-b'], 'created_at' => now()->subMinutes(100 - $i)]);
    }

    actScreen($reader, function (Testable $page): void {
        $page->set('per', 10);
        $names = fn (): array => $page->viewData('rows')->map(fn (AuditLog $r): string => $r->meta['name'])->all();
        $expected = array_map(fn (int $i): string => sprintf('dòng-%02d', $i), range(25, 1));

        DB::flushQueryLog();
        DB::enableQueryLog();
        expect($names())->toBe(array_slice($expected, 0, 10));
        $page->call('older', $page->viewData('older'));
        expect($names())->toBe(array_slice($expected, 10, 10));
        $page->call('older', $page->viewData('older'));
        expect($names())->toBe(array_slice($expected, 20))->and($page->viewData('older'))->toBeNull();
        $page->call('newer', $page->viewData('newer'));
        expect($names())->toBe(array_slice($expected, 10, 10));
        $log = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => str_contains($q, 'site_activity'));
        DB::disableQueryLog();

        expect($log)->not->toBe([])
            ->and(array_filter($log, fn (string $q): bool => preg_match('/count\(|offset/i', $q) === 1))->toBe([]);
    });
});

it('stops a slow search with plain words that name only the filters it has', function (): void {
    $s = actTwoSites();
    app()->instance(BoundedRead::class, new class extends BoundedRead
    {
        #[Override]
        public function within(Closure $read, int $milliseconds = 3000): mixed
        {
            return parent::within(function () use ($read): mixed {
                DB::select('select pg_sleep(0.2)');

                return $read();
            }, 50);
        }
    });

    $html = $this->actingAs($s['reader'])->get('http://a.test/admin/activity')->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.activity.timeout_text')), e(__('admin.audit.retry')))->not->toContain('menu-của-a');
});

it('writes the website\'s own rows to the file, without a Website column, and records it on that website', function (): void {
    $s = actTwoSites();
    DB::connection('pgsql_admin')->table('site_settings')->insert(['site_id' => 1, 'group_name' => 'general', 'key' => 'timezone', 'value' => '{"tz":"Asia/Tokyo"}', 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetScopedInstances();

    $file = actCsv($s['reader']);
    $file->assertHeader('Content-Disposition', 'attachment; filename="nhat-ky-website-'.now('Asia/Tokyo')->format('d-m-Y').'.csv"');
    $text = actText($file);
    $lines = array_map(fn (string $line): array => str_getcsv($line, "\t", '"', ''), explode("\r\n", rtrim($text)));

    expect($lines[0])->toBe(['Thời điểm', 'Việc', 'Đối tượng', 'Người làm', 'Thao tác hỗ trợ', 'Địa chỉ IP', 'Thiết bị'])
        ->and($lines)->toHaveCount(2)
        // the time is the website's own, read after the request that asked for the file has ended
        ->and($lines[1][0])->toBe($s['own']->created_at->setTimezone('Asia/Tokyo')->format('d/m/Y H:i'))
        ->and(array_slice($lines[1], 2, 2))->toBe(['menu-của-a', 'Ngọc Anh']);
    foreach (ACT_FOREIGN as $foreign) {
        expect($text)->not->toContain($foreign);
    }

    $rows = AuditLog::query()->whereIn('action', [AuditExportController::SITE_EXPORTED, AuditExportController::SITE_FINISHED])->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe([AuditExportController::SITE_EXPORTED, AuditExportController::SITE_FINISHED])
        ->and($rows->pluck('site_id')->all())->toBe([1, 1])
        ->and($rows->pluck('actor_id')->unique()->all())->toBe([$s['reader']->id])
        ->and($rows[1]->meta)->toMatchArray(['rows' => 1, 'complete' => true, 'export' => $rows[0]->ulid])
        ->and(AuditLog::query()->where('action', 'like', 'audit.export%')->count())->toBe(0);
    // and the website sees both, in its own words
    actScreen($s['reader'], fn (Testable $page) => $page->assertSee('Tải nhật ký hoạt động về bảng tính')->assertSee('Tải xong nhật ký hoạt động'));
});

it('holds nothing foreign in the file for any value of the link', function (array $query): void {
    $s = actTwoSites();
    $text = actText(actCsv($s['reader'], array_map(fn (mixed $v): mixed => match ($v) {
        'bob' => [$s['bob']->ulid], 'staff' => [$s['staff']->ulid], 'session' => $s['session'], default => $v,
    }, $query)));

    foreach (ACT_FOREIGN as $foreign) {
        expect($text)->not->toContain($foreign);
    }
    expect(substr_count($text, "\r\n"))->toBe(isset($query['sites']) || isset($query['groups']) ? 2 : 1);
})->with([
    'a search for website B\'s menu' => [['q' => 'menu-của-b']],
    'a search for a hidden action\'s detail' => [['q' => 'việc-ẩn']],
    'website B and the platform as websites' => [['sites' => ['SITEB000000000000000000001', 'platform']]],
    'a group a website does not have' => [['groups' => ['plans']]],
    'a person of website B' => [['people' => 'bob']],
    'platform staff' => [['people' => 'staff']],
    'a support session of website B' => [['session' => 'session']],
]);

it('reads a long log in chunks, each inside the website, and leaves no website behind', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $now = now()->subHour();
    $rows = [];
    foreach (range(1, AuditCsvExport::CHUNK + 5) as $i) {
        $rows[] = ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'site_id' => $i % 400 === 0 ? 2 : 1, 'meta' => json_encode(['name' => 'dòng '.$i]), 'created_at' => $now->copy()->addMilliseconds($i)];
    }
    foreach (range(1, 6) as $i) {
        $rows[] = ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'site_id' => 1, 'meta' => json_encode(['name' => 'thêm '.$i]), 'created_at' => $now->copy()->addMinutes($i)];
    }
    foreach (array_chunk($rows, 500) as $part) {
        DB::connection('pgsql_admin')->table('audit_logs')->insert($part);
    }

    $text = actText(actCsv($reader, ['sort' => 'old']));
    expect(substr_count($text, "\r\n"))->toBe(1 + AuditCsvExport::CHUNK + 5 - 2 + 6)
        ->and($text)->not->toContain("dòng 400\t")
        ->and(DB::transactionLevel())->toBe(0)
        ->and(DB::selectOne('select count(*) as n from site_activity')->n)->toBe(0);
});

it('gives no file in a support session, says why on the locked button, and writes nothing', function (): void {
    $s = actTwoSites();
    $staff = User::factory()->withAuthenticatorApp()->create(['name' => 'Phan Hỗ Trợ']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $support = ['support_session' => ['staff_id' => $staff->id, 'staff_label' => 'Phan', 'member_id' => $s['reader']->id, 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null]];

    $this->withSession($support);
    actCsv($s['reader'])->assertForbidden();
    expect(AuditLog::query()->where('action', AuditExportController::SITE_EXPORTED)->count())->toBe(0);

    $html = $this->withSession($support)->get('http://a.test/admin/activity')->assertOk()->getContent();
    expect($html)->toMatch('/<button[^>]*id="audit-export"[^>]*aria-disabled="true"/s')
        ->toContain('Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.')
        ->not->toContain('/activity/export');
});

it('takes only a GET from the website\'s own page, one file at a time', function (): void {
    $reader = actTwoSites()['reader'];
    $url = 'http://a.test/admin/activity/export';

    $this->actingAs($reader)->head($url)->assertStatus(405);
    $this->actingAs($reader)->withHeader('Sec-Fetch-Site', 'cross-site')->get($url)->assertForbidden();
    $this->actingAs($reader)->withHeader('Sec-Fetch-Site', 'same-site')->get($url)->assertForbidden();
    $this->withHeader('Sec-Fetch-Site', 'same-origin');

    $lock = Cache::lock(AuditExportController::lockKey($reader), 60);
    expect($lock->get())->toBeTrue();
    actCsv($reader)->assertStatus(429)->assertSee(__('admin.activity.export_busy'));
    $lock->release();
    expect(AuditLog::query()->where('action', AuditExportController::SITE_EXPORTED)->count())->toBe(0);

    actText(actCsv($reader));
    // the finished file let the lock go
    expect($lock->get())->toBeTrue();
    $lock->release();
});

it('is not on the console, where there is no website', function (): void {
    $s = actTwoSites();
    $host = 'http://'.config('tenancy.platform_host');

    expect($this->actingAs($s['reader'])->get($host.'/admin/activity')->status())->not->toBe(200)
        ->and($this->actingAs($s['reader'])->get($host.'/admin/activity/export')->status())->not->toBe(200);
    Livewire::actingAs($s['reader'])->test(Index::class)->assertNotFound();
});

it('links the file to the filters in use and prints the guide of the screen, in each admin language', function (string $locale): void {
    $s = actTwoSites();
    $owner = User::factory()->create(['preferences' => ['locale' => $locale]]);
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

    $html = $this->actingAs($owner->fresh())->get('http://a.test/admin/activity?q=menu&sort=old')->assertOk()->getContent();
    $text = html_entity_decode((string) $html);
    expect($text)->toContain(__('admin.activity.title', locale: $locale), __('admin.activity.desc', locale: $locale), '/admin/activity/export?q=menu&sort=old')
        ->and($html)->not->toMatch('/(admin|guide)\.activity\.(?!index\b)/')
        ->and($html)->toContain('data-guide="row-open"');
    foreach (['purpose', 'support_t', 'a2'] as $key) {
        $words = __('guide.activity.'.$key, locale: $locale);
        expect(str_contains($text, $words) || str_contains($text, trim((string) json_encode($words), '"')))->toBeTrue($locale.' '.$key);
    }
})->with(['vi', 'en', 'ja', 'zh']);

const ACT_FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

function actStaff(string $name): User
{
    $staff = User::factory()->withAuthenticatorApp()->create(['name' => $name]);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $staff;
}

/** Runs $act as $user, from an address and a browser of their own; on website $site, or on the console. */
function actAs(User $user, string $ip, ?int $site, Closure $act): mixed
{
    $before = request();
    auth()->login($user);
    app()->instance('request', Request::create($site === null ? 'http://'.config('tenancy.platform_host').'/' : 'http://a.test/admin', server: ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => ACT_FIREFOX]));
    try {
        return $site === null ? $act() : app(Tenancy::class)->enter($site, $act);
    } finally {
        app()->instance('request', $before);
        auth()->logout();
    }
}

/**
 * Asserts that website 1's log holds rows with the given ulids and none of $secrets: on the list, in the
 * details of each row, among the people offered, to every search, and in the file.
 *
 * @param  list<string>  $ulids  newest first
 * @param  list<string>  $secrets
 */
function actHoldsWithout(User $reader, array $ulids, array $secrets): void
{
    actScreen($reader, function (Testable $page) use ($ulids, $secrets): void {
        expect($page->viewData('rows')->pluck('ulid')->all())->toBe($ulids);
        $people = array_column($page->viewData('peopleChoices'), 'label');
        foreach ($secrets as $secret) {
            $page->assertDontSee($secret);
            expect($people)->not->toContain($secret);
        }
        foreach ($ulids as $ulid) {
            $page->call('openDetail', $ulid)->assertSet('open', $ulid);
            foreach ($secrets as $secret) {
                $page->assertDontSee($secret);
            }
        }
        $page->call('closeDetail');
        foreach ($secrets as $secret) {
            expect($page->set('q', $secret)->viewData('rows')->count())->toBe(0, 'search: '.$secret);
        }
    });
    $file = actText(actCsv($reader));
    expect(substr_count($file, "\r\n"))->toBe(1 + count($ulids));
    foreach ($secrets as $secret) {
        expect($file)->not->toContain($secret);
    }
}

it('tells a website that lost a domain which one and when, and nothing of who has it now', function (): void {
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    Queue::fake();
    $dns = FakeDns::install()->pointHere('shop.example');
    [$ownerA, $ownerB] = array_map(function (int $site): User {
        $owner = User::factory()->create(['name' => $site === 1 ? 'Ngọc Anh' : 'Bùi Văn Bờ']);
        app(Tenancy::class)->enter($site, fn () => grantRole($owner, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

        return $owner;
    }, [1, 2]);
    // a check is started in one request, asked on the queue and written in a later request
    $take = function (User $owner, string $ip, int $site): void {
        actAs($owner, $ip, $site, fn () => app(SiteDomains::class)->attach($owner, 'shop.example'));
        $token = Cast::string(actAs($owner, $ip, $site, fn () => app(SiteDomains::class)->startCheck($owner, 'shop.example')));
        $job = Queue::pushed(ProbeDomain::class)->last();
        assert($job instanceof ProbeDomain);
        app()->call([$job, 'handle']);
        actAs($owner, $ip, $site, fn () => expect(app(SiteDomains::class)->finishCheck($owner, 'shop.example', $token)?->verified())->toBeTrue());
    };

    $take($ownerA, '10.1.1.1', 1);
    $dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];
    $take($ownerB, '10.66.6.6', 2);

    $row = AuditLog::query()->where('site_id', 1)->where('action', 'tenancy.domain.taken_over')->sole();
    expect($row->getAttribute('actor_id'))->toBe($ownerB->id)->and($row->ip_address)->toBe('10.66.6.6'); // the console keeps it
    DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->where('id', '<>', $row->id)->delete();

    $winner = ['Bùi Văn Bờ', $ownerB->email, '10.66.6.6', 'Firefox', (string) $ownerB->ulid, 'Nhận tên miền đang chờ ở website khác'];
    actHoldsWithout($ownerA, [$row->ulid], $winner);
    actScreen($ownerA, function (Testable $page) use ($row, $ownerB): void {
        $page->assertSee('Tên miền đã chuyển sang website khác')->assertSee('shop.example')->assertSee(__('admin.audit.system'));
        expect(array_column($page->viewData('peopleChoices'), 'label'))->toBe(['Ngọc Anh'])
            ->and($page->set('q', 'da chuyen sang website khac')->viewData('rows')->pluck('ulid')->all())->toBe([$row->ulid])
            ->and($page->set('q', '')->set('people', [$ownerB->ulid])->viewData('rows')->count())->toBe(0);
    });
    expect(actText(actCsv($ownerA)))->toContain('Tên miền đã chuyển sang website khác', 'shop.example');

    // the console still reads its own words and the person
    $this->actingAs(actStaff('Phan Nền Tảng'));
    Livewire::test(ConsoleIndex::class)->assertSee('Nhận tên miền đang chờ ở website khác')->assertSee('Bùi Văn Bờ')->assertSee('10.66.6.6');
});

it('ties a lost domain to no support session, whoever was signed in where it went', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $bob = actMember(2, 'Bùi Văn Bờ');
    $staff = actStaff('Phan Hỗ Trợ');
    $session = (string) Str::ulid();
    $foreign = ['actor_id' => $bob->id, 'actor_label' => 'bob@b.example', 'impersonator_id' => $staff->id, 'impersonator_label' => 'phan@nen-tang.example',
        'support_session_ulid' => $session, 'ip_address' => '10.66.6.6', 'user_agent' => ACT_FIREFOX];
    // written for this website by the system while a member of another one was signed in
    $primary = actRow('tenancy.domain.primary_changed', 1, ['actor_label' => 'system', 'meta' => ['hostname' => 'con-lai.example']] + $foreign);
    $lost = actRow('tenancy.domain.taken_over', 1, ['meta' => ['hostname' => 'shop.example']] + $foreign);

    actHoldsWithout($reader, [$lost->ulid, $primary->ulid], ['Bùi Văn Bờ', 'bob@b.example', 'Phan Hỗ Trợ', 'phan@nen-tang.example', '10.66.6.6', 'Firefox', $session]);
    actScreen($reader, function (Testable $page) use ($session): void {
        expect($page->viewData('rows')->pluck('impersonator_id')->filter()->all())->toBe([])
            ->and($page->set('support', true)->viewData('rows')->count())->toBe(0)
            ->and($page->set('support', false)->set('session', $session)->viewData('rows')->count())->toBe(0);
    });
});

it('names every domain an action was done on', function (string $action, array $meta, string $shown): void {
    $reader = actMember(1, 'Ngọc Anh');
    $row = actRow($action, 1, ['actor_label' => 'system', 'meta' => $meta]);

    actScreen($reader, function (Testable $page) use ($row, $shown): void {
        $page->assertSee($shown)->call('openDetail', $row->ulid)->assertSeeHtml('>'.$shown.'</dd>');
        expect($page->set('q', $shown)->viewData('rows')->pluck('ulid')->all())->toBe([$row->ulid])
            ->and($page->set('q', '["')->viewData('rows')->count())->toBe(0);
    });
    expect(actText(actCsv($reader)))->toContain($shown);

    // the console names them too
    $this->actingAs(actStaff('Phan Nền Tảng'));
    expect(Livewire::test(ConsoleIndex::class)->set('q', $shown)->viewData('rows')->pluck('ulid')->all())->toBe([$row->ulid]);
})->with([
    'added' => ['tenancy.domain.attached', ['hostnames' => ['shop.example', 'www.shop.example'], 'runs' => 'shop.example', 'pointing' => 'alias'], 'shop.example, www.shop.example'],
    'removed' => ['tenancy.domain.removed', ['hostnames' => ['shop.example', 'www.shop.example']], 'shop.example, www.shop.example'],
    'HTTPS asked for' => ['tenancy.domain.https_requested', ['hostnames' => ['shop.example']], 'shop.example'],
    'spelling chosen' => ['tenancy.domain.spelling_changed', ['runs' => 'www.shop.example'], 'www.shop.example'],
]);

it('names a plan feature in the reader\'s language and finds it by that name, on the rows that show it only', function (string $locale, string $name): void {
    $reader = actMember(1, 'Ngọc Anh');
    $feature = ['feature' => 'rbac.custom_roles'];
    $own = actRow('settings.plan.upgrade_requested', 1, ['meta' => $feature]);
    actRow('settings.plan.upgrade_requested', 1, ['meta' => ['feature' => 'ai.write_post']]);
    // a row here that keeps the feature without showing it, an action the platform keeps to itself, another website's row
    actRow('cms.menu.saved', 1, ['meta' => $feature + ['name' => 'Trình đơn chính']]);
    actRow('tenancy.site.feature_overridden', 1, ['meta' => $feature + ['value' => true]]);
    actRow('settings.plan.upgrade_requested', 2, ['meta' => $feature]);
    app()->setLocale($locale);

    actScreen($reader, function (Testable $page) use ($own, $name): void {
        $page->assertSee($name)->assertDontSee('rbac.custom_roles');
        expect($page->set('q', $name)->viewData('rows')->pluck('ulid')->all())->toBe([$own->ulid])
            ->and($page->set('q', 'rbac.custom_roles')->viewData('rows')->count())->toBe(0);
    });
})->with([['vi', 'Nhóm quyền tùy chỉnh'], ['en', 'Custom roles'], ['zh', '自定义权限组'], ['ja', 'カスタム権限グループ']]);

it('asks for a plan feature only when the words typed are in the name of one', function (): void {
    $sql = fn (string $q): string => app(Tenancy::class)->enter(1, fn (): string => AuditLogFilter::of($q, [], [], [], '', '', '', false, '', '')
        ->forSite(1)->query(app(AuditCatalog::class))->toSql());

    expect($sql('tùy chỉnh'))->toContain("meta->>'feature'")
        ->and($sql('không-có-gì'))->not->toContain("meta->>'feature'");
});

it('names the platform, not the person, for what its staff did on the website from the console', function (): void {
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test'], 'admin.brand.name' => 'Nền Tảng Thử']);
    FakeDns::install();
    $reader = actMember(1, 'Ngọc Anh');
    $staff = actStaff('Phan Kỹ Thuật');
    actAs($staff, '10.77.7.7', null, fn () => app(SiteDomains::class)->attach($staff, 'shop.example', site: Site::query()->findOrFail(1)));
    $row = AuditLog::query()->where('site_id', 1)->sole();
    expect($row->getAttribute('actor_id'))->toBe($staff->id)->and($row->ip_address)->toBe('10.77.7.7');

    actHoldsWithout($reader, [$row->ulid], ['Phan Kỹ Thuật', $staff->email, '10.77.7.7', 'Firefox']);
    actScreen($reader, function (Testable $page) use ($row, $staff): void {
        $page->assertSee('Nền Tảng Thử');
        expect(array_column($page->viewData('peopleChoices'), 'label'))->toBe(['Ngọc Anh'])
            ->and($page->set('q', 'nen tang thu')->viewData('rows')->pluck('ulid')->all())->toBe([$row->ulid])
            ->and($page->set('q', '')->set('people', [$staff->ulid])->viewData('rows')->count())->toBe(0);
    });
    expect(actText(actCsv($reader)))->toContain('"Nền Tảng Thử"');
});

it('still names the platform after the person has left its staff', function (): void {
    config(['admin.brand.name' => 'Nền Tảng Thử']);
    $reader = actMember(1, 'Ngọc Anh');
    $bob = actMember(1, 'Bùi Văn Bờ');
    $staff = actStaff('Phan Kỹ Thuật');
    $record = fn () => Audit::record('cms.menu.saved', ['site_id' => 1, 'meta' => ['name' => 'Menu chính']]);
    actAs($staff, '10.77.7.7', null, $record);
    actAs($bob, '10.1.1.1', 1, $record);
    [$byStaff, $byBob] = AuditLog::query()->orderBy('id')->get()->all();
    expect($byStaff->meta)->toBe(['name' => 'Menu chính', AuditService::BY_PLATFORM => true])
        ->and($byBob->meta)->toBe(['name' => 'Menu chính']);

    app(PlatformAccess::class)->onPlatform(fn () => $staff->removeRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    actHoldsWithout($reader, [$byBob->ulid, $byStaff->ulid], ['Phan Kỹ Thuật', $staff->email, '10.77.7.7', AuditService::BY_PLATFORM]);
    actScreen($reader, function (Testable $page) use ($byStaff): void {
        $page->assertSee('Nền Tảng Thử')->assertSee('Bùi Văn Bờ');
        expect($page->set('q', 'nen tang thu')->viewData('rows')->pluck('ulid')->all())->toBe([$byStaff->ulid]);
    });
});

it('still names a member for their own work after they joined the platform’s staff', function (): void {
    config(['admin.brand.name' => 'Nền Tảng Thử']);
    $reader = actMember(1, 'Ngọc Anh');
    $former = User::factory()->create(['name' => 'Bùi Văn Bờ']);
    $row = actRow('cms.menu.saved', 1, ['actor_id' => $former->id, 'actor_label' => $former->email]);
    app(PlatformAccess::class)->onPlatform(fn () => $former->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    actScreen($reader, function (Testable $page) use ($row): void {
        $page->assertDontSee('Nền Tảng Thử')->assertSee('Bùi Văn Bờ');
        expect($page->set('q', 'nen tang thu')->viewData('rows')->count())->toBe(0)
            ->and($page->set('q', 'bui van bo')->viewData('rows')->pluck('ulid')->all())->toBe([$row->ulid]);
    });
});

it('names the platform on rows from before the mark too, once they are marked', function (): void {
    config(['admin.brand.name' => 'Nền Tảng Thử']);
    $reader = actMember(1, 'Ngọc Anh');
    $staff = actStaff('Phan Kỹ Thuật');
    $by = ['actor_id' => $staff->id, 'actor_label' => $staff->email, 'ip_address' => '10.77.7.7', 'user_agent' => ACT_FIREFOX];
    $empty = actRow('cms.menu.saved', 1, $by);
    $named = actRow('cms.menu.saved', 1, ['meta' => ['name' => 'Menu chính']] + $by);
    $issued = actRow('support.session.issued', 1, ['meta' => ['minutes' => 30]] + $by);
    $platform = actRow('cms.menu.deleted', null, ['meta' => ['name' => 'nền tảng']] + $by);
    $own = actRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'của họ']]);
    $inSession = actRow('cms.menu.saved', 1, ['impersonator_id' => $reader->id, 'impersonator_label' => $reader->email] + $by);
    $colleagues = array_map(function (string $role): AuditLog {
        $colleague = User::factory()->create();
        app(PlatformAccess::class)->onPlatform(fn () => $colleague->assignRole($role));

        return actRow('cms.menu.saved', 1, ['actor_id' => $colleague->id]);
    }, ['support', 'billing']);

    $migration = require database_path('migrations/2172_01_01_000000_mark_what_the_platforms_staff_did_on_websites.php');
    $sent = [];
    DB::connection('pgsql_admin')->listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });
    $migration->up();
    expect($sent[0] ?? null)->toBe("SET LOCAL lock_timeout = '5s'");   // no month of the log is held up by a wait
    $migration->up();   // repeating it changes nothing

    foreach ($colleagues as $row) {
        expect($row->fresh()?->meta)->toBe([AuditService::BY_PLATFORM => true]);
        AuditLog::on('pgsql_admin')->whereKey($row->id)->delete();
    }

    expect($empty->fresh()?->meta)->toBe([AuditService::BY_PLATFORM => true])
        ->and($named->fresh()?->meta)->toEqual(['name' => 'Menu chính', AuditService::BY_PLATFORM => true])
        ->and($issued->fresh()?->meta)->toBe(['minutes' => 30])
        ->and($platform->fresh()?->meta)->toBe(['name' => 'nền tảng'])
        ->and($own->fresh()?->meta)->toBe(['name' => 'của họ'])
        ->and($inSession->fresh()?->meta)->toBe([]);

    AuditLog::on('pgsql_admin')->whereKey([$issued->id, $own->id, $inSession->id])->delete();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->removeRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    actHoldsWithout($reader, [$named->ulid, $empty->ulid], ['Phan Kỹ Thuật', $staff->email, '10.77.7.7', AuditService::BY_PLATFORM]);
});

it('marks what the staff did while a release was under way, from the time given on', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $staff = actStaff('Phan Kỹ Thuật');
    $by = ['actor_id' => $staff->id, 'actor_label' => $staff->email];
    $before = actRow('cms.menu.saved', 1, ['created_at' => now()->subHours(3)] + $by);
    $during = actRow('cms.menu.saved', 1, ['created_at' => now()->subHour()] + $by);
    $named = actRow('cms.menu.saved', 1, ['created_at' => now()->subHour(), 'meta' => ['name' => 'Menu chính']] + $by);
    $support = actRow('support.session.issued', 1, ['created_at' => now()->subHour(), 'meta' => ['minutes' => 30]] + $by);
    $platform = actRow('cms.menu.saved', null, ['created_at' => now()->subHour()] + $by);
    $member = actRow('cms.menu.saved', 1, ['created_at' => now()->subHour(), 'actor_id' => $reader->id]);
    $since = ['--since' => now()->subHours(2)->setTimezone('Asia/Ho_Chi_Minh')->toIso8601String()];

    $this->artisan('audit:mark-staff-rows', $since + ['--dry-run' => true])->expectsOutput('2')->assertSuccessful();
    expect($during->fresh()?->meta)->toBe([]);
    $this->artisan('audit:mark-staff-rows', $since)->expectsOutput('Marked 2 row(s).')->assertSuccessful();
    $this->artisan('audit:mark-staff-rows', $since + ['--dry-run' => true])->expectsOutput('0')->assertSuccessful();

    expect($during->fresh()?->meta)->toBe([AuditService::BY_PLATFORM => true])
        ->and($named->fresh()?->meta)->toEqual(['name' => 'Menu chính', AuditService::BY_PLATFORM => true])
        ->and($support->fresh()?->meta)->toBe(['minutes' => 30]);
    foreach ([$before, $platform, $member] as $row) {
        expect($row->fresh()?->meta)->toBe([]);
    }
});

it('refuses to mark rows from a time that is missing, unclear, long ago or still to come', function (Closure $since): void {
    $staff = actStaff('Phan Kỹ Thuật');
    $row = actRow('cms.menu.saved', 1, ['actor_id' => $staff->id, 'created_at' => now()->subHour()]);

    $this->artisan('audit:mark-staff-rows', ['--since' => $since()])->assertFailed();
    expect($row->fresh()?->meta)->toBe([]);
})->with([
    'missing' => [fn () => null],
    'no zone' => [fn () => now()->subHours(2)->format('Y-m-d\TH:i:s')],
    'no such date' => [fn () => '2026-13-44T09:00:00Z'],
    'words' => [fn () => 'yesterday'],
    'long ago' => [fn () => now()->subDays(8)->toIso8601String()],
    'still to come' => [fn () => now()->addMinutes(5)->toIso8601String()],
]);

it('calls a support staff member with no name «Nhân viên hỗ trợ», never by their email', function (string $name): void {
    $reader = actMember(1, 'Ngọc Anh');
    $staff = actStaff($name);
    $session = (string) Str::ulid();
    $own = ['actor_id' => $staff->id, 'actor_label' => $staff->email, 'support_session_ulid' => $session];
    $rows = [
        actRow('support.session.issued', 1, $own + ['meta' => ['reason' => 'Sửa trình đơn', 'minutes' => 30]]),
        actRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'actor_label' => $reader->email, 'impersonator_id' => $staff->id, 'impersonator_label' => $staff->email, 'support_session_ulid' => $session]),
        actRow('support.session.ended', 1, $own + ['meta' => ['why' => 'ended_by']]),
        actRow('support.session.ended', 1, $own + ['meta' => ['why' => 'replaced']]),
        actRow('support.session.ended', 1, $own + ['meta' => ['why' => 'a reason added later']]),
    ];
    $byMember = actRow('support.session.ended', 1, ['actor_id' => $reader->id, 'actor_label' => $reader->email, 'support_session_ulid' => $session, 'meta' => ['why' => 'member_ended']]);

    actScreen($reader, function (Testable $page) use ($rows, $byMember, $staff): void {
        $page->assertSee('Nhân viên hỗ trợ')->assertDontSee($staff->email);
        expect(array_column($page->viewData('peopleChoices'), 'label'))->toBe(['Ngọc Anh', 'Nhân viên hỗ trợ']);
        foreach ($rows as $row) {
            $page->call('openDetail', $row->ulid)->assertSee('Nhân viên hỗ trợ')->assertDontSee($staff->email)->call('closeDetail');
        }
        $entries = $page->viewData('entries');
        expect($entries->who($page->viewData('rows')->firstWhere('ulid', $byMember->ulid)))->toBe('Ngọc Anh')
            ->and($page->set('q', $staff->email)->viewData('rows')->count())->toBe(0);
    });
    expect(actText(actCsv($reader)))->toContain('Nhân viên hỗ trợ')->not->toContain($staff->email);
})->with(['empty' => '', 'a space' => ' ']);

it('calls an account with no name in the person filter what its rows call it, without a query per person', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $left = User::factory()->create(['name' => '']);   // was a member here: its rows show the email
    $both = actStaff('');                              // a helper who also has a row of their own, as a member here
    $row = fn (User $by, array $more = []): AuditLog => actRow('cms.menu.saved', 1, $more + ['actor_id' => $by->id, 'actor_label' => $by->email]);
    $row($reader);
    $row($left);
    $row($reader, ['impersonator_id' => $both->id, 'impersonator_label' => $both->email, 'support_session_ulid' => (string) Str::ulid()]);
    $row($both);
    $labels = fn (Testable $page): array => collect($page->viewData('peopleChoices'))->pluck('label', 'value')->all();
    $queries = function () use ($reader): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        actScreen($reader, fn (Testable $page) => $page->assertOk());

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };

    actScreen($reader, function (Testable $page) use ($labels, $left, $both, $reader): void {
        expect($labels($page))->toEqual([$reader->ulid => 'Ngọc Anh', $left->ulid => $left->email, $both->ulid => 'Nhân viên hỗ trợ']);
        // chosen, and on none of the rows the other filters leave
        $page->set('q', 'không có dòng nào như vậy')->set('people', [$left->ulid, $both->ulid]);
        expect($page->viewData('rows')->count())->toBe(0)
            ->and($labels($page))->toEqual([$left->ulid => $left->email, $both->ulid => 'Nhân viên hỗ trợ']);
    });

    $before = $queries();
    foreach (User::factory()->count(3)->create(['name' => '']) as $other) {
        $row($other);
    }
    expect($queries())->toBe($before);
});

it('still says who from the platform worked on the website in a support session, on its own rows only', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $staff = actStaff('Phan Hỗ Trợ');
    $session = (string) Str::ulid();
    $by = ['impersonator_id' => $staff->id, 'impersonator_label' => $staff->email, 'support_session_ulid' => $session, 'ip_address' => '10.88.8.8', 'user_agent' => ACT_FIREFOX];
    actRow('cms.menu.deleted', 1, ['actor_id' => $staff->id, 'ip_address' => '10.77.7.7', 'meta' => ['name' => 'từ bảng điều khiển', AuditService::BY_PLATFORM => true]]);
    $issued = actRow('support.session.issued', 1, ['actor_id' => $staff->id, 'support_session_ulid' => $session, 'ip_address' => '10.88.8.8',
        'meta' => ['reason' => 'Sửa trình đơn', 'minutes' => 30, 'member' => 'ngoc.anh@a.example']]);
    $saved = actRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'đầu trang']] + $by);

    actScreen($reader, function (Testable $page) use ($issued, $saved, $staff, $session): void {
        $page->assertSee('Phan Hỗ Trợ')->assertSee('10.88.8.8')->assertDontSee('10.77.7.7')->assertDontSee('ngoc.anh@a.example');
        $page->call('openDetail', $issued->ulid)->assertSee('Sửa trình đơn')->assertDontSee('ngoc.anh@a.example');
        foreach ([['people', [$staff->ulid]], ['session', $session], ['support', true], ['q', 'Phan Hỗ Trợ']] as [$name, $value]) {
            $empty = is_array($value) ? [] : (is_bool($value) ? false : '');
            expect($page->set($name, $value)->viewData('rows')->pluck('ulid')->all())->toBe([$saved->ulid, $issued->ulid], $name);
            $page->set($name, $empty);
        }
        expect($page->set('q', 'ngoc.anh@a')->viewData('rows')->count())->toBe(0);
    });
    $file = actText(actCsv($reader));
    expect($file)->toContain('Phan Hỗ Trợ', '10.88.8.8')->not->toContain('10.77.7.7')->not->toContain('ngoc.anh@a.example');
});

it('calls what the platform did by itself «Hệ thống», with no address and no device, here and on the console', function (string $label): void {
    $reader = actMember(1, 'Ngọc Anh');
    $row = actRow('tenancy.domain.failing', 1, ['actor_label' => $label, 'ip_address' => '127.0.0.1', 'user_agent' => 'Symfony', 'meta' => ['hostname' => 'shop.example']]);
    // the page's own links hold the address of the test server, so the row's line and the panel's cell are read
    $check = function (Testable $page) use ($label, $row): void {
        $page->assertSee(__('admin.audit.system'))->assertSee("—\u{A0}· ".__('admin.audit.automatic'))->assertDontSee("127.0.0.1\u{A0}·")
            ->assertDontSee('Symfony')->assertDontSee($label)->assertDontSee(__('admin.audit.device_other'))
            ->call('openDetail', $row->ulid)->assertSet('open', $row->ulid)->assertDontSeeHtml('>127.0.0.1<')->assertDontSee($label)->call('closeDetail');
    };

    actScreen($reader, function (Testable $page) use ($check, $label): void {
        $check($page);
        expect($page->set('q', '127.0.0')->viewData('rows')->count())->toBe(0)
            ->and($page->set('q', $label)->viewData('rows')->count())->toBe(0);
    });
    $line = explode("\r\n", actText(actCsv($reader)))[1];
    expect(array_slice(str_getcsv($line, "\t", '"', ''), 3))->toBe([__('admin.audit.system'), __('admin.audit.csv_no'), '', __('admin.audit.automatic')]);

    // the file's own rows are a person's
    DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'activity.%')->delete();
    $this->actingAs(actStaff('Phan Nền Tảng'));
    $check(Livewire::test(ConsoleIndex::class));
})->with(['system', 'scheduler', 'console']);

it('shows the address of a visitor whose browser calls itself what a command does, here and on the console', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $row = actRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'ip_address' => '203.0.113.9', 'user_agent' => 'Symfony']);
    $check = fn (Testable $page) => $page->assertSee("203.0.113.9\u{A0}· ".__('admin.audit.device_other'))
        ->call('openDetail', $row->ulid)->assertSeeHtml('>203.0.113.9<')->call('closeDetail');

    actScreen($reader, function (Testable $page) use ($check): void {
        $check($page);
        expect($page->set('q', '203.0.113')->viewData('rows')->count())->toBe(1);
    });
    expect(actText(actCsv($reader)))->toContain('203.0.113.9');

    $this->actingAs(actStaff('Phan Nền Tảng'));
    $check(Livewire::test(ConsoleIndex::class));
});

it('names every chosen person whose rows are older than the people offered, the member and the support person', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    [$old, $older, $support, $stranger] = array_map(fn (string $name): User => User::factory()->create(['name' => $name]), ['Đỗ Cũ', 'Lý Xưa', 'Phan Hỗ Trợ', 'Vũ Lạ']);
    foreach ([['actor_id' => $old->id], ['actor_id' => $older->id], ['actor_id' => $reader->id, 'impersonator_id' => $support->id, 'impersonator_label' => 'Phan Hỗ Trợ']] as $who) {
        actRow('cms.menu.saved', 1, [...$who, 'created_at' => now()->subHour()]);
    }
    actRow('cms.menu.saved', 2, ['actor_id' => $stranger->id]);
    $rows = array_map(fn (int $i): array => ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'site_id' => 1, 'actor_id' => $reader->id, 'meta' => '{}', 'created_at' => now()], range(1, Index::PEOPLE_SAMPLE));
    DB::connection('pgsql_admin')->table('audit_logs')->insert($rows);

    actScreen($reader, function (Testable $page) use ($old, $older, $support, $stranger): void {
        $page->set('people', [$old->ulid, $older->ulid, $support->ulid, $stranger->ulid]);
        expect($page->viewData('rows')->count())->toBe(3);
        // with no row left on the page, the names can only come from looking each person up
        $page->set('q', 'không-có-gì');
        expect($page->viewData('rows')->count())->toBe(0);
        foreach (['Đỗ Cũ', 'Lý Xưa', 'Phan Hỗ Trợ'] as $name) {
            $page->assertSee(__('admin.audit.chip_person', ['name' => $name]));
        }
        $page->assertDontSee('Vũ Lạ');
    });
});

it('names a chosen person whose rows are older than the people offered', function (): void {
    $reader = actMember(1, 'Ngọc Anh');
    $old = User::factory()->create(['name' => 'Đỗ Cũ']);
    actRow('cms.menu.saved', 1, ['actor_id' => $old->id, 'created_at' => now()->subHour()]);
    $rows = array_map(fn (int $i): array => ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'site_id' => 1, 'actor_id' => $reader->id, 'meta' => '{}', 'created_at' => now()], range(1, Index::PEOPLE_SAMPLE));
    DB::connection('pgsql_admin')->table('audit_logs')->insert($rows);

    actScreen($reader, function (Testable $page) use ($old): void {
        expect(array_column($page->viewData('peopleChoices'), 'label'))->toBe(['Ngọc Anh']);
        $page->set('people', [$old->ulid]);
        expect($page->viewData('rows')->count())->toBe(1);
        $page->set('q', 'không-có-gì')->assertSee(__('admin.audit.chip_person', ['name' => 'Đỗ Cũ']));
        expect($page->viewData('rows')->count())->toBe(0);
    });
});

it('reads the log under the time limit only, the session of an open row included', function (): void {
    $s = actTwoSites();
    $row = actRow('cms.menu.saved', 1, ['actor_id' => $s['reader']->id, 'support_session_ulid' => $s['session']]);
    $bounded = new class extends BoundedRead
    {
        public bool $on = false;

        #[Override]
        public function within(Closure $read, int $milliseconds = 3000): mixed
        {
            $this->on = true;
            try {
                return parent::within($read, $milliseconds);
            } finally {
                $this->on = false;
            }
        }
    };
    app()->instance(BoundedRead::class, $bounded);
    $outside = [];
    $inside = 0;
    DB::listen(function ($query) use ($bounded, &$outside, &$inside): void {
        if (str_contains($query->sql, 'site_activity')) {
            $bounded->on ? $inside++ : $outside[] = $query->sql;
        }
    });

    actScreen($s['reader'], fn (Testable $page) => $page->call('openDetail', $row->ulid)->call('showSession')->assertSet('session', $s['session'])->assertSet('open', ''));
    expect($outside)->toBe([])->and($inside)->toBeGreaterThan(0);
});
