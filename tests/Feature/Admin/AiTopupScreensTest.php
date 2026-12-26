<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Ai\Index;
use App\Modules\Admin\Livewire\Platform\Ai\Requests;
use App\Modules\Admin\Livewire\Settings\MoreAiWords;
use App\Modules\Admin\Support\Ai\AiBookMeter;
use App\Modules\Admin\Support\Ai\AskForMoreAi;
use App\Modules\Billing\Actions\CloseAiTopupRequest;
use App\Modules\Billing\Actions\TakeAiTopupRequest;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The two screens of «Liên hệ để mua thêm»: the customer's dialog on «Gói & mức dùng», and the staff's list on
 * the console's AI screen. seedTenancy: customer 1 owns websites 1 (a.test) and 2 (b.test).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate ai_topup_requests, site_notifications, platform_notifications, users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    Queue::fake();
});

afterEach(fn () => resetAiLedger());

/** @param list<string> $permissions a member who may ask handles the website's settings and its billing */
function atsMember(string $name = 'Lê Thu', int $site = 1, string $role = 'Quản lý web', array $permissions = ['settings.manage', 'billing.manage']): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $role, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function atsStaff(string $role = 'billing', string $name = 'Lan'): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => $name]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** @return string the ulid */
function atsAsk(User $user, int $site = 1, ?string $message = null, AiTopupKind $kind = AiTopupKind::Words): string
{
    return app(Tenancy::class)->enter($site, fn (): string => app(AskForMoreAi::class)->ask($user, $kind, $message)['request']['ulid']);
}

function atsCode(string $ulid): string
{
    return (string) DB::table('ai_topup_requests')->where('ulid', $ulid)->value('code');
}

/** What $test does on website 1, as $user. */
function atsOnSite(User $user, Closure $test): void
{
    app(Tenancy::class)->enter(1, function () use ($user, $test): void {
        setPermissionsTeamId(1);
        $test(Livewire::actingAs($user)->test(MoreAiWords::class));
    });
}

function atsList(User $staff): Testable
{
    return Livewire::actingAs($staff)->test(Requests::class);
}

/** The row of request $ulid in the list's $html. */
function atsRow(string $html, string $ulid): string
{
    return Str::before(Str::after($html, 'id="ai-rq-'.$ulid.'"'), '</li>');
}

/** The next statement on the requests that holds $part fails, as when the server is gone. */
function atsBreak(string $part): Closure
{
    $on = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$on, $part): void {
        if ($on && str_contains($query, $part)) {
            throw new QueryException('pgsql', $query, $bindings, new PDOException('server closed the connection'));
        }
    });

    return function () use (&$on): void {
        $on = false;
    };
}

it('sends the request from the dialog and says its code', function (): void {
    atsOnSite(atsMember(), function (Testable $page): void {
        $page->assertSee('Liên hệ để mua thêm')->assertSet('isOpen', false)
            ->call('start')->assertSee('Lời nhắn cho bộ phận hỗ trợ (không bắt buộc)')->assertSee('Loại cần mua thêm: Từ AI (nội dung chữ)')
            ->set('message', 'Cần dịch 40 sản phẩm')->call('send')
            ->assertSee('Đã gửi yêu cầu — bộ phận hỗ trợ sẽ liên hệ')->assertDontSeeHtml('id="pu-ask-message"')
            ->assertSeeHtml('Mã yêu cầu: <b>'.DB::table('ai_topup_requests')->value('code').'</b>');
    });
    expect(DB::table('ai_topup_requests')->get(['message', 'kind', 'site_id'])->map(fn (object $r): array => (array) $r)->all())
        ->toBe([['message' => 'Cần dịch 40 sản phẩm', 'kind' => 'words', 'site_id' => 1]]);
});

it('shows the open request in place of the form, to its sender and by name to another member', function (): void {
    $asker = atsMember();
    $code = atsCode(atsAsk($asker, message: 'Cần gấp'));

    atsOnSite($asker, fn (Testable $page) => $page->call('start')->assertSee('Bạn đã gửi yêu cầu lúc ')->assertSee($code)->assertSee('Lời nhắn đã gửi: «Cần gấp»')->assertDontSeeHtml('id="pu-ask-message"'));
    atsOnSite(atsMember('Đỗ Nam'), fn (Testable $page) => $page->call('start')->assertSee('Lê Thu đã gửi yêu cầu lúc ')->call('send')->assertSee('Lê Thu đã gửi yêu cầu lúc '));
    expect(DB::table('ai_topup_requests')->count())->toBe(1);
});

it('tells nothing of a request sent from another website', function (): void {
    $code = atsCode(atsAsk(atsMember('Vũ Hưng', 2), 2, 'Lời của web hai'));

    atsOnSite(atsMember(), fn (Testable $page) => $page->call('start')->assertSeeHtml('id="pu-ask-message"')
        ->assertDontSee($code)->assertDontSee('Vũ Hưng')->assertDontSee('Lời của web hai'));
});

it('sends nothing while the platform is signed in for support', function (): void {
    $member = atsMember();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    // Livewire's test requests skip the middleware that starts the session: each is handed this one
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    atsOnSite($member, function (Testable $page) use ($member): void {
        $page->call('start')->set('message', 'Cần gấp');
        app(SupportSession::class)->start(atsStaff('super_admin'), $member, 1, 'Kiểm tra', now()->addMinutes(30));
        setPermissionsTeamId(1);
        $page->call('send')->assertDispatched('bs-toast', text: __('admin.support.locked'))->assertSet('message', 'Cần gấp')->assertSet('sent', '');
    });
    expect(DB::table('ai_topup_requests')->count())->toBe(0);
});

it('shows what came of the last request above the message', function (): void {
    $asker = atsMember();
    $ulid = atsAsk($asker);
    app(CloseAiTopupRequest::class)->handle(atsStaff(), $ulid, 'Đã cộng gói Nội dung M');

    atsOnSite($asker, fn (Testable $page) => $page->call('start')->assertSee('Yêu cầu trước ('.atsCode($ulid).') đã xong lúc ')->assertSee('Đã cộng gói Nội dung M')->assertSeeHtml('id="pu-ask-message"'));
});

it('keeps the message when the request cannot be sent, and sends it on the next try', function (): void {
    atsOnSite(atsMember(), function (Testable $page): void {
        $page->call('start')->set('message', 'Giữ lại nhé');
        $mend = atsBreak('insert into ai_topup_requests');
        $page->call('send')->assertSee('Chưa gửi được yêu cầu. Lời nhắn của bạn vẫn còn ở đây — bấm «Thử lại».')->assertSet('message', 'Giữ lại nhé')->assertSee('Thử lại');
        $mend();
        $page->call('send')->assertSee('Đã gửi yêu cầu')->assertSet('failed', false);
    });
    expect(DB::table('ai_topup_requests')->pluck('message')->all())->toBe(['Giữ lại nhé']);
});

it('offers the dialog to nobody who may not send a request there', function (): void {
    $chief = atsStaff('super_admin');
    atsOnSite($chief, fn (Testable $page) => $page->assertDontSee('Liên hệ để mua thêm')->call('start')->assertForbidden());
    atsOnSite($chief, fn (Testable $page) => $page->call('send')->assertForbidden());

    $writer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($writer, 'writer', ['entries.view']));
    atsOnSite($writer->fresh(), fn (Testable $page) => $page->assertForbidden());
});

it('neither opens nor sends for a member who does not handle the billing, called directly or after the right is gone', function (): void {
    $asker = atsMember();
    $code = atsCode(atsAsk($asker, message: 'Lời của chủ'));
    $admin = atsMember('Đỗ Nam', role: 'Quản trị', permissions: ['settings.manage']);

    atsOnSite($admin, fn (Testable $page) => $page->assertOk()->assertDontSee('Liên hệ để mua thêm')
        // the page's state is the browser's to set: an open dialog still reads nothing
        ->set('isOpen', true)->assertDontSee($code)->assertDontSee('Lời của chủ')
        ->call('start')->assertForbidden());
    DB::connection('pgsql_admin')->table('ai_topup_requests')->delete();
    atsOnSite($admin, fn (Testable $page) => $page->set('isOpen', true)->set('message', 'Cần gấp')->call('send')->assertForbidden());

    // opened by someone who may; the request is sent by someone who may not
    atsOnSite($asker, function (Testable $page) use ($admin): void {
        $page->call('start')->set('message', 'Cần gấp');
        $this->actingAs($admin);
        $page->call('send')->assertForbidden();
    });
    // the right on another website is not the right on this one; the team atsOnSite() set would put the role here
    app(TeamContext::class)->forget();
    app(Tenancy::class)->enter(2, fn () => grantRole($admin, 'owner', ['settings.manage', 'billing.manage']));
    expect(app(Tenancy::class)->enter(2, fn (): bool => Gate::forUser($admin->fresh())->allows('view', CustomerBilling::class)))->toBeTrue();
    atsOnSite($admin->fresh() ?? $admin, fn (Testable $page) => $page->set('isOpen', true)->call('send')->assertForbidden());
    expect(DB::table('ai_topup_requests')->count())->toBe(0);
});

it('gives the staff every fact of a request', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['name' => 'Công ty An Vinh']);
    $period = now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString();
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'ats-'.strtolower((string) Str::ulid()), 'name' => 'P', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'ai.words_monthly', 'value' => '1000']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    $admin->table('sites')->where('tenant_id', 1)->update(['plan_id' => $plan]);
    $admin->table('ai_usage_monthly')->insert(['tenant_id' => 1, 'period' => $period, 'words_used' => 580, 'calls' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $first = atsAsk(atsMember(), message: 'Cần gấp');
    $gone = atsMember('Vũ Hưng', 2);
    $second = atsAsk($gone, 2);
    $admin->table('model_has_roles')->where('model_id', $gone->id)->delete();
    $admin->table('ai_usage_monthly')->update(['words_used' => 1000]);
    $admin->table('sites')->where('id', 2)->update(['deleted_at' => now()]);

    atsList(atsStaff())
        ->assertSee('Công ty An Vinh')->assertSee('a.test')->assertSee(atsCode($first))->assertSee('Cần mua thêm: Từ AI')
        ->assertSee('Người gửi: Lê Thu (Quản lý web)')->assertSee('Người gửi: Vũ Hưng (không còn là thành viên)')
        ->assertSee('Lúc gửi còn 420 từ')->assertSee('Hiện còn 0 từ')->assertSee('«Cần gấp»')->assertSee('Khách không để lại lời nhắn.')
        ->assertSee('Website đang trong thùng rác.')
        ->assertSee('Khách này còn yêu cầu '.atsCode($second).' đang mở từ b.test. Từ AI tính chung cho mọi website của khách — xem yêu cầu kia trước khi cộng để không cộng hai lần.')
        ->assertSee('Khách này còn yêu cầu '.atsCode($first).' đang mở từ a.test.')
        ->assertSee('Mở hồ sơ khách')->assertDontSee('chưa đọc được');
});

it('says when the account that asked is gone, and keeps the dash for one without a name', function (): void {
    $gone = atsAsk(atsMember());
    $nameless = atsAsk(atsMember('Vũ Hưng', 2), 2);
    $admin = DB::connection('pgsql_admin');
    $admin->table('users')->where('name', 'Vũ Hưng')->update(['name' => '']);
    $admin->table('ai_topup_requests')->where('ulid', $gone)->update(['requested_by' => null]);

    $html = atsList(atsStaff())->html();
    expect(atsRow($html, $gone))->toContain('<span>Người gửi: Tài khoản đã xóa</span>')->not->toContain('không còn là thành viên')
        ->and(atsRow($html, $nameless))->toContain('<span>Người gửi: —</span>');
});

it('says that the customer is suspended, in one line with the website\'s own state first, and changes no button', function (): void {
    $ulid = atsAsk(atsMember());
    $staff = atsStaff();
    $admin = DB::connection('pgsql_admin');
    $row = fn (): string => atsRow(atsList($staff)->html(), $ulid);
    expect($row())->not->toContain('Khách đang tạm ngưng.')->toContain('Nhận xử lý');

    $admin->table('tenants')->where('id', 1)->update(['status' => 'suspended']);
    expect($row())->toContain('Khách đang tạm ngưng.')->toContain('Nhận xử lý')->toContain('Mở hồ sơ khách');

    // one line a row: what the row said before still wins
    $admin->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    expect($row())->toContain('Website đang tạm ngưng.')->not->toContain('Khách đang tạm ngưng.');
    $admin->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);
    expect($row())->toContain('Khách đã đóng tài khoản.')->not->toContain('đang tạm ngưng.');
});

it('reads what is left as the customer\'s own page does, and says when it cannot', function (): void {
    atsAsk(atsMember());
    $left = (int) DB::table('ai_topup_requests')->value('left_when_sent');
    $words = number_format($left, 0, ',', '.');
    $staff = atsStaff();

    atsList($staff)->assertSee("Lúc gửi còn {$words} từ")->assertSee("Hiện còn {$words} từ");
    $mend = atsBreak('ai_usage_monthly');
    atsList($staff)->assertSee('Hiện còn chưa đọc được')->assertSee("Lúc gửi còn {$words} từ");
    $mend();
});

it('counts what each customer has left now from its own use and what it bought', function (): void {
    siteBToSecondCustomer();
    aiWordsPlan(1000);
    aiWordsPlan(300, 2);
    $first = atsAsk(atsMember());
    $second = atsAsk(atsMember('Vũ Hưng', 2), 2);
    // customer 1: 900 used, 100 of them from what it bought, so 200 of its plan is left, and 260 bought;
    // customer 2: 50 used, so 250 of its plan is left, and 40 bought. What has expired counts for nobody.
    aiWordsBought(5000, days: -1);
    aiWordsBought(260);
    aiWordsBought(40, 2);
    $month = ['period' => now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString(), 'calls' => 1, 'created_at' => now(), 'updated_at' => now()];
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->insert([
        ['tenant_id' => 1, 'words_used' => 900, 'words_from_lots' => 100, ...$month],
        ['tenant_id' => 2, 'words_used' => 50, 'words_from_lots' => 0, ...$month],
    ]);

    $page = atsList(atsStaff());
    foreach ([[$first, 1, 1000, 460], [$second, 2, 300, 290]] as [$ulid, $site, $sent, $now]) {
        expect(atsRow($page->html(), $ulid))->toContain('Lúc gửi còn '.number_format($sent, 0, ',', '.').' từ')->toContain("Hiện còn {$now} từ")
            // the figure the customer's own page and the AI jobs go by
            ->and(app(Tenancy::class)->enter($site, fn (): int => app(AiBookMeter::class)->pool('words')['left']))->toBe($now);
    }
});

it('takes a request and closes it with one line', function (): void {
    $ulid = atsAsk(atsMember());
    $code = atsCode($ulid);

    $page = atsList(atsStaff())->assertDontSee('Đang xử lý: Lan')
        ->call('take', $ulid)
        ->assertDispatched('bs-toast', text: "Đã nhận xử lý yêu cầu {$code}. Người khác thấy bạn đang xử lý.")->assertDispatched(Requests::CHANGED)
        ->assertSee('Đang xử lý: Lan · ')
        ->call('askResult', $ulid)->assertSet('isClosing', true)->assertSee("Đóng yêu cầu {$code}")
        ->call('close')->assertHasErrors('result')->assertSee('Viết một dòng kết quả để khách biết yêu cầu đã xử lý thế nào.')
        ->set('result', 'Đã cộng 50.000 từ')->call('close')->assertHasNoErrors()->assertSet('isClosing', false)
        ->assertDispatched('bs-toast', text: "Đã đóng yêu cầu {$code}. Khách nhận kết quả qua chuông thông báo và email.")
        ->assertSee('Không còn yêu cầu nào đang mở — mọi yêu cầu đã xử lý xong.')
        ->call('pick', 'done')->assertSee('Kết quả:')->assertSee('Đã cộng 50.000 từ')->assertSee('Đóng bởi Lan · ');
    expect($page->get('shown'))->toBe([$ulid]);
});

it('says who was first, changes the row in its place and keeps the words written', function (): void {
    $ulid = atsAsk(atsMember());
    [$me, $other] = [atsStaff(), atsStaff('support', 'Phạm Hà')];

    $page = atsList($me);
    app(TakeAiTopupRequest::class)->handle($other, $ulid);
    $page->call('take', $ulid)->assertSee('Phạm Hà vừa nhận yêu cầu này lúc ')->assertSee('Hàng đã cập nhật.')->assertSee('Đang xử lý: Phạm Hà · ');

    $page->call('askResult', $ulid)->set('result', 'Tôi viết dở');
    app(CloseAiTopupRequest::class)->handle($other, $ulid, 'Đã gọi khách');
    // the row takes the focus once that dialog closes: a bare $watch() would be stopped at once, as Alpine calls
    // what the expression gives back
    expect($page->html())->toContain('x-init="void $wire.$watch(');
    $page->call('close')->assertSet('isClosing', true)->assertSet('result', 'Tôi viết dở')->assertDispatched('ai-rq-focus', id: 'ai-rq-dismiss')
        ->assertSee('Phạm Hà vừa đóng yêu cầu này lúc ')->assertSee('Kết quả bạn viết chưa gửi cho khách; chữ vẫn còn ở đây để chép.')->assertSee('Đóng hộp')
        ->assertSee('Đã gọi khách')
        ->call('close');
    expect(DB::table('ai_topup_requests')->value('result'))->toBe('Đã gọi khách');
});

it('keeps the line of result when it cannot be saved', function (): void {
    $ulid = atsAsk(atsMember());
    $staff = atsStaff();
    app(TakeAiTopupRequest::class)->handle($staff, $ulid);

    $page = atsList($staff)->call('askResult', $ulid)->set('result', 'Đã cộng');
    $mend = atsBreak("set status = 'done'");
    $page->call('close')->assertSee('Chưa lưu được. Dòng kết quả vẫn còn ở đây — bấm «Thử lại».')->assertSet('result', 'Đã cộng')->assertSet('isClosing', true);
    $mend();
    $page->call('close')->assertSet('isClosing', false);
    expect(DB::table('ai_topup_requests')->value('status'))->toBe('done');
});

it('says when there is no request, and when the list does not load', function (): void {
    $staff = atsStaff();
    atsList($staff)->assertSee('Chưa có yêu cầu mua thêm nào');

    $mend = atsBreak('ai_topup_requests');
    $page = atsList($staff)->assertSee('Chưa tải được danh sách yêu cầu')->assertDontSee('Chưa có yêu cầu mua thêm nào');
    $mend();
    $page->call('retry')->assertSee('Chưa có yêu cầu mua thêm nào')->assertDispatched('aic-focus', id: 'ai-panel-tab-requests');
});

it('shows older requests under the newest, in as many statements for forty as for one', function (): void {
    $staff = atsStaff();
    $add = function (int $n): string {
        $ulid = (string) Str::ulid();
        $user = User::factory()->create();
        DB::connection('pgsql_admin')->table('ai_topup_requests')->insert(['ulid' => $ulid, 'code' => 'MT-'.strtr(str_pad((string) $n, 6, 'A', STR_PAD_LEFT), '01', 'XY'), 'site_id' => 1 + $n % 2, 'tenant_id' => 1,
            'kind' => 'words', 'requested_by' => $user->id, 'status' => 'done', 'handled_by' => $user->id, 'handled_at' => now(), 'closed_at' => now(), 'result' => 'Xong']);

        return $ulid;
    };
    $draw = function (Testable $page): int {
        app(PlatformAccess::class)->forgetMemo();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('$refresh');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $sent = [$add(1)];
    $one = $draw(atsList($staff)->call('pick', 'done'));
    foreach (range(2, 45) as $n) {
        $sent[] = $add($n);
    }
    $newest = array_reverse($sent);

    $page = atsList($staff)->call('pick', 'done')->assertSee('Xem thêm yêu cầu');
    expect($page->get('shown'))->toBe(array_slice($newest, 0, 20));

    $mend = atsBreak('"id" <');
    $page->call('showMore')->assertSee('Chưa tải thêm được. Các yêu cầu đã hiện vẫn còn đây.');
    $mend();
    expect($page->get('shown'))->toHaveCount(20);

    $page->call('showMore')->assertDontSee('Chưa tải thêm được');
    expect($page->get('shown'))->toBe(array_slice($newest, 0, 40))->and($draw($page))->toBe($one);
    $page->call('showMore')->assertSee('Đã hiện hết yêu cầu.')->assertDispatched('ai-rq-focus', id: 'ai-rq-'.$newest[40]);
    expect($page->get('shown'))->toBe($newest);

    // the bell's notice of an old one: its list, and the request in its place under the newest
    $old = Livewire::withQueryParams(['yeu-cau' => $sent[0]])->actingAs($staff)->test(Requests::class)
        ->assertSet('filter', 'done')->assertDispatched('ai-rq-focus', id: 'ai-rq-'.$sent[0]);
    expect($old->get('shown'))->toBe([...array_slice($newest, 0, 20), $sent[0]]);
});

it('opens the list, and each thing it does, only to staff with the right', function (): void {
    $ulid = atsAsk(atsMember());
    $staff = atsStaff('support');
    $page = atsList($staff)->assertOk();

    DB::connection('pgsql_admin')->table('permissions')->where('name', 'platform.ai.requests')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
    foreach (['take' => [$ulid], 'askResult' => [$ulid], 'close' => [], 'showMore' => [], 'pick' => ['all'], 'retry' => []] as $method => $with) {
        (clone $page)->call($method, ...$with)->assertForbidden();
    }
    atsList(atsMember('Khách'))->assertForbidden();
    $customer = (string) DB::table('tenants')->where('id', 1)->value('ulid');
    expect(fn () => app(AiBookMeter::class)->leftOfCustomers($staff->fresh(), 'words', [$customer]))->toThrow(AuthorizationException::class)
        ->and(fn () => app(AiBookMeter::class)->leftOfCustomers($staff->fresh(), 'words', []))->toThrow(AuthorizationException::class);
    Livewire::actingAs($staff->fresh())->withQueryParams(['tab' => 'requests'])->test(Index::class)->assertSet('tab', 'logs')->assertDontSee('Yêu cầu «Liên hệ để mua thêm»');
    expect(DB::table('ai_topup_requests')->value('status'))->toBe('new');
});

it('counts the new requests on the tab and in what needs attention', function (): void {
    $ulid = atsAsk(atsMember());
    $staff = atsStaff();

    Livewire::actingAs($staff)->withQueryParams([])->test(Index::class)->assertViewHas('waiting', 1)->assertSee('1 yêu cầu mua thêm từ AI chưa ai nhận')->assertSee('Mở yêu cầu')
        ->tap(fn () => app(TakeAiTopupRequest::class)->handle($staff, $ulid))
        ->dispatch(Requests::CHANGED)->assertViewHas('waiting', 0)->assertDontSee('chưa ai nhận');
    $this->actingAs($staff)->get('http://'.config('tenancy.platform_host').'/ai?tab=requests')->assertOk()->assertSee('Yêu cầu «Liên hệ để mua thêm»');
});

it('puts the card on the plan page only for a website with a plan', function (): void {
    $member = atsMember();
    $page = fn (): string => (string) $this->actingAs($member)->get('http://a.test/admin/settings/plan-usage')->assertOk()->getContent();
    expect($page())->not->toContain('data-pu-buy');

    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'ats-'.strtolower((string) Str::ulid()), 'name' => 'Khởi nghiệp', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    expect($page())->toContain('data-pu-buy')->toContain('Mua thêm dung lượng');
});

it('lists a request that arrived while the only one on screen was being closed', function (): void {
    $first = atsAsk(atsMember());
    $staff = atsStaff();
    app(TakeAiTopupRequest::class)->handle($staff, $first);
    $page = atsList($staff);
    $second = atsAsk(atsMember('Vũ Hưng', 2), 2);

    $page->call('askResult', $first)->set('result', 'Đã cộng')->call('close')
        ->assertDispatched('ai-rq-focus', id: 'ai-panel-tab-requests')
        ->assertSee(atsCode($second))->assertDontSee('Không còn yêu cầu nào đang mở');
    expect($page->get('shown'))->toBe([$second]);
});

it('keeps the other tabs when the count of new requests cannot be read', function (): void {
    atsAsk(atsMember());
    $staff = atsStaff();
    $mend = atsBreak('as fresh');

    Livewire::actingAs($staff)->test(Index::class)->assertViewHas('waiting', 0)->assertDontSee('Chưa tải được số liệu AI')->assertDontSee('chưa ai nhận');
    Livewire::actingAs($staff)->withQueryParams(['tab' => 'requests'])->test(Index::class)->assertSee('Chưa tải được danh sách yêu cầu')->assertDontSee('Chưa tải được số liệu AI');
    $mend();
});

it('keeps the list of requests when the catalog or the cost, which it does not show, cannot be read', function (string $table): void {
    $code = atsCode(atsAsk(atsMember()));
    $staff = atsStaff();
    $open = fn (): Testable => Livewire::actingAs($staff)->withQueryParams(['tab' => 'requests'])->test(Index::class);
    $page = $open()->assertSeeHtml('wire:key="ai-panel-requests"');

    $mend = atsBreak($table);
    $open()->assertSet('failed', false)->assertSee($code)->assertDontSee('Chưa tải được số liệu AI');
    // a list already on screen keeps its place, and with it the result being written in its dialog
    $page->dispatch(Requests::CHANGED)->assertSeeHtml('wire:key="ai-panel-requests"')->assertDontSee('Chưa tải được số liệu AI')
        // the tab that shows the figures still says so
        ->call('openTab', 'overview')->assertSet('failed', true)->assertSee('Chưa tải được số liệu AI');
    $mend();
})->with(['the catalog' => 'from "ai_providers"', 'the cost' => 'from "ai_usage_monthly"']);

it('keeps the message typed when another member\'s request got there first', function (): void {
    $other = atsMember('Đỗ Nam');
    atsOnSite(atsMember(), function (Testable $page) use ($other): void {
        $page->call('start')->set('message', 'Chữ của tôi');
        // asked here, not through atsAsk(): leaving a nested enter() would leave no website in context
        app(AskForMoreAi::class)->ask($other, AiTopupKind::Words, null);
        setPermissionsTeamId(1);
        $page->call('send')->assertSee('Đỗ Nam đã gửi yêu cầu lúc ')->assertSet('message', 'Chữ của tôi');
    });
    expect(DB::table('ai_topup_requests')->count())->toBe(1);
});

it('keeps the dialog standing while what was asked before cannot be read', function (): void {
    atsOnSite(atsMember(), function (Testable $page): void {
        $mend = atsBreak('ai_topup_requests');
        $page->call('start')->assertSeeHtml('id="pu-ask-message"')->set('message', 'Giữ lại')->call('send')
            ->assertOk()->assertSee('Chưa gửi được yêu cầu.')->assertSet('message', 'Giữ lại');
        $mend();
    });
});

it('keeps every row on screen down to the last page, the one opened from the bell in its place', function (): void {
    $user = User::factory()->create();
    $ulids = [];
    foreach (range(1, 225) as $n) {
        $ulids[] = $ulid = (string) Str::ulid();
        DB::connection('pgsql_admin')->table('ai_topup_requests')->insert(['ulid' => $ulid, 'code' => 'MT-'.strtr(str_pad((string) $n, 6, 'A', STR_PAD_LEFT), '01', 'XY'), 'site_id' => 1, 'tenant_id' => 1,
            'kind' => 'words', 'requested_by' => $user->id, 'status' => 'done', 'handled_by' => $user->id, 'handled_at' => now(), 'closed_at' => now(), 'result' => 'Xong']);
    }
    $newest = array_reverse($ulids);
    $bell = $newest[150];
    $page = Livewire::withQueryParams(['yeu-cau' => $bell])->actingAs(atsStaff())->test(Requests::class)->assertSet('filter', 'done');
    $drawn = fn (): array => array_column($page->viewData('rows'), 'ulid');
    expect($drawn())->toBe([...array_slice($newest, 0, 20), $bell]);

    foreach (range(2, 12) as $pages) {
        $page->call('showMore');
        $rows = array_slice($newest, 0, 20 * $pages);
        expect($drawn())->toBe(in_array($bell, $rows, true) ? $rows : [...$rows, $bell]);
    }
    $page->assertSet('next', null)->assertSee('Đã hiện hết yêu cầu.')->assertSeeHtml('id="ai-rq-'.$bell.'"');
});
