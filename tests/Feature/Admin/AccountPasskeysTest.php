<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * «Tài khoản của tôi» › «Bảo mật» › «Khóa truy cập (passkey)»: the member's own passkeys on the host
 * the page is open on, adding one (password, the browser's prompt, a name), renaming and removing
 * one. A real key signs (SoftPasskey); the browser's side is admin-passkey.js
 * (tests/js/admin-passkey.test.mjs).
 */

const APK_GOOGLE = 'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    app()->setLocale('vi');
    Notification::fake();
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    apkOnHost('a.test');
});

function apkOnHost(string $host): void
{
    app()->instance('request', Request::create('https://'.$host.'/admin/account'));
}

function apkMember(bool $twoFactor = true): User
{
    $user = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    RateLimiter::clear('confirm-identity:'.$user->id);
    if ($twoFactor) {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();
        $service->enable($user, $secret, totpCode($secret, -1));
    }

    return $user->fresh();
}

/** A stored passkey (as PasskeyService keeps one), straight in the table. */
function apkKey(User $user, string $name, string $host = 'a.test', array $credential = [], array $attributes = []): Passkey
{
    return Passkey::query()->create([
        'user_id' => $user->id,
        'rp_id' => $host,
        'credential_id' => Str::random(22),
        'credential' => $credential,
        'name' => $name,
        ...$attributes,
    ]);
}

/** @return Livewire\Features\SupportTesting\Testable */
function apkPage(User $user): mixed
{
    return Livewire::actingAs($user)->test(Account::class)->set('tab', 'security');
}

/** Runs $fn on site 1, where the member's account page is. */
function apkOnSite(Closure $fn): void
{
    app(Tenancy::class)->enter(1, $fn);
}

it('shows an empty card that says what is needed and how many may be added', function (): void {
    $user = apkMember();

    apkOnSite(fn () => apkPage($user)
        ->assertSeeHtmlInOrder(['Khóa truy cập (passkey)', 'Chưa có khóa', 'Qua bước 2 khi đăng nhập bằng vân tay'])
        ->assertSeeHtml('Khóa chỉ dùng được trên địa chỉ <b>a.test</b>.')
        ->assertSeeHtmlInOrder(['Bạn cần', 'Máy tính hoặc điện thoại có vân tay'])
        ->assertSee('Mỗi địa chỉ tối đa 10 khóa · còn thêm được 10. Cần nhập lại mật khẩu.')
        ->assertSeeHtml('data-bs-lazy="bsPasskey"')
        ->assertDontSee('Tài khoản này chưa có bước 2')
        ->assertDontSee('Trình duyệt này chưa hỗ trợ khóa truy cập')
        ->assertDontSee('Nhân sự nền tảng vẫn phải giữ ứng dụng xác thực'));
});

it('lists only the member\'s own passkeys on this host, with provider, sync and last use', function (): void {
    $user = apkMember();
    apkKey($user, 'Laptop văn phòng', credential: ['aaguid' => APK_GOOGLE, 'backupEligible' => true], attributes: ['last_used_at' => now()]);
    apkKey($user, 'Khóa USB', attributes: ['last_used_at' => now()->subDay()]);
    apkKey($user, 'Máy cũ', attributes: ['last_used_at' => '2026-01-15 05:00:00+00']);
    apkKey($user, 'Máy chưa dùng');
    apkKey($user, 'Ở địa chỉ khác', 'b.test');
    apkKey(apkMember(), 'Của người khác');

    apkOnSite(fn () => apkPage($user)
        ->assertSee('4 khóa')
        ->assertSeeHtmlInOrder(['Laptop văn phòng', 'Đồng bộ giữa các máy', 'Trình quản lý mật khẩu Google', 'Dùng lần cuối hôm nay lúc'])
        ->assertSeeHtmlInOrder(['Khóa USB', 'Chỉ trên thiết bị này', 'Dùng lần cuối hôm qua lúc'])
        ->assertSeeHtmlInOrder(['Máy cũ', 'Dùng lần cuối 15/01/2026'])
        ->assertSeeHtmlInOrder(['Máy chưa dùng', 'Chưa dùng lần nào'])
        ->assertSee('Thêm '.now('Asia/Ho_Chi_Minh')->format('d/m/Y'))
        ->assertSee('aria-label="Đổi tên khóa Laptop văn phòng"', false)
        ->assertSee('aria-label="Xóa khóa Khóa USB"', false)
        ->assertSee('còn thêm được 6')
        ->assertDontSee('Ở địa chỉ khác')
        ->assertDontSee('Của người khác')
        ->assertDontSee('Bạn cần'));
});

it('locks adding at ten passkeys on this host, and says why', function (): void {
    $user = apkMember();
    foreach (range(1, PasskeyService::MAX_PER_HOST) as $i) {
        apkKey($user, 'Máy '.$i);
    }
    apkKey($user, 'Ở địa chỉ khác', 'b.test');

    apkOnSite(fn () => apkPage($user)
        ->assertSee('10 khóa')
        ->assertSee('Đã đủ 10 khóa cho địa chỉ này. Xóa một khóa cũ để thêm khóa mới.')
        ->call('openPasskeyAdd')->assertSet('dialogOpen', false)->assertSet('dialog', ''));
});

it('tells a browser without passkeys, and locks adding there', function (): void {
    $user = apkMember();
    apkKey($user, 'Laptop văn phòng');

    apkOnSite(fn () => apkPage($user)
        ->set('pkUnsupported', true)
        ->assertSee('Trình duyệt này chưa hỗ trợ khóa truy cập. Mở trang bằng Chrome')
        ->assertSee('Trình duyệt này chưa hỗ trợ khóa truy cập.')
        ->assertSee('Laptop văn phòng')
        ->call('openPasskeyAdd')->assertSet('dialogOpen', false));
});

it('warns an account with no second step, and locks adding until a password is set', function (): void {
    $user = apkMember(twoFactor: false);
    User::query()->whereKey($user->id)->update(['password' => '']);
    $user = $user->fresh();

    apkOnSite(fn () => apkPage($user)
        ->assertSee('Tài khoản này chưa có bước 2 nên khóa truy cập chưa được dùng tới.')
        ->assertSee('Tài khoản này chưa có mật khẩu (đăng nhập bằng Google/Facebook) nên chưa làm được việc này. Đăng xuất, bấm "Quên mật khẩu" ở trang đăng nhập để đặt mật khẩu, rồi quay lại đây.')
        ->call('openPasskeyAdd')->assertSet('dialogOpen', false));
});

it('gives no warning when a password sign-in asks the emailed code', function (): void {
    $user = apkMember(twoFactor: false);

    apkOnSite(fn () => apkPage($user)
        ->assertDontSee('Tài khoản này chưa có bước 2')
        ->call('openPasskeyAdd')->assertSet('dialog', 'pkAdd')->assertSet('pkStep', 'ask'));
});

it('reminds platform staff on the console that the app stays', function (): void {
    $user = apkMember();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    app()->instance('request', Request::create('http://'.config('tenancy.platform_host').'/account'));

    apkPage($user)
        ->assertSee('Nhân sự nền tảng vẫn phải giữ ứng dụng xác thực. Mất máy có khóa thì dùng mã 6 số trên ứng dụng hoặc một mã khôi phục.')
        ->assertSeeHtml('Khóa chỉ dùng được trên địa chỉ <b>'.e((string) config('tenancy.platform_host')).'</b>.')
        ->assertDontSee('Tài khoản này chưa có bước 2');
});

it('adds a passkey: password, the browser\'s prompt, then a name', function (): void {
    $user = apkMember();
    $key = new SoftPasskey('a.test', APK_GOOGLE, true);

    apkOnSite(function () use ($user, $key): void {
        $page = apkPage($user)->call('openPasskeyAdd')
            ->assertSet('dialog', 'pkAdd')->assertSet('pkStep', 'ask')->assertSet('dialogOpen', true)
            ->assertSee('Bước 1/3 · Nhập lại mật khẩu để xác nhận là bạn.')
            ->call('passkeyOptions')->assertHasErrors('confirmPassword')->assertSet('pkStep', 'ask')
            ->set('confirmPassword', 'sai-mat-khau')->call('passkeyOptions')
            ->assertSee('Mật khẩu chưa đúng')->assertSet('pkStep', 'ask')
            ->set('confirmPassword', 'old-password-123')->call('passkeyOptions')
            ->assertHasNoErrors()->assertSet('pkStep', 'wait')->assertSet('pkWaiting', true)->assertSet('confirmPassword', '')
            ->assertDispatched('account-passkey-create', fn (string $name, array $params): bool => json_decode($params['options'], true)['rp']['id'] === 'a.test')
            ->assertSee('Bước 2/3 · Xác nhận trên máy.')->assertSee('Đang chờ máy xác nhận…');

        $page->call('passkeyCreated', $key->create($page->get('pkOptions')))
            ->assertSet('pkStep', 'name')->assertSet('pkWaiting', false)->assertSet('pkOptions', '')
            ->assertSet('pkName', 'Trình quản lý mật khẩu Google')
            ->assertSee('Bước 3/3 · Đặt tên cho khóa.')->assertSee('Bỏ qua, giữ tên gợi ý')->assertSee('Lưu khóa')
            ->set('pkName', '   ')->call('savePasskeyName')->assertHasErrors('pkName')
            ->assertSee('Nhập một cái tên để sau này nhận ra máy này.')
            ->set('pkName', str_repeat('a', 81))->call('savePasskeyName')->assertSee('Tên dài quá 80 ký tự. Rút ngắn lại.')
            ->set('pkName', '  Laptop văn phòng ')->call('savePasskeyName')
            ->assertHasNoErrors()->assertSet('dialogOpen', false)->assertSet('pkStep', '')
            ->assertSet('toast', 'Đã thêm khóa «Laptop văn phòng». Đã gửi thông báo tới chuông và email của bạn.')
            ->assertSeeHtmlInOrder(['Laptop văn phòng', 'Đồng bộ giữa các máy', 'Vừa thêm']);
    });

    $stored = Passkey::query()->where('user_id', $user->id)->sole();
    expect($stored->name)->toBe('Laptop văn phòng')->and($stored->rp_id)->toBe('a.test');
});

it('keeps the suggested name when the member skips naming or closes the dialog', function (string $how): void {
    $user = apkMember();
    $key = new SoftPasskey('a.test', APK_GOOGLE);

    apkOnSite(function () use ($user, $key, $how): void {
        $page = apkPage($user)->call('openPasskeyAdd')->set('confirmPassword', 'old-password-123')->call('passkeyOptions');
        $page->call('passkeyCreated', $key->create($page->get('pkOptions')))->set('pkName', 'Tên chưa lưu');
        $how === 'skip' ? $page->call('closeDialog') : $page->set('dialogOpen', false);
        $page->assertSet('dialog', '')->assertSet('pkName', '')
            ->assertSet('toast', 'Đã thêm khóa «Trình quản lý mật khẩu Google». Đã gửi thông báo tới chuông và email của bạn.')
            ->assertSee('Vừa thêm');
    });

    expect(Passkey::query()->where('user_id', $user->id)->sole()->name)->toBe('Trình quản lý mật khẩu Google');
})->with(['skip', 'close']);

it('reads a prompt the member cancelled, and one on a device that already has a key', function (): void {
    $user = apkMember();

    apkOnSite(fn () => apkPage($user)->call('openPasskeyAdd')->set('confirmPassword', 'old-password-123')->call('passkeyOptions')
        ->call('passkeyFailed', 'cancel')
        ->assertSet('pkWaiting', false)->assertSet('pkError', 'cancel')
        ->assertSee('Trình duyệt đã đóng hộp thoại tạo khóa.')
        ->assertSee('Bạn đã hủy, hoặc để quá lâu chưa xác nhận trên máy. Bấm «Thử lại» khi sẵn sàng.')
        ->call('passkeyRetry')->assertSet('pkWaiting', true)->assertSet('pkError', '')
        ->assertDispatched('account-passkey-create')
        ->call('passkeyFailed', 'exists')->assertSet('pkError', 'exists')
        ->assertSee('Máy hoặc trình quản lý mật khẩu này đã có khóa cho địa chỉ này rồi')
        ->call('passkeyRetry')->call('passkeyFailed', 'something-else')->assertSet('pkError', 'failed')
        ->assertSee(__('admin.account.pk_err_failed'))->assertDontSee(__('admin.account.pk_wait_closed')));

    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('goes back to the password when the prompt\'s options ran out, and an answer that came too late is refused', function (): void {
    $user = apkMember();
    $key = new SoftPasskey('a.test');

    apkOnSite(function () use ($user, $key): void {
        $page = apkPage($user)->call('openPasskeyAdd')->set('confirmPassword', 'old-password-123')->call('passkeyOptions');
        $late = $key->create($page->get('pkOptions'));
        $page->call('passkeyFailed', 'cancel');
        $this->travel(PasskeyService::TTL + 1)->seconds();
        $page->call('passkeyRetry')->assertSet('pkStep', 'ask')->assertSet('pkOptions', '')->assertSee('Bước 1/3');

        $page->set('confirmPassword', 'old-password-123')->call('passkeyOptions')->assertSet('pkStep', 'wait');
        $page->call('passkeyCreated', $late)->assertSet('pkStep', 'wait')->assertSet('pkError', 'refused')
            ->assertSee(__('admin.account.pk_err_refused'))->assertDontSee(__('admin.account.pk_err_cancel'))
            // «Thử lại» does ask for the password again, as the line says
            ->call('passkeyRetry')->assertSet('pkStep', 'ask')->assertSet('pkError', '');
    });

    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('says a passkey was not kept when its answer is empty, and keeps none', function (): void {
    $user = apkMember();

    apkOnSite(fn () => apkPage($user)->call('openPasskeyAdd')->set('confirmPassword', 'old-password-123')->call('passkeyOptions')
        ->call('passkeyCreated', '{}')->assertSet('pkError', 'refused')->assertSee(__('admin.account.pk_err_refused')));

    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('closes the browser\'s prompt when the dialog closes while it waits', function (): void {
    $user = apkMember();

    apkOnSite(fn () => apkPage($user)->call('openPasskeyAdd')->set('confirmPassword', 'old-password-123')->call('passkeyOptions')
        ->call('closeDialog')->assertDispatched('account-passkey-abort')
        ->assertSet('pkStep', '')->assertSet('pkWaiting', false)->assertSet('pkOptions', '')->assertSet('toast', ''));

    expect(session()->has(PasskeyService::REGISTER))->toBeFalse();
});

it('says when too many passwords were tried', function (): void {
    $user = apkMember();

    apkOnSite(function () use ($user): void {
        $page = apkPage($user)->call('openPasskeyAdd');
        foreach (range(1, 5) as $ignored) {
            $page->set('confirmPassword', 'sai-mat-khau')->call('passkeyOptions');
        }
        $page->set('confirmPassword', 'old-password-123')->call('passkeyOptions')->assertSet('pkStep', 'ask')
            ->assertSee('Bạn đã thử sai nhiều lần. Hãy thử lại sau');
    });
});

it('renames one of the member\'s passkeys with no password', function (): void {
    $user = apkMember();
    $passkey = apkKey($user, 'Laptop văn phòng');

    apkOnSite(fn () => apkPage($user)->call('openPasskeyRename', $passkey->ulid)
        ->assertSet('dialog', 'pkRen')->assertSet('pkStep', 'name')->assertSet('pkName', 'Laptop văn phòng')
        ->assertSee('Đổi tên khóa')->assertSee('Tên chỉ để bạn nhận ra máy, không ảnh hưởng tới việc đăng nhập.')->assertSee('Lưu tên')
        ->set('pkName', '')->call('savePasskeyName')->assertSee('Nhập một cái tên để sau này nhận ra máy này.')
        ->set('pkName', 'iPhone của Hà')->call('savePasskeyName')
        ->assertSet('dialogOpen', false)->assertSet('toast', 'Đã đổi tên khóa thành «iPhone của Hà».')
        ->assertSee('iPhone của Hà'));

    expect($passkey->fresh()->name)->toBe('iPhone của Hà');
});

it('removes one of the member\'s passkeys and tells the browser which ones remain', function (): void {
    $user = apkMember();
    $gone = apkKey($user, 'Laptop văn phòng', credential: ['aaguid' => APK_GOOGLE]);
    $kept = apkKey($user, 'Khóa USB');

    apkOnSite(fn () => apkPage($user)->call('openPasskeyRemove', $gone->ulid)
        ->assertSet('dialog', 'pkDel')->assertSet('pkStep', 'confirm')
        ->assertSee('Xóa khóa truy cập?')->assertSee('Không hoàn tác được. Muốn dùng lại máy này thì thêm khóa mới.')
        ->assertSee('Khóa «Laptop văn phòng» sẽ không dùng được để qua bước 2 trên a.test nữa.')
        ->assertSee('Trình quản lý mật khẩu Google')
        ->assertDontSee('đã cho kết nối vào website cũng sẽ dừng')
        ->call('removePasskey')
        ->assertDispatched('account-passkey-signal', fn (string $name, array $params): bool => $params['accepted']['rpId'] === 'a.test'
            && $params['accepted']['allAcceptedCredentialIds'] === [$kept->credential_id])
        ->assertSet('dialogOpen', false)
        ->assertSet('toast', 'Đã xóa khóa «Laptop văn phòng». Đã gửi thông báo tới chuông và email của bạn.')
        ->assertDontSeeHtml('aria-label="Xóa khóa Laptop văn phòng"')->assertSeeHtml('aria-label="Xóa khóa Khóa USB"')->assertSee('1 khóa'));

    expect(Passkey::query()->whereKey($gone->id)->exists())->toBeFalse()
        ->and(Passkey::query()->whereKey($kept->id)->exists())->toBeTrue()
        ->and(json_decode((string) DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.passkey.removed')->where('actor_id', $user->id)->value('meta'), true))
        ->toBe(['hostname' => 'a.test']);
});

it('asks for outside applications only while a removal is being confirmed', function (): void {
    $user = apkMember();
    $passkey = apkKey($user, 'Laptop văn phòng');
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += str_contains($query->sql, 'oauth_') ? 1 : 0;
    });

    apkOnSite(function () use ($user, $passkey, &$asked): void {
        $page = apkPage($user);
        $page->call('openPasskeyRename', $passkey->ulid)->call('closeDialog');
        expect($asked)->toBe(0);

        $page->call('openPasskeyRemove', $passkey->ulid);
        expect($asked)->toBe(1);

        $page->call('closeDialog');
        expect($asked)->toBe(1);
    });
});

it('never opens another member\'s or another host\'s passkey', function (string $method): void {
    $user = apkMember();
    $others = [apkKey(apkMember(), 'Của người khác'), apkKey($user, 'Ở địa chỉ khác', 'b.test')];

    apkOnSite(function () use ($user, $others, $method): void {
        foreach ([...array_map(fn (Passkey $p): string => $p->ulid, $others), 'not-a-ulid', (string) Str::ulid()] as $ulid) {
            apkPage($user)->call($method, $ulid)->assertSet('dialog', '')->assertSet('dialogOpen', false)
                ->call($method === 'openPasskeyRename' ? 'savePasskeyName' : 'removePasskey');
        }
    });

    expect(Passkey::query()->whereIn('id', array_map(fn (Passkey $p): int => $p->id, $others))->pluck('name')->sort()->values()->all())
        ->toBe(['Của người khác', 'Ở địa chỉ khác']);
})->with(['openPasskeyRename', 'openPasskeyRemove']);

it('keeps the dialog\'s step and target out of the browser\'s hands', function (string $property, mixed $value): void {
    $user = apkMember();

    apkOnSite(fn () => expect(fn () => apkPage($user)->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class));
})->with([
    'step' => ['pkStep', 'name'],
    'target' => ['pkTarget', '01JC0000000000000000000000'],
    'options' => ['pkOptions', '{}'],
    'waiting' => ['pkWaiting', true],
]);

it('only lets support staff look: every passkey action is refused during a support session', function (string $method, bool $withTarget): void {
    $user = apkMember();
    $passkey = apkKey($user, 'Laptop văn phòng');

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    apkOnSite(fn () => apkPage($user)
        ->assertSee('Không làm được khi nhân viên hỗ trợ đang đăng nhập thay thành viên.')
        ->call($method, ...($withTarget ? [$passkey->ulid] : []))
        ->assertForbidden());

    expect($passkey->fresh()?->name)->toBe('Laptop văn phòng');
})->with([
    'open add' => ['openPasskeyAdd', false],
    'open rename' => ['openPasskeyRename', true],
    'open remove' => ['openPasskeyRemove', true],
    'password' => ['passkeyOptions', false],
    'retry' => ['passkeyRetry', false],
    'answer' => ['passkeyCreated', true],
    'prompt ended' => ['passkeyFailed', true],
    'save name' => ['savePasskeyName', false],
    'remove' => ['removePasskey', false],
]);
