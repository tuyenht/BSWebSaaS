<?php

use App\Modules\Admin\Http\Controllers\AuditExportController;
use App\Modules\Admin\Livewire\Platform\Audit\Index;
use App\Modules\Admin\Support\AuditCsvExport;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\Export\SpreadsheetText;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Models\Site;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * «Tải về bảng tính (CSV)» of the operator audit log: the rows the screen's search and filters select,
 * in its order, for whoever may read the log, never during a support session. Tab-separated UTF-16LE
 * with its byte-order mark (as the leads file, so Excel opens it in columns), the board's eight columns, times in the platform's zone, no database id, no cell
 * a spreadsheet would run as a formula; read by keyset a chunk at a time; audited. Only the console's
 * own page may ask (Sec-Fetch-Site), one download at a time per person, ten minutes at most.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi'); // Livewire::test renders outside the locale middleware
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['ulid' => (string) Str::ulid(), 'name' => 'Nha khoa Tâm Đức']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['ulid' => (string) Str::ulid(), 'name' => 'Cơ khí An Vinh']);
    // what the browser sends for the screen's own link; the tests that check this header unset it
    $this->withHeader('Sec-Fetch-Site', 'same-origin');
});

function auditCsvOperator(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function auditCsvRow(string $action, array $attributes = []): AuditLog
{
    return AuditLog::query()->create($attributes + ['action' => $action, 'actor_label' => 'x@example.test', 'meta' => []]);
}

/** @param  array<string, mixed>  $query */
function auditCsvUrl(array $query = []): string
{
    return 'http://'.config('tenancy.platform_host').'/audit/export'.($query === [] ? '' : '?'.http_build_query($query));
}

/**
 * The file's lines as cells: the UTF-16LE byte-order mark checked and taken off, the rest decoded
 * from UTF-16LE and read as tab-separated lines.
 *
 * @return list<list<string>>
 */
function auditCsvLines(string $file): array
{
    expect(substr($file, 0, 2))->toBe("\xFF\xFE")
        ->and(strlen($file) % 2)->toBe(0);
    $body = mb_convert_encoding(substr($file, 2), 'UTF-8', 'UTF-16LE');
    expect(mb_check_encoding($body, 'UTF-8'))->toBeTrue()
        ->and(str_ends_with($body, "\r\n"))->toBeTrue();
    $handle = fopen('php://memory', 'w+b');
    fwrite($handle, $body);
    rewind($handle);
    $lines = [];
    while (($cells = fgetcsv($handle, null, "\t", '"', '')) !== false) {
        $lines[] = array_map(fn (mixed $c): string => (string) $c, $cells);
    }
    fclose($handle);

    return $lines;
}

/** The ulid of the download's opening audit row. */
function auditCsvOwn(): string
{
    return (string) AuditLog::query()->where('action', AuditExportController::EXPORTED)->value('ulid');
}

/** Whether the member's one-at-a-time lock is free (taken and let go again to see). */
function auditCsvLockFree(User $user): bool
{
    $lock = Cache::lock(AuditExportController::lockKey($user), 5);
    $free = $lock->get();
    if ($free) {
        $lock->release();
    }

    return $free;
}

/** @return list<string> */
function auditCsvActions(string $action): array
{
    return AuditLog::query()->where('action', $action)->orderBy('id')->pluck('meta')->map(fn ($m): string => json_encode($m))->all();
}

it('lets whoever may read the log take the file, with the board\'s columns, a dated name and a BOM', function (string $role): void {
    $member = User::factory()->create(['name' => 'Nguyễn Ngọc Anh']);
    auditCsvRow('rbac.role.assigned', ['actor_id' => $member->id, 'actor_label' => $member->email, 'site_id' => 1, 'ip_address' => '14.232.18.90',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'meta' => ['role' => 'Biên tập viên'], 'created_at' => '2026-07-10 07:30:00']);

    $response = $this->actingAs(auditCsvOperator($role))->get(auditCsvUrl());
    $response->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-16LE')
        ->assertHeader('Content-Disposition', 'attachment; filename="nhat-ky-he-thong-'.CarbonImmutable::now('Asia/Ho_Chi_Minh')->format('d-m-Y').'.csv"');
    $lines = auditCsvLines($response->streamedContent());

    expect($lines)->toBe([
        ['Thời điểm', 'Việc', 'Đối tượng', 'Người làm', 'Thao tác hỗ trợ', 'Website', 'Địa chỉ IP', 'Thiết bị'],
        // 07:30 UTC is 14:30 in the platform's zone, as the list shows it
        ['10/07/2026 14:30', 'Thêm nhóm quyền cho thành viên', 'Biên tập viên', 'Nguyễn Ngọc Anh', 'Không', 'Nha khoa Tâm Đức', '14.232.18.90', 'Chrome · Windows'],
    ]);
})->with(['super_admin', 'support']);

it('refuses the file to staff who may not read the log', function (): void {
    auditCsvRow('cms.menu.saved');

    $this->actingAs(auditCsvOperator('billing'))->get(auditCsvUrl())->assertForbidden();
    expect(auditCsvActions(AuditExportController::EXPORTED))->toBe([]);
});

it('refuses a guest', function (): void {
    $this->get(auditCsvUrl())->assertRedirect();
    expect(auditCsvActions(AuditExportController::EXPORTED))->toBe([]);
});

it('refuses the file during a support session, with the plain reason, and locks the button', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);
    $staff = auditCsvOperator('super_admin');

    $this->actingAs($staff)
        ->withSession(['support_session' => ['staff_id' => $staff->id, 'staff_label' => 'Phúc', 'member_id' => $staff->id, 'reason' => 'Kiểm tra',
            'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null]])
        ->get(auditCsvUrl())
        ->assertForbidden();
    expect(auditCsvActions(AuditExportController::EXPORTED))->toBe([]);

    // the refusal says why in plain words (the same line the locked button shows)
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($staff);
    app(SupportSession::class)->start($staff, $staff, 1, 'Kiểm tra', now()->addMinutes(30));
    expect(fn () => app()->call(AuditExportController::class))->toThrow(AuthorizationException::class, 'Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.');
    expect(auditCsvActions(AuditExportController::EXPORTED))->toBe([]);
    auth()->logout();

    $page = $this->actingAs($staff)
        ->withSession(['support_session' => ['staff_id' => $staff->id, 'staff_label' => 'Phúc', 'member_id' => $staff->id, 'reason' => 'Kiểm tra',
            'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null]])
        ->get('http://'.config('tenancy.platform_host').'/audit')->assertOk();
    $html = $page->getContent();
    expect($html)->toMatch('/<button[^>]*id="audit-export"[^>]*aria-disabled="true"[^>]*aria-describedby="audit-export-why"/s')
        ->and($html)->toContain('id="audit-export-why"')
        ->and($html)->toContain('Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.')
        ->and($html)->not->toContain('/audit/export');
});

it('shows the main button as a link to the rows the filters select, its short word and its title', function (): void {
    auditCsvRow('cms.menu.saved', ['site_id' => 1, 'meta' => ['name' => 'menu chính']]);
    $site = (string) Site::query()->whereKey(1)->value('ulid');

    $test = Livewire::actingAs(auditCsvOperator('support'))->test(Index::class)
        ->set('q', 'menu')->set('sites', [$site])->set('when', '30')->call('setSort', Index::SORT_OLD);
    $html = $test->html();

    expect($html)->toContain('Tải về bảng tính (CSV)')
        ->and($html)->toContain('Tải về các dòng đang lọc')
        ->and($html)->toContain('>Tải về<')
        ->and($html)->not->toContain('id="audit-export-why"');
    preg_match('/<a href="([^"]+)"[^>]*id="audit-export"/s', $html, $m);
    $url = html_entity_decode($m[1] ?? '');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect(parse_url($url, PHP_URL_PATH))->toBe('/audit/export')
        ->and($query)->toBe(['q' => 'menu', 'sites' => [$site], 'when' => '30', 'sort' => 'old']);
});

it('locks the button with why when no row is selected', function (): void {
    $html = Livewire::actingAs(auditCsvOperator('support'))->test(Index::class)->html();

    expect($html)->toMatch('/<button[^>]*id="audit-export"[^>]*aria-disabled="true"[^>]*aria-describedby="audit-export-why"/s')
        ->and($html)->toContain('Chưa có dòng nào để tải về.')
        ->and($html)->not->toContain('/audit/export');
});

it('writes only the head line for a filter that selects nothing, and says so in the closing audit row', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);

    $file = $this->actingAs(auditCsvOperator('support'))->get(auditCsvUrl(['q' => 'không có dòng nào khớp']))->assertOk()->streamedContent();

    expect(auditCsvLines($file))->toHaveCount(1)
        ->and(AuditLog::query()->where('action', AuditExportController::FINISHED)->value('meta'))->toEqual(['rows' => 0, 'complete' => true, 'export' => auditCsvOwn()]);
});

it('holds the rows the list shows for the same filters, in the same order', function (string $sort): void {
    $person = User::factory()->create(['name' => 'Trần Thu Hà']);
    $start = CarbonImmutable::now()->subDays(3);
    foreach (range(1, 12) as $n) {
        auditCsvRow($n % 3 === 0 ? 'auth.login.succeeded' : 'cms.menu.saved', [
            'site_id' => $n % 2 === 0 ? 1 : 2, 'actor_id' => $n % 4 === 0 ? $person->id : null,
            'meta' => ['name' => sprintf('dòng-%02d', $n)],
            // two rows share a time: the id decides between them, in the list and in the file
            'created_at' => $start->addMinutes(intdiv($n, 2)),
        ]);
    }
    auditCsvRow('cms.menu.saved', ['site_id' => 1, 'meta' => ['name' => 'too-old'], 'created_at' => CarbonImmutable::now()->subDays(60)]);
    $site = (string) Site::query()->whereKey(1)->value('ulid');
    $operator = auditCsvOperator('support');

    $list = Livewire::actingAs($operator)->test(Index::class)
        ->set('per', 50)->set('groups', ['menus'])->set('sites', [$site, Index::NO_SITE])->set('when', '30')->set('q', 'dòng')
        ->call('setSort', $sort);
    $shown = collect($list->viewData('rows'))->map(fn (AuditLog $row): string => (string) $row->meta['name'])->all();

    $file = $this->actingAs($operator)->get(auditCsvUrl(['groups' => ['menus'], 'sites' => [$site, Index::NO_SITE], 'when' => '30', 'q' => 'dòng', 'sort' => $sort]))
        ->assertOk()->streamedContent();
    $written = array_column(array_slice(auditCsvLines($file), 1), 2);

    expect($shown)->not->toBe([])
        ->and($shown)->not->toContain('too-old')
        ->and($written)->toBe($shown);
})->with([Index::SORT_NEW, Index::SORT_OLD]);

it('calls an account with no name by its email, as the screen does', function (): void {
    $helper = User::factory()->create(['name' => ' ']);
    // the words a website reads in place of a helper's email are kept on the row too
    auditCsvRow('cms.menu.saved', ['impersonator_id' => $helper->id, 'impersonator_label' => __('admin.support.staff')]);

    $file = (string) $this->actingAs(auditCsvOperator('support'))->get(auditCsvUrl())->assertOk()->streamedContent();
    expect(auditCsvLines($file)[1][3])->toContain($helper->email)->not->toContain(__('admin.support.staff'));
});

it('keeps every cell from being read as a formula', function (): void {
    auditCsvRow('cms.menu.saved', [
        'actor_label' => '+SUM(1,2)', 'ip_address' => null, 'site_id' => null,
        'meta' => ['name' => '=HYPERLINK("http://evil.test","bấm")'],
    ]);
    auditCsvRow('cms.menu.saved', ['actor_label' => '@cmd', 'meta' => ['name' => '-2+3']]);
    auditCsvRow('cms.menu.saved', ['actor_label' => "\tTab", 'meta' => ['name' => "\rCR"]]);

    $file = $this->actingAs(auditCsvOperator('support'))->get(auditCsvUrl(['sort' => 'old']))->assertOk()->streamedContent();
    $rows = array_slice(auditCsvLines($file), 1);

    expect(array_map(fn (array $r): array => [$r[2], $r[3]], $rows))->toBe([
        ["'=HYPERLINK(\"http://evil.test\",\"bấm\")", "'+SUM(1,2)"],
        ["'-2+3", "'@cmd"],
        ["'\rCR", "'\tTab"],
    ])->and($rows[0][5])->toBe('Nền tảng')
        ->and(SpreadsheetText::cell('Bình thường'))->toBe('Bình thường')
        ->and(SpreadsheetText::cell(''))->toBe('');
});

it('reads a big log a chunk at a time by keyset, every row once, in order', function (): void {
    $count = AuditCsvExport::CHUNK * 2 + 5;
    $base = CarbonImmutable::now()->subDays(2)->startOfMinute();
    $at = $base->addHour()->toDateTimeString();
    $rows = [];
    foreach (range(1, $count) as $n) {
        // half of the rows share one time, so the chunks meet inside a run of equal times
        $rows[] = ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'actor_label' => 'x@example.test',
            'meta' => json_encode(['name' => sprintf('r%05d', $n)]), 'created_at' => $n % 2 === 0 ? $at : $base->addSeconds($n)->toDateTimeString()];
    }
    foreach (array_chunk($rows, 500) as $part) {
        AuditLog::query()->insert($part);
    }

    $expected = AuditLog::query()->orderBy('created_at')->orderBy('id')->get(['meta'])->map(fn (AuditLog $r): string => (string) $r->meta['name'])->all();
    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'from "audit_logs"')) {
            $queries++;
        }
    });
    $file = $this->actingAs(auditCsvOperator('support'))->get(auditCsvUrl(['sort' => 'old']))->assertOk()->streamedContent();
    $names = array_column(array_slice(auditCsvLines($file), 1), 2);
    // one byte-order mark for the whole file, never one per chunk
    expect(mb_substr_count(mb_convert_encoding(substr($file, 2), 'UTF-8', 'UTF-16LE'), "\u{FEFF}"))->toBe(0);

    expect($names)->toHaveCount($count)
        ->and($names)->toBe($expected)
        // three chunk reads (1000, 1000, 5): never the whole log at once
        ->and($queries)->toBe(3)
        ->and(AuditLog::query()->where('action', AuditExportController::FINISHED)->value('meta'))->toEqual(['rows' => $count, 'complete' => true, 'export' => auditCsvOwn()]);
});

it('reads a chunk on a flat query budget, whatever the number of rows, people and websites', function (): void {
    $operator = auditCsvOperator('support');
    $seed = function (int $from, int $to): void {
        foreach (range($from, $to) as $n) {
            $person = User::factory()->create(['name' => "Người {$n}"]);
            auditCsvRow('cms.menu.saved', ['actor_id' => $person->id, 'site_id' => $n % 2 === 0 ? 1 : 2, 'meta' => ['name' => "m{$n}"]]);
        }
    };
    $count = function () use ($operator): int {
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $this->actingAs($operator)->get(auditCsvUrl())->assertOk()->streamedContent();

        return $n;
    };

    $seed(1, 3);
    $count(); // warm what a first request reads once (the permission cache)
    $few = $count();
    $seed(4, 12);
    $many = $count();

    expect($many)->toBe($few);
});

it('writes an audit row before the file, with the filters but never the search text', function (): void {
    auditCsvRow('cms.menu.saved', ['site_id' => 1, 'meta' => ['name' => 'menu-a']]);
    $site = (string) Site::query()->whereKey(1)->value('ulid');
    $operator = auditCsvOperator('support');

    $this->actingAs($operator)->get(auditCsvUrl(['q' => 'bí mật', 'groups' => ['menus'], 'sites' => [$site], 'when' => '7']))->assertOk()->streamedContent();

    $row = AuditLog::query()->where('action', AuditExportController::EXPORTED)->firstOrFail();
    expect($row->actor_id)->toBe($operator->id)
        ->and($row->meta)->toEqual(['groups' => ['menus'], 'sites' => 1, 'people' => 0, 'when' => '7', 'from' => '', 'to' => '', 'support' => false, 'session' => false, 'search' => true, 'sort' => 'new'])
        ->and(json_encode($row->meta))->not->toContain('bí mật');
});

it('takes no unknown value from the link: a bad filter is dropped, as the screen drops it', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);

    $file = $this->actingAs(auditCsvOperator('support'))
        ->get(auditCsvUrl(['groups' => ['nope'], 'sites' => ['1'], 'people' => ['42'], 'when' => '999', 'from' => '2026-13-45', 'session' => '7', 'sort' => 'sideways', 'q' => ['x']]))
        ->assertOk()->streamedContent();

    expect(array_column(array_slice(auditCsvLines($file), 1), 2))->toBe(['menu-a']);
});

it('puts «Dọn nhật ký» in the head\'s ⋮ for the super-admin only, and leaves the filter row to search and filters', function (string $role, bool $shown): void {
    auditCsvRow('cms.menu.saved');
    $html = Livewire::actingAs(auditCsvOperator($role))->test(Index::class)->html();

    if ($shown) {
        expect($html)->toMatch('/id="audit-cleanup-open"[^>]*aria-haspopup="menu"/s')
            ->and($html)->toMatch('/role="menuitem"[^>]*aria-haspopup="dialog"[^>]*>.*?Dọn nhật ký/s')
            ->and($html)->toContain('Việc khác');
    } else {
        expect($html)->not->toContain('Dọn nhật ký')->and($html)->not->toContain('audit-cleanup-open');
    }
    // the main button is there for both
    expect($html)->toContain('id="audit-export"');
})->with([
    'super-admin' => ['super_admin', true],
    'support staff' => ['support', false],
]);

it('ends a file that could not be finished with a line that says so, in the same encoding', function (): void {
    $out = fopen('php://memory', 'w+b');
    fwrite($out, "\xFF\xFE");
    app(AuditCsvExport::class)->unfinished($out);
    rewind($out);
    $file = (string) stream_get_contents($out);
    fclose($out);

    expect(auditCsvLines($file))->toBe([['⚠ Tệp này CHƯA ĐỦ: có lỗi hoặc việc tìm quá lâu nên dừng giữa chừng. Hãy thu hẹp bộ lọc rồi tải lại.']]);
});

it('quotes a cell holding a tab, a quote or a line break, so the columns stay in place', function (): void {
    auditCsvRow('cms.menu.saved', ['actor_label' => 'Lan "Nhỏ"', 'meta' => ['name' => "hai\tcột\nhai dòng"]]);

    $file = $this->actingAs(auditCsvOperator('support'))->get(auditCsvUrl())->assertOk()->streamedContent();
    $rows = array_slice(auditCsvLines($file), 1);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toHaveCount(8)
        ->and([$rows[0][2], $rows[0][3]])->toBe(["hai\tcột\nhai dòng", 'Lan "Nhỏ"']);
});

it('sends no file when its audit row cannot be written, and shows the plain error page instead', function (): void {
    config(['app.debug' => false]); // the member's error page, not the developer's
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);
    $operator = auditCsvOperator('support');
    // the audit store refuses the row (the service is final: swap the facade's object)
    Audit::swap(new class
    {
        public function recordOrFail(): never
        {
            throw new RuntimeException('audit down');
        }

        /** @param  array<int, mixed>  $args */
        public function __call(string $method, array $args): mixed
        {
            return null;
        }
    });

    $response = $this->actingAs($operator)->get(auditCsvUrl());

    expect($response->status())->toBe(500)
        ->and($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class)
        ->and($response->headers->get('Content-Disposition'))->toBeNull()
        ->and($response->getContent())->toContain(__('errors.e500.title'))
        ->and($response->getContent())->not->toContain('menu-a')
        ->and($response->getContent())->not->toContain('audit down')
        ->and(auditCsvLockFree($operator))->toBeTrue();
});

it('ends a file that fails after its first chunk with the «unfinished» line, and says so in the closing audit row', function (): void {
    $base = CarbonImmutable::now()->subDays(2)->startOfMinute();
    $rows = [];
    foreach (range(1, AuditCsvExport::CHUNK + 5) as $n) {
        $rows[] = ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'actor_label' => 'x@example.test',
            'meta' => json_encode(['name' => sprintf('r%05d', $n)]), 'created_at' => $base->addSeconds($n)->toDateTimeString()];
    }
    foreach (array_chunk($rows, 500) as $part) {
        AuditLog::query()->insert($part);
    }
    $operator = auditCsvOperator('support');
    // the second chunk's read fails (the database went away mid-file)
    app()->instance(BoundedRead::class, new class extends BoundedRead
    {
        private int $reads = 0;

        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            if (++$this->reads === 2) {
                throw new RuntimeException('database away');
            }

            return parent::run($read, $milliseconds);
        }
    });

    $file = $this->actingAs($operator)->get(auditCsvUrl(['sort' => 'old']))->assertOk()->streamedContent();
    $lines = auditCsvLines($file);

    expect($lines)->toHaveCount(1 + AuditCsvExport::CHUNK + 1)
        ->and($lines[1][2])->toBe('r00001')
        ->and($lines[AuditCsvExport::CHUNK][2])->toBe(sprintf('r%05d', AuditCsvExport::CHUNK))
        ->and(end($lines))->toBe([__('admin.audit.csv_unfinished')])
        ->and(AuditLog::query()->where('action', AuditExportController::FINISHED)->value('meta'))->toEqual(['rows' => AuditCsvExport::CHUNK, 'complete' => false, 'export' => auditCsvOwn()])
        // the failure let go of the one-at-a-time lock
        ->and(auditCsvLockFree($operator))->toBeTrue();
});

it('leaves out the rows written after the download began, and its own audit row', function (): void {
    $now = CarbonImmutable::now();
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'before'], 'created_at' => $now->subMinute()]);
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'after'], 'created_at' => $now->addSecond()]);
    $operator = auditCsvOperator('support');
    // the clock stands still: the download's own audit row is written at its cut-off, not after it
    $this->travelTo($now);

    $file = $this->actingAs($operator)->get(auditCsvUrl())->assertOk()->streamedContent();
    $rows = array_slice(auditCsvLines($file), 1);
    $own = AuditLog::query()->where('action', AuditExportController::EXPORTED)->firstOrFail();

    expect(array_column($rows, 2))->toBe(['before'])
        // inside the cut-off by its time: only its ulid keeps it out of the file
        ->and($own->created_at?->lessThanOrEqualTo($now))->toBeTrue();
});

it('refuses a plain website member, and the same address on a website\'s host', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);

    $member = $this->actingAs(menuEditor(1))->get(auditCsvUrl());
    expect($member->status())->toBe(403)
        ->and($member->baseResponse)->not->toBeInstanceOf(StreamedResponse::class);

    $tenantHost = $this->actingAs(auditCsvOperator('super_admin'))->get('http://a.test/audit/export');
    expect($tenantHost->status())->toBe(404)
        ->and($tenantHost->baseResponse)->not->toBeInstanceOf(StreamedResponse::class);

    expect(auditCsvActions(AuditExportController::EXPORTED))->toBe([]);
});

it('refuses a link another website or a sibling host shows, writing nothing', function (string $fetchSite): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);
    $operator = auditCsvOperator('support');

    $response = $this->actingAs($operator)->withHeader('Sec-Fetch-Site', $fetchSite)->get(auditCsvUrl());

    expect($response->status())->toBe(403)
        ->and($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class)
        ->and($response->getContent())->not->toContain('menu-a')
        ->and(AuditLog::query()->whereIn('action', [AuditExportController::EXPORTED, AuditExportController::FINISHED])->count())->toBe(0)
        ->and(auditCsvLockFree($operator))->toBeTrue();
})->with(['cross-site', 'same-site', 'something-else']);

it('gives the file to the console\'s own page and to an address the person typed', function (string $fetchSite): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);

    $file = $this->actingAs(auditCsvOperator('support'))->withHeader('Sec-Fetch-Site', $fetchSite)->get(auditCsvUrl())->assertOk()->streamedContent();

    expect(array_column(array_slice(auditCsvLines($file), 1), 2))->toBe(['menu-a'])
        ->and(auditCsvActions(AuditExportController::EXPORTED))->toHaveCount(1);
})->with(['same-origin', 'none']);

it('takes a browser that sends no Sec-Fetch-Site by its Origin or Referer, which must name the console', function (array $headers, bool $given): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);
    $console = 'http://'.config('tenancy.platform_host');

    $response = $this->actingAs(auditCsvOperator('support'))->withoutHeader('Sec-Fetch-Site')
        ->withHeaders(array_map(fn (string $v): string => str_replace(['{console}', '{secure}'], [$console, 'https://'.config('tenancy.platform_host')], $v), $headers))->get(auditCsvUrl());

    if ($given) {
        expect(auditCsvLines($response->assertOk()->streamedContent()))->toHaveCount(2);
    } else {
        expect($response->status())->toBe(403)
            ->and($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class);
    }
    expect(auditCsvActions(AuditExportController::EXPORTED))->toHaveCount($given ? 1 : 0);
})->with([
    'the console\'s page as Referer' => [['Referer' => '{console}/audit?sort=old'], true],
    'the console as Origin' => [['Origin' => '{console}'], true],
    'another website as Referer' => [['Referer' => 'https://evil.example/page'], false],
    'another website as Origin, the console as Referer' => [['Origin' => 'https://evil.example', 'Referer' => '{console}/audit'], false],
    'an opaque Origin' => [['Origin' => 'null'], false],
    'the console\'s host on another port' => [['Origin' => '{console}:8443'], false],
    'the console\'s host over another scheme' => [['Referer' => '{secure}/audit'], false],
    'neither' => [[], false],
]);

it('answers a HEAD request with 405, before the lock and the opening row', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);
    $operator = auditCsvOperator('support');

    $this->actingAs($operator)->call('HEAD', auditCsvUrl())->assertStatus(405);

    expect(auditCsvActions(AuditExportController::EXPORTED))->toHaveCount(0);
    // the lock is free: a real download goes through at once
    expect(auditCsvLines($this->actingAs($operator)->get(auditCsvUrl())->assertOk()->streamedContent()))->toHaveCount(2);
});

it('lets one download run at a time per person: a second gets the plain wait page and writes nothing', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);
    $operator = auditCsvOperator('support');
    // a first download still being written holds the lock
    $running = Cache::lock(AuditExportController::lockKey($operator), 60);
    expect($running->get())->toBeTrue()
        ->and(AuditExportController::lockKey($operator))->toBe('audit-export:'.$operator->ulid);

    $response = $this->actingAs($operator)->get(auditCsvUrl());

    expect($response->status())->toBe(429)
        ->and($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class)
        ->and($response->headers->get('Content-Disposition'))->toBeNull()
        ->and($response->getContent())->toContain('Bạn đang có một lượt tải nhật ký hệ thống chưa xong. Hãy chờ tải xong rồi thử lại.')
        ->and(AuditLog::query()->whereIn('action', [AuditExportController::EXPORTED, AuditExportController::FINISHED])->count())->toBe(0);

    // someone else is not held back by it
    $this->actingAs(auditCsvOperator('super_admin'))->get(auditCsvUrl())->assertOk()->streamedContent();
    expect(auditCsvActions(AuditExportController::EXPORTED))->toHaveCount(1);

    // once the first ends, the next one goes through, and lets go of the lock when it ends
    $running->release();
    $this->actingAs($operator)->get(auditCsvUrl())->assertOk()->streamedContent();
    expect(auditCsvActions(AuditExportController::EXPORTED))->toHaveCount(2)
        ->and(auditCsvLockFree($operator))->toBeTrue();
});

it('stops a file at its time cap with the «unfinished» line, and says so in the closing audit row', function (): void {
    $base = CarbonImmutable::now()->subDays(2)->startOfMinute();
    $rows = [];
    foreach (range(1, AuditCsvExport::CHUNK + 5) as $n) {
        $rows[] = ['ulid' => (string) Str::ulid(), 'action' => 'cms.menu.saved', 'actor_label' => 'x@example.test',
            'meta' => json_encode(['name' => sprintf('r%05d', $n)]), 'created_at' => $base->addSeconds($n)->toDateTimeString()];
    }
    foreach (array_chunk($rows, 500) as $part) {
        AuditLog::query()->insert($part);
    }
    $operator = auditCsvOperator('support');
    // the first chunk's read takes the whole time the file may take (the clock moves on, no wait)
    app()->instance(BoundedRead::class, new class extends BoundedRead
    {
        private int $reads = 0;

        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            $rows = parent::run($read, $milliseconds);
            if (++$this->reads === 1) {
                Carbon::setTestNow(CarbonImmutable::now()->addSeconds(AuditCsvExport::MAX_SECONDS));
            }

            return $rows;
        }
    });

    $file = $this->actingAs($operator)->get(auditCsvUrl(['sort' => 'old']))->assertOk()->streamedContent();
    $lines = auditCsvLines($file);

    expect($lines)->toHaveCount(1 + AuditCsvExport::CHUNK + 1)
        ->and($lines[AuditCsvExport::CHUNK][2])->toBe(sprintf('r%05d', AuditCsvExport::CHUNK))
        ->and(end($lines))->toBe([__('admin.audit.csv_unfinished')])
        ->and(AuditLog::query()->where('action', AuditExportController::FINISHED)->value('meta'))->toEqual(['rows' => AuditCsvExport::CHUNK, 'complete' => false, 'export' => auditCsvOwn()])
        ->and(auditCsvLockFree($operator))->toBeTrue();
});

it('pairs the closing row with the opening one, and shows its rows and whether the file is whole', function (): void {
    auditCsvRow('cms.menu.saved', ['meta' => ['name' => 'menu-a']]);

    $this->actingAs(auditCsvOperator('support'))->get(auditCsvUrl())->assertOk()->streamedContent();
    $opened = AuditLog::query()->where('action', AuditExportController::EXPORTED)->firstOrFail();
    $closed = AuditLog::query()->where('action', AuditExportController::FINISHED)->firstOrFail();

    expect($closed->meta['export'] ?? null)->toBe($opened->ulid);

    $view = new AuditEntryView([], 'BSWeb');
    expect($view->details($closed))->toBe([
        ['label' => 'Số dòng trong tệp', 'value' => '1'],
        ['label' => 'Tệp', 'value' => 'Đủ'],
    ]);
    $closed->meta = ['rows' => 1200, 'complete' => false, 'export' => $opened->ulid];
    expect($view->details($closed))->toBe([
        ['label' => 'Số dòng trong tệp', 'value' => '1.200'],
        ['label' => 'Tệp', 'value' => 'Chưa đủ (dừng giữa chừng)'],
    ])
        // the ulid stays unseen
        ->and(json_encode($view->details($closed)))->not->toContain($opened->ulid);
});
