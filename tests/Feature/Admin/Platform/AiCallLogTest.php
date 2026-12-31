<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\AiCallExportController;
use App\Modules\Admin\Livewire\Platform\Ai\Index;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Support\Ai\Console\AiCallCsvExport;
use App\Modules\Admin\Support\Ai\Console\AiCallFilter;
use App\Modules\Admin\Support\Ai\Console\AiCallLog;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Carbon\CarbonImmutable;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    seedTenancy();
    aclgWipe();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate audit_logs restart identity cascade');
    $admin->statement('truncate users restart identity cascade');
    // the ids start again, and a role row has no key to its person: a new person would inherit an old one's
    $admin->statement('truncate model_has_roles, model_has_permissions');
    $admin->table('sites')->where('id', 1)->update(['name' => 'Nha khoa Tâm Đức']);
    $admin->table('sites')->where('id', 2)->update(['name' => '=Cơ khí An Vinh']);
    foreach (['2026-12-01', '2027-01-01'] as $month) {
        $admin->statement('select public.ai_usage_month_create(?::date)', [$month]);
    }
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->travelTo('2026-12-20 08:00:00'); // 15:00 in Vietnam
    $this->withHeader('Sec-Fetch-Site', 'same-origin');
});

afterEach(function (): void {
    aclgWipe();
});

function aclgWipe(): void
{
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate ai_eval_runs, ai_task_routes, ai_model_prices, ai_model_channels, ai_models, ai_provider_keys, ai_providers restart identity cascade');
}

function aclgPerson(?string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    if ($role !== null) {
        app(PlatformStaffRoster::class)->setRole($user, $role);
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

/** @param  array<string, mixed>  $values */
function aclgCall(string $at, array $values = []): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_usage_events')->insert($values + [
        'ulid' => $ulid, 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => $ulid, 'attempt' => 1, 'task' => 'translate', 'channel_id' => 0,
        'status' => 'ok', 'book' => 'words', 'units_charged' => 1_240, 'cost_micro_usd' => 7_770, 'latency_ms' => 2_050, 'created_at' => $at,
    ]);

    return $ulid;
}

/** @param  array<string, string>  $query */
function aclgScreen(User $as, array $query = []): Testable
{
    return Livewire::actingAs($as)->withQueryParams(['tab' => 'logs'] + $query)->test(Index::class);
}

/** The number on the button of a result; null when it has none. */
function aclgCount(Testable $screen, string $result): ?int
{
    $html = (string) preg_replace('~<!--.*?-->~s', '', $screen->html());
    expect(preg_match('~>\s*'.preg_quote(__('admin.aic.res_'.$result), '~').'\s*(?:<b[^>]*>(\d+)</b>)?\s*</button>~', $html, $m))->toBe(1);

    return isset($m[1]) ? (int) $m[1] : null;
}

/** @return list<string> the ulids of the rows drawn */
function aclgRows(Testable $screen): array
{
    preg_match_all('~wire:key="ai-call-(\w{26})"~', $screen->html(), $m);

    return $m[1];
}

/** @return list<list<string>> */
function aclgCells(string $file): array
{
    expect(substr($file, 0, 2))->toBe("\xFF\xFE");
    $lines = explode("\r\n", rtrim(mb_convert_encoding(substr($file, 2), 'UTF-8', 'UTF-16LE'), "\r\n"));

    return array_map(fn (string $line): array => array_map(strval(...), str_getcsv($line, "\t", '"', '')), $lines);
}

/** @param  array<string, string>  $query */
function aclgUrl(array $query = []): string
{
    return 'http://'.config('tenancy.platform_host').'/ai/export'.($query === [] ? '' : '?'.http_build_query($query));
}

it('opens the log for each staff group, with the cost only for those who may see it', function (string $role, bool $cost): void {
    aclgCall('2026-12-20 14:52+07');
    aclgCall('2026-12-20 14:51+07', ['status' => 'fallback']);
    $menu = 'href="'.route('platform.ai.index').'"';

    $page = $this->actingAs(aclgPerson($role))->get('http://'.config('tenancy.platform_host').'/ai?tab=logs')->assertOk()
        ->assertSee($menu, false)->assertSee(__('admin.aic.log_title'))->assertSee('Hôm nay 14:52')
        ->assertSee('Nha khoa Tâm Đức')->assertSee('Dịch trang')->assertSee('1.240 từ')->assertSee(__('admin.aic.export'));
    if ($cost) {
        $page->assertSee('0,0078 USD')->assertDontSee(__('admin.aic.support_note'));
    } else {
        $page->assertSee(__('admin.aic.support_note'))->assertSee('>'.__('admin.aic.yes').'<', false)
            ->assertDontSee('0,0078')->assertDontSee(__('admin.aic.log_cost').'<', false);
        // as words: a random id or checksum of the page may hold the same letters or digits
        expect((string) $page->getContent())->not->toMatch('/\bUSD\b/')->not->toMatch('/\b7770\b/');
    }
})->with(['administrator' => ['super_admin', true], 'billing' => ['billing', true], 'support' => ['support', false]]);

it('asks the database for no cost, and no price, for the support staff', function (): void {
    $this->seed(AiCatalogSeeder::class);
    aclgCall('2026-12-20 14:52+07');
    $asked = function (string $role): string {
        $user = aclgPerson($role);
        DB::flushQueryLog();
        DB::enableQueryLog();
        aclgScreen($user)->assertOk();
        DB::disableQueryLog();

        return implode("\n", array_column(DB::getQueryLog(), 'query'));
    };

    expect($asked('billing'))->toContain('ai_usage_log_costs')
        ->and($asked('support'))->toContain('ai_usage_log_page')->not->toContain('ai_usage_log_costs')->not->toContain('ai_model_prices')->not->toContain('ai_usage_monthly');
});

it('refuses the log to staff without the right, at each way in and in the reader itself', function (): void {
    $none = aclgPerson(null);
    expect(DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $none->id)->exists())->toBeFalse();
    $this->actingAs($none)->get(aclgUrl())->assertForbidden();
    $log = app(AiCallLog::class);
    $filter = AiCallFilter::from('', '');
    foreach ([fn () => $log->page($none, $filter), fn () => $log->counts($none, $filter), fn () => $log->today($none)] as $read) {
        expect($read)->toThrow(HttpException::class);
    }

    // staff of the platform whose group lost the right: the screen opens, its actions do not. Whoever still handles
    // customers' requests gets that tab alone, and without it the screen says why it is empty.
    aclgCall('2026-12-20 10:00+07');
    $gone = ['platform.ai.manage', 'platform.ai.view'];
    foreach ([[$gone, 'admin.aic.rq_title'], [['platform.ai.requests'], 'admin.aic.noperm_title']] as [$rights, $seen]) {
        DB::connection('pgsql_admin')->table('permissions')->whereIn('name', $rights)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $support = aclgPerson('support');
        foreach ([['pick', 'ok'], ['clearLog'], ['older', 'x'], ['newer', 'x'], ['set', 'q', 'nha'], ['openTab', 'logs']] as $call) {
            $screen = aclgScreen($support)->assertSee(__($seen))->assertDontSee(__('admin.aic.log_title'))->assertDontSee('Nha khoa Tâm Đức')
                ->assertViewHas('calls', fn (mixed $value): bool => $value === null)->assertViewHas('counts', fn (mixed $value): bool => $value === null)->assertViewHas('today', fn (mixed $value): bool => $value === null);
            ($call[0] === 'set' ? $screen->set($call[1], $call[2]) : $screen->call(...$call))->assertForbidden();
        }
        $this->actingAs($support)->get(aclgUrl())->assertForbidden();
        foreach ([fn () => $log->page($support, $filter), fn () => $log->counts($support, $filter), fn () => $log->today($support)] as $read) {
            expect($read)->toThrow(HttpException::class);
        }
    }
});

it('is on no website\'s address', function (): void {
    $this->actingAs(aclgPerson('super_admin'))->get('http://a.test/ai?tab=logs')->assertNotFound();
    $this->get('http://a.test/ai/export')->assertNotFound();
});

it('names the model of a catalog channel, and shows how each call ended', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $channel = AiModelChannel::query()->where('model_ref', 'claude-haiku-4-5-20251001')->with('model')->sole();
    aclgCall('2026-12-19 09:05+07', ['channel_id' => $channel->id, 'task' => 'image_generate', 'book' => 'images', 'units_charged' => 2]);
    aclgCall('2026-12-19 09:04+07', ['status' => 'refused', 'units_charged' => 0]);
    aclgCall('2026-12-19 09:03+07', ['status' => 'skipped', 'units_charged' => 0]);

    aclgScreen(aclgPerson('support'))->assertSeeInOrder([
        '19/12/2026 09:05', 'Tạo ảnh', $channel->model->display_name, __('admin.aic.res_ok'), '2 lượt ảnh',
        '19/12/2026 09:04', '—', __('admin.aic.res_refused'), 'Hết từ AI', '19/12/2026 09:03', __('admin.aic.res_unusable'),
    ])->assertSee(__('admin.aic.log_text'))->assertSee('title="'.__('admin.aic.res_unusable_tip').'"', false)
        ->assertSee(__('admin.aic.newer'))->assertSee(__('admin.aic.older'))->assertSee('aria-label="'.__('admin.aic.pager').'"', false);
});

it('finds a website whatever the accents, and counts each result within the search', function (): void {
    $dental = aclgCall('2026-12-20 10:00+07');
    $failed = aclgCall('2026-12-20 10:01+07', ['status' => 'failed']);
    $skipped = aclgCall('2026-12-20 10:02+07', ['status' => 'skipped']);
    $steel = aclgCall('2026-12-20 10:03+07', ['site_id' => 2]);
    $counts = fn (Testable $screen): array => array_map(fn (string $key): ?int => aclgCount($screen, $key), ['all', 'ok', 'fallback', 'failed', 'unusable', 'refused']);

    $screen = aclgScreen(aclgPerson('support'));
    expect(aclgRows($screen))->toBe([$steel, $skipped, $failed, $dental])
        ->and($counts($screen))->toBe([4, 2, 0, 1, 1, 0]);
    $screen->set('q', 'tam duc');
    expect(aclgRows($screen))->toBe([$skipped, $failed, $dental])
        ->and($counts($screen))->toBe([3, 1, 0, 1, 1, 0]);
    $screen->call('pick', 'failed');
    expect(aclgRows($screen))->toBe([$failed]);
    $screen->call('pick', 'unusable');
    expect(aclgRows($screen))->toBe([$skipped]);

    $screen->set('q', '%')->assertSee(__('admin.aic.log_none'))->assertSee(__('admin.aic.log_none_text'))
        ->call('clearLog')->assertSet('q', '')->assertSet('res', '')->assertDispatched('aic-focus');
    expect(aclgRows($screen))->toHaveCount(4);
    $screen->call('pick', "x' or 1=1")->assertSet('res', '');
});

it('keeps the name of a website that was deleted', function (): void {
    aclgCall('2026-12-20 10:00+07');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['deleted_at' => now()]);

    aclgScreen(aclgPerson('support'), ['q' => 'tâm'])->assertSee('Nha khoa Tâm Đức');
});

it('turns the pages both ways over calls of the same moment, and starts again from a lost place', function (): void {
    $ulids = [];
    foreach (range(1, 45) as $i) {
        array_unshift($ulids, aclgCall('2026-12-20 10:00+07'));
    }
    $screen = aclgScreen(aclgPerson('support'));
    expect(aclgRows($screen))->toBe(array_slice($ulids, 0, 20));
    $screen->call('older', $ulids[19]);
    expect(aclgRows($screen))->toBe(array_slice($ulids, 20, 20));
    $screen->call('older', $ulids[39]);
    expect(aclgRows($screen))->toBe(array_slice($ulids, 40));
    $screen->call('newer', $ulids[40]);
    expect(aclgRows($screen))->toBe(array_slice($ulids, 20, 20));
    $screen->call('newer', $ulids[20])->assertSet('before', '');
    expect(aclgRows($screen))->toBe(array_slice($ulids, 0, 20));

    foreach (['older' => (string) Str::ulid(), 'newer' => 'không phải mã'] as $way => $edge) {
        $screen->call($way, $edge)->assertSet('after', '')->assertSet('before', '');
        expect(aclgRows($screen))->toBe(array_slice($ulids, 0, 20));
    }
    $screen->call('older', $ulids[19])->set('q', 'nha')->assertSet('after', '');
    // no database id in the page
    expect($screen->html())->not->toMatch('~(site|event|channel)[_-]?id~i');
});

it('covers seven days, today included, from midnight in Vietnam', function (): void {
    aclgCall('2026-12-13 23:59:59+07');
    $first = aclgCall('2026-12-14 00:00:00+07');

    expect(aclgRows(aclgScreen(aclgPerson('support'))))->toBe([$first]);
});

it('adds up today from midnight in Vietnam', function (): void {
    $this->travelTo('2026-12-31 18:30:00'); // 01:30 on 1 January in Vietnam
    aclgCall('2026-12-31 23:59:59+07', ['latency_ms' => 60_000]);
    foreach ([1_000, 2_050, 2_050, 6_740] as $i => $wait) {
        aclgCall("2027-01-01 00:00:0{$i}+07", ['latency_ms' => $wait, 'status' => $i === 0 ? 'fallback' : 'ok']);
    }
    $admin = aclgPerson('super_admin');
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->insert(['tenant_id' => 1, 'period' => '2027-01-01', 'cost_micro_usd' => 5, 'calls' => 4, 'created_at' => now(), 'updated_at' => now()]);

    expect(app(AiCallLog::class)->today($admin))->toBe(['calls' => 4, 'ok' => 3, 'fallback' => 1, 'refused' => 0, 'half' => 2_050, 'most' => 6_740]);
    Livewire::actingAs($admin)->test(Index::class)->assertSeeInOrder([__('admin.aic.kpi_calls'), '4', 'Khách chờ: một nửa dưới 2,1 giây, 95% dưới 6,8 giây · 75% thành công · 25% dùng dự phòng'])
        ->assertDontSee('từ chối vì hết hạn mức');
});

it('shows the list without its counts when they take too long, and says when the list did not load', function (): void {
    $call = aclgCall('2026-12-20 10:00+07');
    $stop = ['ai_usage_log_counts' => '57014'];
    DB::connection()->beforeExecuting(function (string $sql) use (&$stop): void {
        foreach ($stop as $name => $state) {
            if (str_contains($sql, $name)) {
                throw new QueryException('pgsql', $sql, [], new class($state) extends PDOException
                {
                    public function __construct(string $state)
                    {
                        parent::__construct('stopped');
                        $this->code = $state;
                        $this->errorInfo = [$state, 7, 'stopped'];
                    }
                });
            }
        }
    });
    $screen = aclgScreen(aclgPerson('support'));
    expect(aclgRows($screen))->toBe([$call])->and(aclgCount($screen, 'all'))->toBeNull();

    $stop = ['ai_usage_log_page' => '08006'];
    $screen->call('retry')->assertSee(__('admin.aic.error_title'));
    $stop = [];
    $screen->call('retry')->assertDontSee(__('admin.aic.error_title'));
    expect(aclgRows($screen))->toBe([$call]);
});

it('lets the reader go on after a search that takes too long', function (string $way): void {
    $call = aclgCall('2026-12-20 10:00+07');
    $steel = aclgCall('2026-12-20 10:01+07', ['site_id' => 2]);
    DB::connection()->beforeExecuting(function (string $sql): void {
        // only the search by a name is slow
        if (str_contains($sql, 'ai_usage_log_page') && str_contains($sql, 'array_agg')) {
            throw new QueryException('pgsql', $sql, [], new class extends PDOException
            {
                public function __construct()
                {
                    parent::__construct('stopped');
                    $this->code = '57014';
                    $this->errorInfo = ['57014', 7, 'stopped'];
                }
            });
        }
    });
    $screen = aclgScreen(aclgPerson('support'), ['q' => 'nha', 'res' => 'ok'])->assertSee(__('admin.aic.error_title'))->assertDontSee(__('admin.aic.log_search'));

    $screen->call(...($way === 'retry' ? ['retry'] : ['openTab', 'logs']))->assertDontSee(__('admin.aic.error_title'))->assertSee(__('admin.aic.log_search'))
        ->assertSet('q', '')->assertSet('res', '')->assertDispatched('aic-focus');
    expect(aclgRows($screen))->toBe([$steel, $call]);
})->with(['«Thử lại»' => ['retry'], 'the tab again' => ['tab']]);

it('keeps the search while the reader looks at another tab', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $call = aclgCall('2026-12-20 10:00+07');
    aclgCall('2026-12-20 10:01+07', ['site_id' => 2]);

    $screen = aclgScreen(aclgPerson('super_admin'), ['q' => 'nha', 'res' => 'ok'])->call('openTab', 'overview')->call('openTab', 'logs')
        ->assertSet('q', 'nha')->assertSet('res', 'ok');
    expect(aclgRows($screen))->toBe([$call]);
});

it('reads the log in a fixed number of queries, however many calls and websites it holds', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $user = aclgPerson('super_admin');
    $channels = AiModelChannel::query()->orderBy('id')->limit(2)->pluck('id')->all();
    aclgCall('2026-12-20 10:00+07', ['channel_id' => $channels[0]]);
    $count = function () use ($user): int {
        app(PlatformAccess::class)->forgetMemo();
        DB::flushQueryLog();
        DB::enableQueryLog();
        aclgScreen($user, ['q' => 'a'])->assertOk();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('~\bai_|from "sites"~', $q['query']) === 1));
    };
    $before = $count();
    foreach (range(1, 60) as $i) {
        aclgCall('2026-12-20 11:00+07', ['site_id' => 1 + $i % 2, 'channel_id' => $channels[$i % 2]]);
    }

    // the catalog (8), the page, its websites, its models (2), its costs, the counts
    expect($count())->toBe($before)->toBeLessThanOrEqual(14);
});

it('gives the calls as a spreadsheet, the exact cost only to those who may see it', function (string $role, bool $cost): void {
    aclgCall('2026-12-20 14:52:03+07', ['site_id' => 2, 'status' => 'fallback']);
    aclgCall('2026-12-12 14:52:03+07');
    $response = $this->actingAs(aclgPerson($role))->get(aclgUrl())->assertOk();
    $response->assertHeader('Content-Disposition', 'attachment; filename="nhat-ky-goi-ai-20-12-2026.csv"');
    $file = $response->streamedContent();

    expect(aclgCells($file))->toBe([
        ['Lúc', 'Website', 'Việc', 'Model', 'Kết quả', 'Trừ của khách', $cost ? 'Giá vốn (USD)' : 'Dự phòng'],
        // a name that a spreadsheet would run as a formula stays text
        ['20/12/2026 14:52:03', "'=Cơ khí An Vinh", 'Dịch trang', '—', 'Dùng dự phòng', '1.240 từ', $cost ? '0,00777' : 'Có'],
    ]);
    $rows = AuditLog::query()->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe([AiCallExportController::EXPORTED, AiCallExportController::FINISHED])
        ->and($rows[0]->meta)->toMatchArray(['result' => '', 'search' => false, 'costs' => $cost])
        ->and($rows[1]->meta)->toMatchArray(['rows' => 1, 'complete' => true, 'export' => $rows[0]->ulid]);
})->with(['administrator' => ['super_admin', true], 'billing' => ['billing', true], 'support' => ['support', false]]);

it('puts in the file what the list is narrowed to, and never the search words in the audit row', function (): void {
    aclgCall('2026-12-20 10:00+07');
    aclgCall('2026-12-20 10:01+07', ['status' => 'skipped']);
    aclgCall('2026-12-20 10:02+07', ['status' => 'failed', 'site_id' => 2]);
    $lines = aclgCells($this->actingAs(aclgPerson('support'))->get(aclgUrl(['q' => 'tam', 'res' => 'unusable']))->assertOk()->streamedContent());

    expect($lines)->toHaveCount(2)->and($lines[1][0])->toBe('20/12/2026 10:01:00')->and($lines[1][4])->toBe(__('admin.aic.res_unusable'))
        ->and(AuditLog::query()->where('action', AiCallExportController::EXPORTED)->sole()->meta)->toMatchArray(['result' => 'unusable', 'search' => true]);
});

it('puts every call in the file once, in order, when there are more than one read of the log takes', function (): void {
    // the units tell the calls apart; ten at a time share their moment, also where one read ends
    $rows = [];
    foreach (range(1, AiCallCsvExport::CHUNK * 2 + 3) as $i) {
        $ulid = (string) Str::ulid();
        $rows[] = [
            'ulid' => $ulid, 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => $ulid, 'attempt' => 1, 'task' => 'translate', 'channel_id' => 0,
            'status' => 'ok', 'book' => 'words', 'units_charged' => $i, 'created_at' => CarbonImmutable::parse('2026-12-20 01:00:00+00:00')->addSeconds(intdiv($i + 4, 10))->format('Y-m-d H:i:sP'),
        ];
    }
    foreach (array_chunk($rows, 500) as $some) {
        DB::connection('pgsql_admin')->table('ai_usage_events')->insert($some);
    }
    $lines = aclgCells($this->actingAs(aclgPerson('support'))->get(aclgUrl())->assertOk()->streamedContent());

    expect(array_map(fn (array $line): int => (int) preg_replace('~\D~', '', $line[5]), array_slice($lines, 1)))
        ->toBe(array_reverse(array_column($rows, 'units_charged')))
        ->and(AuditLog::query()->where('action', AiCallExportController::FINISHED)->sole()->meta)->toMatchArray(['rows' => count($rows), 'complete' => true]);
});

it('says in the file that it is not whole when there are more calls than it holds', function (int $most, int $rows, bool $whole): void {
    foreach (range(1, 3) as $i) {
        aclgCall('2026-12-20 10:00+07');
    }
    $out = fopen('php://memory', 'w+b');
    [$from, $until] = app(AiCallLog::class)->range();
    $written = 0;
    expect(app(AiCallCsvExport::class)->write(aclgPerson('support'), AiCallFilter::from('', ''), $from, $until, $out, $written, $most))->toBe($whole)
        ->and($written)->toBe($rows);
    rewind($out);
    $lines = aclgCells((string) stream_get_contents($out));

    expect($lines)->toHaveCount(1 + $rows + ($whole ? 0 : 1));
    if (! $whole) {
        expect(end($lines))->toBe([__('admin.aic.csv_most', ['n' => $most])]);
    }
})->with([[2, 2, false], [3, 3, true], [4, 3, true]]);

it('ends the file, without a made-up cost, when the reader may no longer see costs', function (): void {
    aclgCall('2026-12-20 10:00+07');
    $user = aclgPerson('billing');
    $support = DB::connection('pgsql_admin')->table('roles')->where('name', 'support')->value('id');
    $changed = false;
    // the group changes after the first line, while the calls are being read
    DB::listen(function (QueryExecuted $query) use ($user, $support, &$changed): void {
        if (! $changed && str_contains($query->sql, 'ai_usage_log_page')) {
            $changed = true;
            DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $user->getKey())->update(['role_id' => $support]);
            $user->unsetRelations();
        }
    });
    $out = fopen('php://memory', 'w+b');
    [$from, $until] = app(AiCallLog::class)->range();
    $written = 0;
    expect(app(AiCallCsvExport::class)->write($user, AiCallFilter::from('', ''), $from, $until, $out, $written))->toBeFalse()
        ->and($changed)->toBeTrue()
        ->and($written)->toBe(0);
    rewind($out);
    $lines = aclgCells((string) stream_get_contents($out));

    expect($lines)->toHaveCount(2)->and($lines[0][6])->toBe('Giá vốn (USD)')
        ->and($lines[1])->toBe([__('admin.audit.csv_unfinished')]);
});

it('refuses the file during a support session, before any trace of one', function (): void {
    aclgCall('2026-12-20 10:00+07');
    $staff = aclgPerson('super_admin');
    $this->actingAs($staff)
        ->withSession(['support_session' => ['staff_id' => $staff->id, 'staff_label' => 'Phúc', 'member_id' => $staff->id, 'reason' => 'Kiểm tra',
            'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null]])
        ->get(aclgUrl())
        ->assertForbidden();

    expect(AuditLog::query()->count())->toBe(0)
        ->and(Cache::lock(AiCallExportController::lockKey($staff), 5)->get())->toBeTrue();
    Cache::lock(AiCallExportController::lockKey($staff), 5)->forceRelease();
});

it('gives the file one at a time, and only to the console\'s own page', function (): void {
    $user = aclgPerson('support');
    $this->actingAs($user);
    foreach (['cross-site', 'same-site'] as $from) {
        $this->withHeader('Sec-Fetch-Site', $from)->get(aclgUrl())->assertForbidden();
    }
    $this->withHeader('Sec-Fetch-Site', 'same-origin');
    $lock = Cache::lock(AiCallExportController::lockKey($user), 60);
    $lock->get();
    $this->get(aclgUrl())->assertStatus(429)->assertSee(__('admin.aic.export_busy'));
    expect(AuditLog::query()->count())->toBe(0);
    $lock->release();

    $this->get(aclgUrl())->assertOk()->streamedContent();
    expect(Cache::lock(AiCallExportController::lockKey($user), 5)->get())->toBeTrue()
        ->and(route('platform.ai.export', absolute: false))->toBe('/ai/export')
        ->and(app('router')->getRoutes()->getByName('platform.ai.export')?->gatherMiddleware())->toContain('throttle:10,1');
    Cache::lock(AiCallExportController::lockKey($user), 5)->forceRelease();
});

it('tells staff without any right what to ask for', function (): void {
    expect(__('admin.aic.noperm_text', ['group' => PlatformStaffWords::group('support')]))->toContain('giá vốn AI');
});
