<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\AuditExportController;
use App\Modules\Admin\Livewire\Activity\Index;
use App\Modules\Admin\Support\AuditCsvExport;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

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
