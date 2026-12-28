<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Sites\ConnectionsDialog;
use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\StopConnection;
use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\WebsiteConnections;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../Mcp/helpers.php';

/*
 * The platform's page of a website says how many outside applications (Claude Code) are connected to it. Its
 * dialog lists them, and staff who may change websites stop one after a question: the connection, its application
 * and its tokens end at once, with one line in the log.
 */

beforeEach(function (): void {
    mcpWebsites();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    mcpOn();
    app()->setLocale('vi');
    $this->user = mcpStaff();
    connOnConsole();
});

afterEach(function (): void {
    mcpOff();
});

/** The request the screens are drawn in: the console's own host. The test's HTTP calls leave theirs behind. */
function connOnConsole(): void
{
    app()->instance('request', Request::create(mcpUrl('/sites')));
    app(PlatformAccess::class)->forgetMemo();
}

/**
 * A connection straight in the tables, of an application that holds one token.
 *
 * @param  array<string, mixed>  $grant
 * @param  array<string, mixed>  $application
 * @param  array<string, mixed>|null  $token  null: the application holds none
 */
function connRow(User $by, array $grant = [], array $application = [], int $site = 1, ?array $token = []): string
{
    $admin = DB::connection('pgsql_admin');
    $client = (string) Str::uuid7();
    $admin->table('oauth_clients')->insert([...['id' => $client, 'name' => 'Claude Code', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now()], ...$application]);
    $admin->table('mcp_grants')->insert([...['ulid' => $ulid = (string) Str::ulid(), 'site_id' => $site, 'user_id' => $by->id, 'oauth_client_id' => $client, 'scopes' => '{mcp:read}', 'created_at' => now()], ...$grant]);
    if ($token !== null) {
        $admin->table('oauth_access_tokens')->insert([...['id' => Str::random(80), 'user_id' => $by->id, 'client_id' => $client, 'scopes' => '["mcp:read"]', 'revoked' => $application['revoked'] ?? false, 'expires_at' => now()->addHour()], ...$token]);
    }

    return $ulid;
}

function connDialog(User $as, int $site = 1): Testable
{
    $of = DB::connection('pgsql_admin')->table('sites')->where('id', $site)->first(['ulid', 'name']);

    return Livewire::actingAs($as)->test(ConnectionsDialog::class, ['ulid' => $of->ulid, 'name' => $of->name]);
}

function connPage(User $as): Testable
{
    return Livewire::actingAs($as)->test(Detail::class, ['ulid' => MCP_SITE_A]);
}

/** The scripts the last answer sent to the browser. */
function connScripts(Testable $dialog): string
{
    return (string) json_encode($dialog->effects['xjs'] ?? []);
}

/** @return object{revoked_at: string|null, revoked_by_id: int|null, revoked: bool} a connection as the tables hold it */
function connStored(string $ulid): object
{
    return DB::connection('pgsql_admin')->table('mcp_grants')->join('oauth_clients', 'oauth_clients.id', '=', 'mcp_grants.oauth_client_id')
        ->where('mcp_grants.ulid', $ulid)->sole(['revoked_at', 'revoked_by_id', 'revoked']);
}

function connStopLines(): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.stopped')->count();
}

/** The module's own list and stop, except where the test says otherwise. */
function connFake(?Closure $count = null, ?Closure $list = null, ?Closure $stop = null, ?Closure $isOpen = null): void
{
    $real = app(WebsiteConnections::class);
    app()->instance(WebsiteConnections::class, new class($real, $count, $list, $stop, $isOpen) implements WebsiteConnections
    {
        public function __construct(private WebsiteConnections $real, private ?Closure $count, private ?Closure $list, private ?Closure $stop, private ?Closure $isOpen) {}

        public function openCount(int $siteId): ?int
        {
            return $this->count === null ? $this->real->openCount($siteId) : ($this->count)($this->real, $siteId);
        }

        public function listOf(int $siteId): array
        {
            return $this->list === null ? $this->real->listOf($siteId) : ($this->list)($this->real, $siteId);
        }

        public function stop(int $siteId, string $ulid, int $byUserId): bool
        {
            return $this->stop === null ? $this->real->stop($siteId, $ulid, $byUserId) : ($this->stop)($this->real, $siteId, $ulid, $byUserId);
        }

        public function isOpen(int $siteId, string $ulid): bool
        {
            return $this->isOpen === null ? $this->real->isOpen($siteId, $ulid) : ($this->isOpen)($this->real, $siteId, $ulid);
        }
    });
}

// ── the card ──────────────────────────────────────────────────────────────────────────────────

it('says on the website\'s page how many connections are in use, and counts no other website\'s', function (): void {
    connPage($this->user)->assertSee('Kết nối Claude Code (MCP)')->assertSee('Chưa có kết nối nào đang dùng')->assertSee('Xem và thu hồi')
        ->assertSee('Nhân viên nền tảng cho phép Claude Code đọc nội dung');   // nobody else can

    connRow($this->user);
    connRow($this->user);
    connRow($this->user, ['revoked_at' => now()], ['revoked' => true]);
    connRow($this->user, [], ['revoked' => true]);   // its application ended, the website's own row does not say so
    connRow($this->user, [], [], 2);

    connPage($this->user)->assertSee('2 kết nối đang dùng');
    expect(app(CurrentSite::class)->hasId())->toBeFalse();
});

it('counts only what can still work, and lists the rest with a word for it and a way to stop it', function (?array $token, bool $renewal): void {
    $ulid = connRow($this->user, token: $token);
    if ($renewal) {
        $admin = DB::connection('pgsql_admin');
        $admin->table('oauth_refresh_tokens')->insert(['id' => Str::random(80), 'access_token_id' => $admin->table('oauth_access_tokens')->value('id'), 'revoked' => false, 'expires_at' => now()->addDay()]);
    }

    connPage($this->user)->assertSee($renewal ? '1 kết nối đang dùng' : 'Chưa có kết nối nào đang dùng');
    $dialog = connDialog($this->user)->call('open')->assertSeeHtml('id="ws-mc-stop-'.$ulid.'"');
    $renewal ? $dialog->assertDontSee('Hết hạn truy cập') : $dialog->assertSee('Hết hạn truy cập');
    // a stopped one is only that, whatever its token was
    $dialog->call('ask', $ulid)->call('stop')->assertSee('Vừa thu hồi · không còn quyền')->assertSee('Đã thu hồi')->assertDontSee('Hết hạn truy cập')
        ->call('open')->assertSee('Đã thu hồi')->assertDontSee('Hết hạn truy cập');
    expect(connStored($ulid)->revoked_at)->not->toBeNull();
})->with([
    'allowed, but its code was never traded' => [null, false],
    'its token was ended' => [['revoked' => true], false],
    'its token ran out' => [['expires_at' => '2026-01-01 00:00:00+00'], false],
    'its token ran out and can be renewed' => [['expires_at' => '2026-01-01 00:00:00+00'], true],
]);

it('takes a stopped connection for one that no longer works, though a token of it is still good', function (): void {
    connRow($this->user, ['revoked_at' => now()], ['revoked' => true], token: ['revoked' => false]);
    connRow($this->user, [], ['revoked' => true], token: ['revoked' => false]);

    expect(app(WebsiteConnections::class)->openCount(1))->toBe(0)
        ->and(array_column(app(WebsiteConnections::class)->listOf(1)['rows'], 'works'))->toBe([false, false]);
    connDialog($this->user)->call('open')->assertSee('Đã thu hồi')->assertDontSee('Hết hạn truy cập');
});

it('leaves the card out only while connections are switched off and the website never had one', function (): void {
    config(['mcp.connections.enabled' => false]);
    connRow($this->user, [], [], 2);
    connPage($this->user)->assertOk()->assertDontSee('Kết nối Claude Code (MCP)')->assertDontSeeHtml('open-site-connections');

    connRow($this->user, ['revoked_at' => now()], ['revoked' => true]);
    connPage($this->user)->assertSee('Kết nối Claude Code (MCP)')->assertSee('Chưa có kết nối nào đang dùng');
});

it('opens the page though the connections could not be counted, and says so on the card', function (): void {
    Exceptions::fake();
    $fails = true;
    connFake(count: function (WebsiteConnections $real, int $site) use (&$fails): ?int {
        return $fails ? throw new RuntimeException('no answer') : $real->openCount($site);
    });

    $page = connPage($this->user)->assertOk()->assertSee('Thông tin')
        ->assertSee('Chưa đếm được kết nối. Bấm «Xem và thu hồi» để thử lại.')->assertSee('Xem và thu hồi')
        ->assertSeeHtml('; $wire.$refresh()"');   // the button counts again too
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'no answer');

    $fails = false;
    $page->call('$refresh')->assertDontSee('Chưa đếm được kết nối')->assertSee('Chưa có kết nối nào đang dùng')->assertDontSeeHtml('$wire.$refresh()');
});

it('counts with one read of the connections, and none on another tab', function (): void {
    connRow($this->user);
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if (str_contains($query->sql, 'mcp_grants')) {
            $asked[] = $query->sql;
        }
    });

    $page = connPage($this->user);
    expect($asked)->toHaveCount(1);
    $page->set('tab', 'tinh-nang');
    expect($asked)->toHaveCount(1);
});

// ── the list ──────────────────────────────────────────────────────────────────────────────────

it('reads nothing before it is opened, then lists what is in use before what was stopped', function (): void {
    $lan = User::factory()->create(['name' => 'Phạm Lan']);
    $this->travelTo('2026-12-18 05:00:00');
    $old = connRow($this->user, ['scopes' => '{mcp:read,mcp:import,mcp:redirects}', 'created_at' => '2026-12-02 02:14:00+00', 'last_used_at' => '2026-12-18 03:52:00+00']);
    $new = connRow($lan, ['created_at' => '2026-12-10 08:30:00+00']);
    $stoppedFirst = connRow($this->user, ['created_at' => '2026-12-11 04:02:00+00', 'revoked_at' => '2026-12-12 10:40:00+00', 'revoked_by_id' => $lan->id], ['revoked' => true]);
    $stoppedLast = connRow($this->user, ['created_at' => '2026-11-20 04:02:00+00', 'revoked_at' => '2026-12-14 10:40:00+00'], ['revoked' => true]);
    // ended with the application (a new password): the application's last change says when
    $ended = connRow($this->user, ['created_at' => '2026-11-21 04:02:00+00'], ['revoked' => true, 'updated_at' => '2026-12-13 10:40:00+00']);

    $dialog = connDialog($this->user)->assertSet('list', 'loading')->assertSet('rows', [])->assertSee('Đang tải kết nối…');
    $dialog->call('open')->assertSet('isOpen', true)->assertSet('list', 'ready');

    expect(array_column($dialog->get('rows'), 'ulid'))->toBe([$new, $old, $stoppedLast, $ended, $stoppedFirst]);
    $dialog->assertSeeHtmlInOrder(['Phạm Lan', 'Tạo lúc 10/12/2026 15:30', 'Quyền: Xem nội dung website', 'Chưa dùng lần nào'])
        ->assertSeeHtmlInOrder(['Nguyễn Thu Hà', 'Tạo lúc 02/12/2026 09:14',
            'Quyền: Xem nội dung website · Thêm bài và trang ở dạng bản nháp · Thêm chuyển hướng từ đường dẫn cũ', 'Dùng lần cuối: 18/12/2026 10:52'])
        ->assertSeeHtmlInOrder(['Đã thu hồi', 'Thu hồi lúc 14/12/2026 17:40', 'Thu hồi lúc 13/12/2026 17:40', 'Thu hồi lúc 12/12/2026 17:40 · bởi Phạm Lan (nhân viên nền tảng)'])
        ->assertSeeHtml('id="ws-mc-stop-'.$old.'"')->assertDontSeeHtml('id="ws-mc-stop-'.$stoppedLast.'"')->assertDontSeeHtml('id="ws-mc-stop-'.$ended.'"')
        ->assertDontSee('Hết hạn truy cập')->assertDontSee($this->user->email);
    expect(app(CurrentSite::class)->hasId())->toBeFalse();
});

it('writes the times in the website\'s own time zone', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'timezone'], ['value' => ['tz' => 'Asia/Tokyo']]));
    app(SiteTime::class)->forget();
    connRow($this->user, ['created_at' => '2026-12-02 02:14:00+00']);

    connDialog($this->user)->call('open')->assertSee('Tạo lúc 02/12/2026 11:14');
});

it('takes an application\'s own name for text, and names what has no name in words', function (): void {
    connRow($this->user, [], ['name' => '<script>alert(1)</script> :who']);
    connRow($this->user, [], ['name' => str_repeat('M', 200)]);
    $unnamed = connRow($this->user, [], ['name' => "\u{200B} "]);
    $blank = User::factory()->create(['name' => ' ', 'email' => 'lan@example.test']);
    connRow($blank);
    $dialog = connDialog($this->user)->call('open')
        ->assertDontSeeHtml('<script>alert(1)')->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt; :who')
        ->assertSee(str_repeat('M', 79).'…')->assertDontSee(str_repeat('M', 80))
        ->assertSee('Ứng dụng không có tên')->assertSee('l•••@example.test')->assertDontSee('lan@example.test');

    // the question puts the names in as text too, and reads nothing in them as its own places
    $hostile = collect($dialog->get('rows'))->firstWhere(fn (array $row): bool => str_contains($row['app'], 'script'));
    $dialog->call('ask', $hostile['ulid'])->assertDontSeeHtml('<script>alert(1)')->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt; :who</bdi>');
    $dialog->call('ask', $unnamed)->assertSee('Ứng dụng không có tên');
});

it('says in words that the account behind a connection is gone', function (): void {
    connFake(list: fn (WebsiteConnections $real, int $site): array => ['rows' => [
        [...$real->listOf($site)['rows'][0], 'by' => null],
    ], 'total' => 1]);
    connRow($this->user);

    connDialog($this->user)->call('open')->assertSee('Người tạo: người không còn tài khoản');
});

it('lists fifty at most, those not stopped first, and says how many there are', function (): void {
    foreach (range(1, 30) as $minutes) {
        connRow($this->user, ['created_at' => now()->subMinutes($minutes)]);
        connRow($this->user, ['created_at' => now()->subHour(), 'revoked_at' => now()->subMinutes($minutes)], ['revoked' => true]);
    }
    $dialog = connDialog($this->user)->call('open')->assertSee('Đang hiện 50 kết nối trong 60');

    expect(array_column($dialog->get('rows'), 'open'))->toBe([...array_fill(0, 30, true), ...array_fill(0, 20, false)]);
    DB::connection('pgsql_admin')->table('mcp_grants')->whereNotIn('ulid', array_column($dialog->get('rows'), 'ulid'))->delete();
    $dialog->call('open')->assertDontSee('Đang hiện 50');
});

it('reads the list in as many queries with thirty connections as with one', function (): void {
    $queries = function (): int {
        app(SiteTime::class)->forget();
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(WebsiteConnections::class)->listOf(1);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    connRow($this->user, ['revoked_at' => now(), 'revoked_by_id' => $this->user->id], ['revoked' => true]);
    $one = $queries();
    foreach (range(1, 29) as $i) {
        $by = User::factory()->create();
        connRow($by, $i % 2 === 0 ? [] : ['revoked_at' => now(), 'revoked_by_id' => mcpStaff()->id], ['revoked' => $i % 2 !== 0]);
    }

    expect($queries())->toBe($one);
});

it('says so when there is none, and when the list cannot be read, and reads it on another try', function (): void {
    Exceptions::fake();
    $fails = true;
    connFake(list: function (WebsiteConnections $real, int $site) use (&$fails): array {
        return $fails ? throw new RuntimeException('no answer') : $real->listOf($site);
    });

    $dialog = connDialog($this->user)->call('open')->assertSet('list', 'failed')
        ->assertSee('Chưa tải được danh sách kết nối. Kết nối hiện có vẫn chạy bình thường.')->assertSee('Thử lại')->assertDontSee('Chưa có kết nối nào.');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'no answer');

    expect(connScripts($dialog))->not->toContain('ws-mc-close');

    $fails = false;
    $dialog->call('open')->assertSet('list', 'ready')->assertSee('Chưa có kết nối nào.')->assertSee('Khi nhân viên nền tảng bấm «Cho phép»')->assertDontSee('Chưa tải được');
    expect(connScripts($dialog))->toContain('ws-mc-close');   // «Thử lại», which held the focus, is gone
});

// ── who may ───────────────────────────────────────────────────────────────────────────────────

it('shows the list to staff who may only look, says why they stop nothing, and refuses a direct call', function (string $method): void {
    $ulid = connRow($this->user);
    $viewer = mcpStaff('support');
    app(PlatformAccess::class)->forgetMemo();

    $dialog = connDialog($viewer)->call('open')->assertSee('Nguyễn Thu Hà')
        ->assertSee('chỉ xem — việc này do Quản trị nền tảng làm. Bạn vẫn xem được danh sách kết nối.')
        ->assertSeeHtml('aria-describedby="ws-mc-lock"')->assertDontSeeHtml('id="ws-mc-stop-'.$ulid.'"');
    $dialog->call($method, ...($method === 'ask' ? [$ulid] : []))->assertForbidden();

    expect(connStored($ulid)->revoked_at)->toBeNull()->and(connStored($ulid)->revoked)->toBeFalse()->and(connStopLines())->toBe(0);
})->with(['ask', 'stop']);

it('stops nothing once the right was taken away while the question stood', function (): void {
    $ulid = connRow($this->user);
    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid)->assertSet('asking', $ulid);
    mcpStaffRole($this->user, 'support');
    app(PlatformAccess::class)->forgetMemo();
    $this->actingAs($this->user->fresh());

    $dialog->call('stop')->assertForbidden();
    expect(connStored($ulid)->revoked_at)->toBeNull()->and(connStopLines())->toBe(0);
});

it('reads no list on an open page for somebody who may no longer see websites', function (): void {
    connRow($this->user);
    $dialog = connDialog($this->user);
    mcpStaffRole($this->user, null);
    app(PlatformAccess::class)->forgetMemo();
    $this->actingAs($this->user->fresh());

    $dialog->call('open')->assertForbidden();
});

it('answers nobody who may not see websites, and nobody on a website\'s own address', function (): void {
    Livewire::actingAs(User::factory()->create())->test(ConnectionsDialog::class, ['ulid' => MCP_SITE_A, 'name' => 'A'])->assertForbidden();

    app()->instance('request', Request::create('http://a.test/admin'));
    Livewire::actingAs($this->user)->test(ConnectionsDialog::class, ['ulid' => MCP_SITE_A, 'name' => 'A'])->assertNotFound();
});

it('asks and stops nothing for a support session, even of somebody who may change websites', function (string $method): void {
    $ulid = connRow($this->user);
    $this->actingAs($this->user);
    $request = Request::create(mcpUrl('/sites'));
    $request->setLaravelSession(app('session.store'));
    app()->instance('request', $request);
    $dialog = app(ConnectionsDialog::class);
    $dialog->boot();
    $dialog->mount(MCP_SITE_A, 'A');
    $dialog->open();
    $dialog->ask($ulid);                                                         // answered without a support session
    $request->session()->put('support_session', ['member_id' => $this->user->id, 'staff_id' => 99, 'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp()]);

    expect(fn () => $dialog->{$method}(...($method === 'ask' ? [$ulid] : [])))->toThrow(HttpException::class);
    expect(connStored($ulid)->revoked_at)->toBeNull()->and(connStopLines())->toBe(0);
})->with(['ask', 'stop']);

it('takes neither the website nor a row nor the question from the browser', function (string $property, mixed $value): void {
    expect(fn () => connDialog($this->user)->call('open')->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'the website' => ['siteUlid', MCP_SITE_B],
    'the rows' => ['rows', []],
    'the question' => ['asking', MCP_SITE_B],
]);

// ── stopping one ──────────────────────────────────────────────────────────────────────────────

it('stops a connection after the question: it, its application and its tokens, with one line that says who', function (): void {
    $client = mcpRegistered();
    $token = mcpToken($this->user, $client);
    mcpCall($token)->assertOk();
    $ulid = mcpGrant($client)->ulid;
    $kept = connRow($this->user);
    connOnConsole();
    app()->setLocale('vi');

    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid)
        ->assertSee('Thu hồi kết nối?')->assertSeeHtml('<bdi>Claude Code</bdi></b> do Nguyễn Thu Hà tạo?')
        ->assertSee('Claude Code đang dùng kết nối này sẽ mất quyền ngay.')->assertSee('Hủy');
    expect(connStored($ulid)->revoked_at)->toBeNull()->and(connScripts($dialog))->toContain('ws-mc-back');

    $dialog->call('stop')->assertSet('asking', '')->assertSet('isOpen', true)
        ->assertDispatched(ConnectionsDialog::CHANGED)
        ->assertDispatched('bs-toast', text: 'Đã thu hồi kết nối của Nguyễn Thu Hà. Claude Code đang dùng kết nối này đã mất quyền.')
        ->assertSee('Vừa thu hồi · không còn quyền')->assertSee('Kết nối Claude Code (MCP)')
        ->assertDontSeeHtml('id="ws-mc-stop-'.$ulid.'"')->assertSeeHtml('id="ws-mc-stop-'.$kept.'"');
    expect(connScripts($dialog))->toContain('ws-mc-'.$ulid);
    // the second press of a double click
    $dialog->call('stop')->assertHasNoErrors();

    $stored = connStored($ulid);
    expect($stored->revoked_at)->not->toBeNull()->and($stored->revoked_by_id)->toBe($this->user->id)->and($stored->revoked)->toBeTrue()
        ->and(DB::table('oauth_access_tokens')->where('client_id', $client)->where('revoked', false)->count())->toBe(0)
        ->and(connStored($kept)->revoked_at)->toBeNull();
    $line = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.stopped')->sole();
    expect($line->site_id)->toBe(1)->and($line->actor_id)->toBe($this->user->id)
        ->and(json_decode($line->meta, true))->toEqual(['connection' => $ulid, 'reason' => 'console', 'by_platform' => true]);

    connPage($this->user)->assertSee('1 kết nối đang dùng');
    app(PlatformAccess::class)->forgetMemo();
    mcpCall($token)->assertUnauthorized();
});

it('has the page count again once one was stopped', function (): void {
    $ulid = connRow($this->user);
    $page = connPage($this->user)->assertSee('1 kết nối đang dùng');
    app(WebsiteConnections::class)->stop(1, $ulid, $this->user->id);

    $page->dispatch(ConnectionsDialog::CHANGED)->assertSee('Chưa có kết nối nào đang dùng');
});

it('stops one while connections are switched off', function (): void {
    $ulid = connRow($this->user);
    config(['mcp.connections.enabled' => false]);
    connPage($this->user)->assertSee('1 kết nối đang dùng');

    connDialog($this->user)->call('open')->call('ask', $ulid)->call('stop')->assertSee('Vừa thu hồi · không còn quyền');
    expect(connStored($ulid)->revoked_at)->not->toBeNull();
});

it('goes back from the question without changing anything', function (): void {
    $ulid = connRow($this->user);

    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid)->call('back')->assertSet('asking', '')->assertSeeHtml('id="ws-mc-stop-'.$ulid.'"');
    expect(connScripts($dialog))->toContain('ws-mc-stop-'.$ulid);
    expect(connStored($ulid)->revoked_at)->toBeNull();
});

it('starts from its loading face again after it was closed on the question', function (): void {
    $ulid = connRow($this->user);

    connDialog($this->user)->call('open')->call('ask', $ulid)->call('dismissed')
        ->assertSet('asking', '')->assertSet('rows', [])->assertSet('list', 'loading')->assertSet('isOpen', false)->assertDontSee('Thu hồi kết nối?')
        ->call('open')->assertSee('Nguyễn Thu Hà');
});

it('changes nothing, and says so, for a connection of another website, an unknown one and one stopped before', function (string $case): void {
    $mine = connRow($this->user);
    $ulid = match ($case) {
        'another website\'s' => connRow($this->user, [], [], 2),
        'unknown' => (string) Str::ulid(),
        'stopped' => connRow($this->user, ['revoked_at' => now()->subDay()], ['revoked' => true]),
        'ended with its application' => connRow($this->user, [], ['revoked' => true]),
    };
    $before = $case === 'unknown' ? null : connStored($ulid);

    connDialog($this->user)->call('open')->call('ask', $ulid)->assertSet('asking', '')
        ->assertDispatched('bs-toast', text: 'Kết nối này đã được thu hồi trước đó hoặc không còn ở website này. Không có gì thay đổi.');
    expect(app(WebsiteConnections::class)->stop(1, $ulid, $this->user->id))->toBeFalse()
        ->and($case === 'unknown' ? null : connStored($ulid))->toEqual($before)
        ->and(connStored($mine)->revoked_at)->toBeNull()
        ->and(connStopLines())->toBe(0);
})->with(['another website\'s', 'unknown', 'stopped', 'ended with its application']);

it('says so and shows who did when somebody else stopped it while the question stood', function (): void {
    $lan = User::factory()->create(['name' => 'Phạm Lan']);
    $ulid = connRow($this->user);
    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid);
    app(WebsiteConnections::class)->stop(1, $ulid, $lan->id);

    $dialog->call('stop')->assertSet('asking', '')->assertDispatched(ConnectionsDialog::CHANGED)
        ->assertDispatched('bs-toast', text: 'Kết nối này đã được thu hồi trước đó hoặc không còn ở website này. Không có gì thay đổi.')
        ->assertSee('bởi Phạm Lan (nhân viên nền tảng)')->assertDontSee('Vừa thu hồi');
    expect(connStored($ulid)->revoked_by_id)->toBe($lan->id)->and(connStopLines())->toBe(1);
});

it('leaves a connection its rights when it, or its line in the log, could not be written, and stops it on another try', function (string $write): void {
    Exceptions::fake();
    $ulid = connRow($this->user);
    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid);
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails, $write): void {
        if ($fails && str_starts_with($query->sql, $write)) {
            throw new RuntimeException('no answer');
        }
    });

    $dialog->call('stop')->assertSet('asking', $ulid)->assertSet('failed', true)
        ->assertSee('Chưa thu hồi được. Kết nối vẫn còn quyền.')->assertSee('Thu hồi lại')->assertNotDispatched(ConnectionsDialog::CHANGED);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'no answer');
    expect(connScripts($dialog))->toContain('ws-mc-ok')->and($dialog->html())->toContain('id="ws-mc-ok"');   // the keyboard stays on the button to press again
    expect(connStored($ulid)->revoked_at)->toBeNull()->and(connStored($ulid)->revoked)->toBeFalse()->and(connStopLines())->toBe(0);

    $fails = false;
    $dialog->call('stop')->assertSet('failed', false)->assertSee('Vừa thu hồi · không còn quyền');
    expect(connStored($ulid)->revoked_at)->not->toBeNull()->and(connStopLines())->toBe(1);
})->with(['the connection' => ['update "mcp_grants"'], 'its line in the log' => ['insert into "audit_logs"']]);

it('never says a connection kept its rights when only what follows the stop failed', function (): void {
    Exceptions::fake();
    connFake(stop: function (WebsiteConnections $real, int $site, string $ulid, int $by): bool {
        $real->stop($site, $ulid, $by);

        throw new RuntimeException('after the commit');
    });
    $ulid = connRow($this->user);

    connDialog($this->user)->call('open')->call('ask', $ulid)->call('stop')
        ->assertSet('failed', false)->assertSet('asking', '')->assertDispatched(ConnectionsDialog::CHANGED)
        ->assertDispatched('bs-toast', text: 'Kết nối này đã được thu hồi và không còn quyền.')
        ->assertDontSee('Kết nối vẫn còn quyền')->assertSee('Thu hồi lúc');
});

it('says a connection kept its rights after a failed stop, though newer ones pushed it off the list', function (): void {
    Exceptions::fake();
    $ulid = connRow($this->user, ['created_at' => now()->subHour()]);
    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid);
    foreach (range(1, WebsiteConnections::LISTED) as $i) {
        connRow($this->user);
    }
    connFake(stop: fn (): bool => throw new RuntimeException('no answer'));

    $dialog->call('stop')->assertSet('failed', true)->assertSet('asking', $ulid)->assertSee('Kết nối vẫn còn quyền');
});

it('lets nothing go on after a read in the wrong website\'s name', function (string $what): void {
    $wrong = fn () => throw new TenantContextMismatch('2', 1);
    $ulid = connRow($this->user);
    $dialog = connDialog($this->user)->call('open')->call('ask', $ulid);
    $what === 'the look after a failed stop'
        ? connFake(stop: fn (): bool => throw new RuntimeException('no answer'), isOpen: $wrong)
        : connFake(count: $wrong, list: $wrong, stop: $wrong);

    expect(fn () => $what === 'the card' ? connPage($this->user) : $dialog->call($what === 'open' ? 'open' : 'stop'))->toThrow('Tenant isolation assertion failed');   // by its words: a page being drawn wraps it
})->with(['the card', 'open', 'stop', 'the look after a failed stop']);

it('does not close while it stops one, and tells the server when it was closed', function (): void {
    $html = connDialog($this->user)->call('open')->html();

    expect($html)->toMatch('/wire:loading\.attr="aria-busy"\s+wire:target="stop"/')->toContain('dismissed');
});

it('stops nothing twice: an application that a new password ended is left as it is, by the command\'s own action too', function (): void {
    $client = mcpRegistered();
    mcpToken($this->user, $client);
    event(new PasswordChanged($this->user));
    $grant = mcpGrant($client);

    expect(app(Tenancy::class)->enter(1, fn (): bool => app(StopConnection::class)->handle($grant->id, null, StopReason::Command)))->toBeFalse()
        ->and(mcpGrant($client)->revoked_at)->toBeNull()->and(connStopLines())->toBe(0);
});

// ── the log ───────────────────────────────────────────────────────────────────────────────────

it('says in the platform\'s log how a connection was stopped, in words and never as a code', function (string $locale): void {
    app()->setLocale($locale);
    $details = fn (string $reason): array => (new AuditEntryView([], 'Bảo Sơn'))
        ->details((new AuditLog)->forceFill(['action' => 'mcp.connection.stopped', 'meta' => ['connection' => MCP_SITE_A, 'reason' => $reason]]));

    foreach (StopReason::cases() as $reason) {
        expect($details($reason->value))->toBe([['label' => __('admin.audit.meta.reason'), 'value' => __('admin.audit.meta.connection_stopped_'.$reason->value)]]);
    }
    expect($details('something-else'))->toBe([]);
    // what a person wrote is shown as they wrote it, whatever the word
    expect((new AuditEntryView([], 'Bảo Sơn'))->details((new AuditLog)->forceFill(['action' => 'support.session.issued', 'meta' => ['reason' => 'console']])))
        ->toBe([['label' => __('admin.audit.meta.reason'), 'value' => 'console']]);
})->with(['vi', 'en', 'ja', 'zh']);

it('says it in each language, with every value filled in', function (string $locale): void {
    app()->setLocale($locale);
    $ulid = connRow($this->user, ['last_used_at' => now()]);
    connRow($this->user, ['revoked_at' => now(), 'revoked_by_id' => $this->user->id], ['revoked' => true]);
    connRow($this->user, token: null);
    $faces = [connPage($this->user)->html(), ($dialog = connDialog($this->user)->call('open'))->html(), $dialog->call('ask', $ulid)->html(), $dialog->call('stop')->html()];

    foreach ($faces as $html) {
        $said = strip_tags((string) preg_replace('/wire:snapshot="[^"]*"/', '', $html));
        expect($said)->not->toContain('psites.mc_')->not->toMatch('/(?<![\w:]):(?:who|app|at|name|scopes|count|shown|n)\b/');
    }
})->with(['vi', 'en', 'ja', 'zh']);
