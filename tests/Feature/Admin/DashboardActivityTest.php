<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Activity\Index as ActivityIndex;
use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Audit\AuditService;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Hoạt động gần đây» on "Tổng quan": the five newest rows of «Nhật ký hoạt động», for whoever may open
 * that screen, saying nothing that screen does not say.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
});

/** @param  list<string>  $permissions */
function dashActMember(string $name, array $permissions = ['activity.view'], int $site = 1): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'nhom-'.Str::lower(Str::random(6)), $permissions));

    return $user->fresh() ?? $user;
}

/** @param  array<string, mixed>  $attributes */
function dashActRow(string $action, ?int $site, array $attributes = []): AuditLog
{
    return AuditLog::query()->create($attributes + ['action' => $action, 'site_id' => $site, 'actor_label' => null, 'meta' => []]);
}

/** @return list<string> the card's rows as read on the page, without tags */
function dashActLines(string $html): array
{
    if (preg_match('~<section[^>]*aria-labelledby="tq-h-act".*?</section>~s', $html, $card) !== 1) {
        return [];
    }
    preg_match_all('~<li\b.*?</li>~s', $card[0], $rows);

    return array_map(fn (string $row): string => html_entity_decode(trim((string) preg_replace('/\s+/u', ' ', strip_tags($row))), ENT_QUOTES), $rows[0]);
}

/** How many statements read the log while $act runs. */
function dashActReads(Closure $act): int
{
    $n = 0;
    $on = true;
    DB::listen(function ($query) use (&$n, &$on): void {
        $n += $on && str_contains($query->sql, 'site_activity') ? 1 : 0;
    });
    $act();
    $on = false;

    return $n;
}

it('shows the five newest rows of this website, newest first, with who, what and when', function (): void {
    $reader = dashActMember('Nguyễn Ngọc Anh');
    $other = dashActMember('Bùi Văn Bờ', site: 2);
    $at = now()->startOfMinute();
    foreach (range(1, 6) as $i) {
        dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'actor_label' => $reader->email, 'created_at' => $at->copy()->subMinutes(20 - $i), 'meta' => ['name' => "Trình đơn {$i}"]]);
    }
    dashActRow('provisioning.site.provisioned', 1, ['actor_label' => 'system', 'created_at' => $at->copy()->subMinutes(5), 'meta' => ['hostname' => 'a.test']]);
    // newer still, and none of them this website's to read
    dashActRow('cms.menu.saved', 2, ['actor_id' => $other->id, 'meta' => ['name' => 'menu-của-b']]);
    dashActRow('cms.menu.deleted', null, ['actor_id' => $other->id, 'meta' => ['name' => 'menu-nền-tảng']]);
    dashActRow('auth.login.failed', 1, ['actor_label' => 'la@example.com', 'meta' => ['name' => 'việc-ẩn']]);
    dashActRow('auth.login.succeeded', 1, ['actor_id' => $other->id, 'actor_label' => $other->email]);

    $html = (string) $this->actingAs($reader)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.act_title'))
        ->assertSee(route('admin.activity.index'))
        ->assertDontSee('menu-của-b')->assertDontSee('menu-nền-tảng')->assertDontSee('việc-ẩn')
        ->assertDontSee('la@example.com')->assertDontSee('Bùi Văn Bờ')
        ->getContent();

    $when = fn (int $ago): string => $at->copy()->subMinutes($ago)->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y \l\ú\c H:i');
    expect(dashActLines($html))->toBe([
        'HT Hệ thống tạo website «a.test» '.$when(5),
        'NA Nguyễn Ngọc Anh lưu trình đơn «Trình đơn 6» '.$when(14),
        'NA Nguyễn Ngọc Anh lưu trình đơn «Trình đơn 5» '.$when(15),
        'NA Nguyễn Ngọc Anh lưu trình đơn «Trình đơn 4» '.$when(16),
        'NA Nguyễn Ngọc Anh lưu trình đơn «Trình đơn 3» '.$when(17),
    ]);
});

it('names people as the log\'s screen does: support staff, the platform, a domain gone to another website', function (string $staffName): void {
    config(['admin.brand.name' => 'Nền tảng Thử']);
    $reader = dashActMember('Ngọc Anh');
    $staff = User::factory()->create(['name' => $staffName]);
    $foreign = dashActMember('Bùi Văn Bờ', site: 2);
    $session = (string) Str::ulid();
    dashActRow('tenancy.domain.taken_over', 1, ['actor_id' => $foreign->id, 'actor_label' => $foreign->email, 'meta' => ['hostname' => 'shop.example', 'site' => 'website-b']]);
    dashActRow('cms.menu.deleted', 1, ['actor_id' => $staff->id, 'actor_label' => $staff->email, 'meta' => ['name' => 'Chân trang', AuditService::BY_PLATFORM => true]]);
    dashActRow('support.session.issued', 1, ['actor_id' => $staff->id, 'actor_label' => $staff->email, 'support_session_ulid' => $session, 'meta' => ['reason' => 'Sửa giúp', 'minutes' => 30, 'member' => 'ngoc.anh@a.example']]);
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'actor_label' => $reader->email, 'impersonator_id' => $staff->id, 'impersonator_label' => $staff->email, 'support_session_ulid' => $session, 'meta' => ['name' => 'Đầu trang']]);

    $html = (string) $this->actingAs($reader)->get('http://a.test/admin')->assertOk()
        ->assertDontSee($staff->email)->assertDontSee($foreign->email)->assertDontSee('Bùi Văn Bờ')
        ->assertDontSee('ngoc.anh@a.example')->assertDontSee('website-b')->getContent();

    $shown = trim($staffName) === '' ? __('admin.support.staff') : $staffName;
    $lines = array_map(fn (string $line): string => (string) preg_replace('~ \d\d/\d\d/\d{4} lúc \d\d:\d\d$~u', '', $line), dashActLines($html));
    expect($lines)->toBe([
        "HT {$shown} (Nền tảng Thử) thay mặt Ngọc Anh lưu trình đơn «Đầu trang»",
        "HT {$shown} mở phiên đăng nhập hỗ trợ",
        'TT Nền tảng Thử xóa trình đơn «Chân trang»',
        'HT Hệ thống: Tên miền đã chuyển sang website khác «shop.example»',
    ]);

    // the same people, word for word, as the screen the card links to
    app(Tenancy::class)->enter(1, function () use ($reader, $lines): void {
        $page = Livewire::actingAs($reader)->test(ActivityIndex::class);
        $entries = $page->viewData('entries');
        foreach ($page->viewData('rows')->values() as $i => $row) {
            expect($lines[$i])->toContain($entries->who($row))->toContain($entries->target($row));
        }
    });
})->with(['with a name' => 'Phan Hỗ Trợ', 'without one' => ' ']);

it('puts no database id on the card', function (): void {
    DB::connection('pgsql_admin')->select("select setval(pg_get_serial_sequence('users', 'id'), greatest((select coalesce(max(id), 0) from users), 870000000))");
    $reader = dashActMember('Ngọc Anh', ['activity.view']);
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'Đầu trang', 'menu_id' => 8250002]]);

    $html = (string) $this->actingAs($reader)->get('http://a.test/admin')->assertOk()->getContent();
    preg_match('~<section[^>]*aria-labelledby="tq-h-act".*?</section>~s', $html, $card);
    expect($card[0] ?? '')->toContain('Đầu trang')->not->toContain('870000')->not->toContain('8250002');
});

it('has no card and reads no row for a member without the permission, and asks again on every render', function (): void {
    $without = dashActMember('Người đọc', ['entries.view']);
    $reader = dashActMember('Ngọc Anh', ['activity.view', 'entries.view']);
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'Đầu trang']]);

    expect(dashActReads(fn () => $this->actingAs($without)->get('http://a.test/admin')->assertOk()->assertDontSee(__('dash.act_title'))))->toBe(0);

    app(Tenancy::class)->enter(1, function () use ($reader): void {
        $page = Livewire::actingAs($reader)->test(Dashboard::class)->assertSee(__('dash.act_title'))->assertSee('Đầu trang');

        DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $reader->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        auth()->setUser($reader->fresh() ?? $reader);
        expect(dashActReads(fn () => $page->call('retry', 'activity')->assertOk()->assertDontSee(__('dash.act_title'))->assertDontSee('Đầu trang')))->toBe(0);
    });
});

it('follows the log\'s screen on a website without the settings module: both are open to the permission alone', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
    $reader = dashActMember('Ngọc Anh');
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'Đầu trang']]);

    $this->actingAs($reader)->get('http://a.test/admin/activity')->assertOk()->assertSee('Đầu trang');
    $this->actingAs($reader)->get('http://a.test/admin')->assertOk()->assertSee(__('dash.act_title'))->assertSee('Đầu trang');
});

it('shows no card while the log holds nothing for the website', function (): void {
    $reader = dashActMember('Ngọc Anh');
    dashActRow('auth.login.failed', 1);

    $this->actingAs($reader)->get('http://a.test/admin')->assertOk()->assertDontSee('tq-h-act');
});

it('keeps the page up when the log cannot be read, and reads it again on «Thử lại»', function (): void {
    $reader = dashActMember('Ngọc Anh', ['activity.view', 'entries.view']);
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'Đầu trang']]);
    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'site_activity')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });
    Exceptions::fake();

    $this->actingAs($reader)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.act_title'))->assertSee(__('dash.card_error'))->assertDontSee('Đầu trang')
        ->assertSee(__('dash.rec_title_view'))->assertSee(__('dash.rec_all'));
    Exceptions::assertReported(QueryException::class);

    app(Tenancy::class)->enter(1, function () use ($reader, &$broken): void {
        $page = Livewire::actingAs($reader)->test(Dashboard::class)->call('retry', 'activity')
            ->assertSee(__('dash.retry_failed', ['card' => __('dash.act_title')]))->assertNotDispatched('dash-focus');

        $broken = false;
        $page->call('retry', 'activity')->assertDontSee(__('dash.card_error'))->assertSee('Đầu trang')
            ->assertSee(__('dash.retry_done', ['card' => __('dash.act_title')]))
            ->assertDispatched('dash-focus', id: 'tq-h-act');
    });
});

it('stops a slow read at the log\'s time limit: the card says so and the rest of the page stands', function (): void {
    $reader = dashActMember('Ngọc Anh', ['activity.view', 'entries.view']);
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'Đầu trang']]);
    $slow = new class extends BoundedRead
    {
        /** @var list<int> */
        public array $limits = [];

        #[Override]
        public function within(Closure $read, int $milliseconds = 3000): mixed
        {
            $this->limits[] = $milliseconds;

            return parent::within(function () use ($read): mixed {
                DB::select('select pg_sleep(1)');

                return $read();
            }, 50);
        }
    };
    app()->instance(BoundedRead::class, $slow);
    Exceptions::fake();

    $this->actingAs($reader)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.card_error'))->assertDontSee('Đầu trang')->assertSee(__('dash.rec_all'));
    expect($slow->limits)->toBe([3000]);
    Exceptions::assertNothingReported();
});

it('writes the sentence in each admin language, and keeps the capitals of a word like HTTPS', function (string $locale, string $first, string $second): void {
    $reader = dashActMember('Ngọc Anh');
    dashActRow('tenancy.domain.https_requested', 1, ['actor_id' => $reader->id, 'created_at' => now()->subMinute(), 'meta' => ['hostnames' => ['shop.example', 'www.shop.example']]]);
    dashActRow('cms.menu.saved', 1, ['actor_id' => $reader->id, 'meta' => ['name' => 'Menu <b>A</b>']]);

    app()->setLocale($locale);
    app(Tenancy::class)->enter(1, function () use ($reader, $first, $second): void {
        $html = Livewire::actingAs($reader)->test(Dashboard::class)->assertDontSeeHtml('Menu <b>A</b>')->html();
        $lines = dashActLines($html);
        expect($lines)->toHaveCount(2)
            ->and($lines[0])->toContain($first)
            ->and($lines[1])->toContain($second);
    });
})->with([
    ['vi', 'Ngọc Anh lưu trình đơn «Menu <b>A</b>»', 'Ngọc Anh yêu cầu bật HTTPS cho tên miền «shop.example, www.shop.example»'],
    ['en', 'Ngọc Anh: menu saved «Menu <b>A</b>»', 'Ngọc Anh: HTTPS requested for a domain «shop.example, www.shop.example»'],
    ['ja', 'Ngọc Anh：メニューを保存「Menu <b>A</b>」', 'Ngọc Anh：ドメインの HTTPS を要求「shop.example, www.shop.example」'],
    ['zh', 'Ngọc Anh：保存菜单「Menu <b>A</b>」', 'Ngọc Anh：为域名申请 HTTPS「shop.example, www.shop.example」'],
]);

it('puts a colon before a label with a subject of its own, and keeps the capital of a foreign word', function (string $locale, string $code, string $expected): void {
    $reader = dashActMember('Ngọc Anh');
    dashActRow($code, 1, ['actor_id' => $reader->id]);

    app()->setLocale($locale);
    app(Tenancy::class)->enter(1, function () use ($reader, $expected): void {
        $lines = dashActLines(Livewire::actingAs($reader)->test(Dashboard::class)->html());
        expect($lines)->toHaveCount(1)->and($lines[0])->toContain($expected);
    });
})->with([
    ['vi', 'tenancy.domain.failing', 'Ngọc Anh: Tên miền không còn trỏ về hệ thống'],
    ['vi', 'tenancy.domain.expiring', 'Ngọc Anh: Tên miền sắp ngừng chạy vì trỏ sai đã lâu'],
    ['vi', 'tenancy.domain.recovered', 'Ngọc Anh: Tên miền trỏ đúng trở lại'],
    ['vi', 'rbac.owner.recovered', 'Ngọc Anh: Nền tảng đặt lại Chủ website'],
    ['en', 'tenancy.domain.failing', 'Ngọc Anh: Domain no longer points here'],
    ['ja', 'settings.consent_policy_page.changed', 'Ngọc Anh：Cookie 通知のプライバシーページを変更'],
]);
