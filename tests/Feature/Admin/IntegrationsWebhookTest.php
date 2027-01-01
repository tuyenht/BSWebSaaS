<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TestEvent;
use App\Modules\Storefront\Tracking\Webhook\HostResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * «Gửi khách liên hệ sang phần mềm khác» on «Tích hợp & Theo dõi»: the address is typed into the row,
 * checked when the field is left and on save, stored encrypted with a signing key the server makes,
 * and never shown again — not in the page, its snapshot, the audit or the logs. «Gửi sự kiện thử»
 * sends one sample lead marked as a test to the member's own address, under the sending guard.
 */

const IWH_URL = 'https://hooks.zapier.com/hooks/catch/987654/zx81yq/';
const IWH_URL_2 = 'https://hook.eu1.make.com/abcdefghijklmnop';
const IWH_IP = '54.86.120.10';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Http::preventStrayRequests();
    iwhResolve([IWH_IP]);
});

/** Whether nobody holds the lock $key, leaving it free afterwards. */
function iwhFree(string $key): bool
{
    $lock = Cache::lock($key, 1);

    return $lock->get() && $lock->release();
}

function iwhResolve(array $answers): void
{
    app()->instance(HostResolver::class, new class($answers) implements HostResolver
    {
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers;
        }
    });
}

function iwhAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** Opens the screen as a settings admin of site 1, runs $steps on it, and returns what $steps returns. */
function iwhPage(Closure $steps, ?User $admin = null): mixed
{
    $admin ??= iwhAdmin();

    return app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(IntegrationsSettings::class)));
}

/** The stored webhook of site 1, decrypted: [row, {url, key}|null]. */
function iwhStored(): array
{
    return app(Tenancy::class)->enter(1, function (): array {
        $row = SiteIntegration::query()->where('provider', 'webhook')->first();

        return [$row, $row?->secret_enc === null ? null : json_decode(app(SecretBox::class)->decrypt($row->secret_enc), true)];
    });
}

function iwhServer(bool $switch = true, bool $plan = true): void
{
    app(Tenancy::class)->enter(1, function () use ($switch, $plan): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => $switch, 'consent_off_at' => null]]);
        SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.server_side'], ['value' => $plan]);
    });
}

/** Saves $url as site 1's switched-on webhook through the screen. */
function iwhSave(string $url = IWH_URL): void
{
    iwhPage(fn (Testable $page) => $page->call('toggle', 'webhook')->set('ids.webhook', $url)->call('save')->assertHasNoErrors());
}

/** @return list<string> every log line written while $run runs, with its context */
function iwhLogs(Closure $run): array
{
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message.json_encode($log->context, JSON_UNESCAPED_SLASHES);
    });
    $run();

    return $logged;
}

// ── Storing ──────────────────────────────────────────────────────────────────────────────────────

it('stores the address encrypted with a signing key the server makes, never as an id', function (): void {
    iwhSave();

    [$row, $stored] = iwhStored();
    expect($row->enabled)->toBeTrue()
        ->and($row->public_id)->toBeNull()
        ->and($row->secret_enc)->not->toContain('hooks.zapier.com')->not->toContain('zx81yq')
        ->and($stored['url'])->toBe(IWH_URL)
        ->and($stored['key'])->toMatch('/\A[0-9a-f]{64}\z/')
        // the table wants four characters beside the ciphertext: the host's, never the key's
        ->and($row->secret_last4)->toBe('.com')
        ->and(strlen($row->secret_enc))->toBeLessThan(8000);

    // a 2048-byte address fits the column too
    $long = 'https://hooks.zapier.com/'.str_repeat('a', 2048 - strlen('https://hooks.zapier.com/'));
    iwhPage(fn (Testable $page) => $page->call('replaceSecret', 'webhook')->set('ids.webhook', $long)->call('save')->assertHasNoErrors());
    expect(iwhStored()[1]['url'])->toBe($long);
});

it('makes a new signing key with a new address, and keeps both when the field is left empty', function (): void {
    iwhSave();
    $first = iwhStored()[1]['key'];

    // a new address: a new key, so the former receiver cannot sign for the new one
    iwhPage(fn (Testable $page) => $page->call('replaceSecret', 'webhook')->set('ids.webhook', IWH_URL_2)->call('save')->assertHasNoErrors());
    $key = iwhStored()[1]['key'];
    expect(iwhStored()[1]['url'])->toBe(IWH_URL_2)
        ->and($key)->toMatch('/\A[0-9a-f]{64}\z/')->not->toBe($first)
        ->and(iwhStored()[0]->secret_last4)->toBe('.com');

    // the field left empty, or the same address saved again: the key stays
    iwhPage(fn (Testable $page) => $page->call('replaceSecret', 'webhook')->call('save')->assertHasNoErrors());
    expect(iwhStored()[1])->toBe(['url' => IWH_URL_2, 'key' => $key]);
    iwhPage(fn (Testable $page) => $page->call('replaceSecret', 'webhook')->set('ids.webhook', IWH_URL_2)->call('save')->assertHasNoErrors());
    expect(iwhStored()[1])->toBe(['url' => IWH_URL_2, 'key' => $key]);

    // switched off and on again: the address and its key stay
    iwhPage(fn (Testable $page) => $page->call('toggle', 'webhook')->call('save')->assertHasNoErrors());
    expect(iwhStored()[0]->enabled)->toBeFalse()->and(iwhStored()[1])->toBe(['url' => IWH_URL_2, 'key' => $key]);
    iwhPage(fn (Testable $page) => $page->call('toggle', 'webhook')->call('save')->assertHasNoErrors());
    expect(iwhStored()[0]->enabled)->toBeTrue();
});

it('gives each website its own key', function (): void {
    iwhSave();
    $other = iwhAdmin(2);
    app(Tenancy::class)->enter(2, function () use ($other): void {
        Livewire::actingAs($other)->test(IntegrationsSettings::class)->call('toggle', 'webhook')->set('ids.webhook', IWH_URL)->call('save')->assertHasNoErrors();
    });
    $keyB = app(Tenancy::class)->enter(2, fn () => json_decode(app(SecretBox::class)->decrypt(SiteIntegration::query()->where('provider', 'webhook')->value('secret_enc')), true)['key']);

    expect($keyB)->not->toBe(iwhStored()[1]['key']);
});

it('never shows a saved address again: not in the page, its snapshot, the audit or the logs', function (): void {
    $logs = iwhLogs(fn () => iwhSave());
    $key = iwhStored()[1]['key'];

    [$html, $data, $snapshot] = iwhPage(fn (Testable $page) => [$page->html(), json_encode($page->getData(), JSON_UNESCAPED_SLASHES), json_encode($page->snapshot, JSON_UNESCAPED_SLASHES)]);
    $audits = app(Tenancy::class)->enter(1, fn () => json_encode(AuditLog::query()->pluck('meta')->all(), JSON_UNESCAPED_SLASHES));
    foreach ([$html, $data, $snapshot, $audits, implode("\n", $logs)] as $seen) {
        expect($seen)->not->toContain('hooks.zapier.com')->not->toContain('zx81yq')->not->toContain($key);
    }
    expect($html)->toContain('Đã lưu')->toContain('Không xem lại được.')->toContain('Thay')
        ->and($audits)->toContain('"webhook":{"enabled":true,"address_set":true}');

    // the page right after the save is cleared too
    iwhPage(function (Testable $page) use ($key): void {
        $page->call('replaceSecret', 'webhook')->set('ids.webhook', IWH_URL_2)->call('save')->assertHasNoErrors()->assertSet('ids.webhook', '');
        expect(json_encode($page->snapshot, JSON_UNESCAPED_SLASHES))->not->toContain('make.com')->not->toContain($key);
    });
});

// ── Checking ─────────────────────────────────────────────────────────────────────────────────────

it('refuses an address that may not be saved, in plain words, and stores nothing', function (string $url, string $message): void {
    // the messages hold a «:», which assertHasErrors would read as a rule name, so the bag is read directly
    iwhPage(function (Testable $page) use ($url, $message): void {
        $page->call('toggle', 'webhook')->set('ids.webhook', $url);
        expect($page->errors()->get('ids.webhook'))->toBe([$message]);
        $page->call('save');
        expect($page->errors()->get('ids.webhook'))->toBe([$message]);
        $page->assertSet('toast', 'Chưa lưu được: ô Gửi khách liên hệ sang phần mềm khác chưa đúng định dạng. Sửa ô báo đỏ rồi lưu lại — chữ bạn đã nhập vẫn còn.');
    });

    expect(iwhStored()[0])->toBeNull();
})->with([
    'http' => ['http://hooks.zapier.com/x', 'Chưa đúng định dạng — địa chỉ nhận dữ liệu có dạng: https://hooks.zapier.com/…'],
    'a script link' => ['javascript:alert(1)', 'Chưa đúng định dạng — địa chỉ nhận dữ liệu có dạng: https://hooks.zapier.com/…'],
    'a user and password' => ['https://u:p@hooks.zapier.com/x', 'Địa chỉ không được chứa tên đăng nhập hay mật khẩu (dạng tên:mật-khẩu@). Hãy dán đúng địa chỉ Zapier, Make hoặc phần mềm của bạn cấp.'],
    'too long' => ['https://hooks.zapier.com/'.str_repeat('a', 2048), 'Địa chỉ dài quá 2048 ký tự. Hãy kiểm tra lại rồi dán đúng địa chỉ được cấp.'],
    'an IP address' => ['https://169.254.169.254/latest', 'Địa chỉ phải là một tên miền (ví dụ hooks.zapier.com), không dùng địa chỉ IP dạng số.'],
    'a private name' => ['https://crm.internal/in', 'Địa chỉ này chỉ dùng được trong mạng nội bộ nên máy chủ không gửi tới được. Hãy dùng địa chỉ công khai trên Internet do Zapier, Make hoặc phần mềm của bạn cấp.'],
    'localhost' => ['https://localhost/in', 'Địa chỉ này chỉ dùng được trong mạng nội bộ nên máy chủ không gửi tới được. Hãy dùng địa chỉ công khai trên Internet do Zapier, Make hoặc phần mềm của bạn cấp.'],
    'another port' => ['https://hooks.zapier.com:8443/hooks/catch/1/', 'Địa chỉ không được kèm số cổng khác (như :8443 sau tên miền): máy chủ chỉ gửi tới cổng https thông thường (443). Hãy bỏ phần «:số» hoặc dán đúng địa chỉ Zapier, Make hoặc phần mềm của bạn cấp.'],
    'a dot at the end of the host' => ['https://hooks.zapier.com./hooks/catch/1/', 'Tên miền trong địa chỉ có dấu chấm thừa ở cuối (ví dụ hooks.zapier.com./). Hãy xoá dấu chấm đó rồi lưu lại.'],
]);

it('takes https’s own port written out', function (): void {
    iwhSave('https://hooks.zapier.com:443/hooks/catch/1/');

    expect(iwhStored()[1]['url'])->toBe('https://hooks.zapier.com:443/hooks/catch/1/');
});

it('needs an address before the webhook can be switched on', function (): void {
    iwhPage(fn (Testable $page) => expect($page->call('toggle', 'webhook')->call('save')->errors()->get('ids.webhook'))
        ->toBe(['Đang bật nhưng chưa nhập — nhập địa chỉ nhận dữ liệu hoặc tắt công cụ này.']));

    expect(iwhStored()[0])->toBeNull();
});

it('takes the address out of a pasted sentence, as the board does', function (): void {
    iwhPage(fn (Testable $page) => $page->call('toggle', 'webhook')->set('ids.webhook', 'Địa chỉ của bạn: '.IWH_URL.' (dùng cho Zap)')
        ->assertSet('ids.webhook', IWH_URL)->assertHasNoErrors());
});

it('saves the webhook only for a settings manager, and only through its own door', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'plain-member', ['entries.view']));

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member->fresh())->test(IntegrationsSettings::class)->assertForbidden();
        test()->actingAs($member->fresh());
        expect(fn () => app(SiteIntegrations::class)->saveWebhook(true, IWH_URL))->toThrow(HttpException::class);
    });
    $admin = iwhAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        expect(fn () => app(SiteIntegrations::class)->save('webhook', true, IWH_URL))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(SiteIntegrations::class)->saveWebhook(true, 'https://10.0.0.1/x'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(SiteIntegrations::class)->saveWebhook(true))->toThrow(InvalidArgumentException::class);
    });
    expect(iwhStored()[0])->toBeNull();
});

it('draws the row after the server row in «Nâng cao», with the board’s words', function (): void {
    $admin = iwhAdmin();

    $this->actingAs($admin)->get('http://a.test/admin/settings/integrations')->assertOk()
        ->assertSeeInOrder(['Google Tag Manager (client)', 'Đo lường nâng cao (máy chủ)', 'Gửi khách liên hệ sang phần mềm khác', 'Công cụ quốc tế'])
        ->assertSee('Trình quản lý thẻ, đo lường từ máy chủ, gửi khách liên hệ sang phần mềm khác.')
        ->assertSee('Gửi lead tới CRM / Zapier / Make.')
        ->assertSee('địa chỉ nhận dữ liệu tự động: mỗi khi có khách liên hệ, máy chủ gửi thông tin sang phần mềm khác (Zapier, Make, CRM).');
});

// ── «Gửi sự kiện thử» ────────────────────────────────────────────────────────────────────────────

it('sends one sample lead marked as a test to the saved address, signed and pinned', function (): void {
    iwhSave();
    iwhServer();
    $key = iwhStored()[1]['key'];
    $options = null;
    Http::fake(function (HttpRequest $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(['status' => 'success']);
    });

    [$toast, $tone] = iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->get('toast'), $page->get('toastTone')]);

    expect($toast)->toBe('Đã gửi một khách liên hệ mẫu (đánh dấu là gửi thử) tới địa chỉ nhận dữ liệu, và địa chỉ đó đã nhận. Hãy mở Zapier, Make hoặc phần mềm của bạn để xem.')
        ->and($tone)->toBe('success')
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.zapier.com:443:'.IWH_IP])
        ->and($options['allow_redirects'])->toBeFalse();
    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request) use ($key): bool {
        $body = json_decode($request->body(), true);
        preg_match('/\At=(\d+),v1=([0-9a-f]{64})\z/', $request->header('X-Signature')[0], $sig);

        return $request->url() === IWH_URL && $body['test'] === true && $body['event'] === 'lead.created'
            && hash_equals(hash_hmac('sha256', $sig[1].'.'.$request->body(), $key), $sig[2]);
    });
});

it('says plainly what the test found', function (Closure $setup, string $toast, string $tone): void {
    iwhSave();
    iwhServer();
    $setup();

    expect(iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->get('toast'), $page->get('toastTone')]))->toBe([$toast, $tone]);
})->with([
    'refused' => [fn () => Http::fake(['*' => Http::response('', 410)]), 'Địa chỉ nhận dữ liệu đã từ chối khách liên hệ mẫu (mã trả lời 410). Hãy kiểm tra địa chỉ đã lưu còn đúng và đang bật bên Zapier, Make hoặc phần mềm của bạn.', 'error'],
    'down' => [fn () => Http::fake(['*' => Http::response('', 502)]), 'Chưa gửi được tới địa chỉ nhận dữ liệu (không trả lời kịp hoặc đang lỗi). Hãy thử lại sau ít phút.', 'error'],
    'timed out' => [fn () => Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28')]), 'Chưa gửi được tới địa chỉ nhận dữ liệu (không trả lời kịp hoặc đang lỗi). Hãy thử lại sau ít phút.', 'error'],
    'a private address' => [fn () => iwhResolve(['10.1.2.3']), 'Không gửi: địa chỉ đã lưu trỏ vào một mạng nội bộ hoặc địa chỉ dành riêng. Hãy thay bằng địa chỉ công khai do Zapier, Make hoặc phần mềm của bạn cấp.', 'error'],
    'the metadata address' => [fn () => iwhResolve(['169.254.169.254']), 'Không gửi: địa chỉ đã lưu trỏ vào một mạng nội bộ hoặc địa chỉ dành riêng. Hãy thay bằng địa chỉ công khai do Zapier, Make hoặc phần mềm của bạn cấp.', 'error'],
    'the server switch off' => [fn () => iwhServer(switch: false), 'Chưa gửi thử: công cụ này gửi từ máy chủ, nên cần bật “Thu thập phía máy chủ” và gói của website có tính năng này. Hãy bật, bấm Lưu rồi gửi thử lại.', 'error'],
    'the plan without it' => [fn () => iwhServer(plan: false), 'Chưa gửi thử: công cụ này gửi từ máy chủ, nên cần bật “Thu thập phía máy chủ” và gói của website có tính năng này. Hãy bật, bấm Lưu rồi gửi thử lại.', 'error'],
    'switched off' => [fn () => app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->where('provider', 'webhook')->update(['enabled' => false])), 'Chưa có địa chỉ nhận dữ liệu được bật và lưu. Hãy bật, dán địa chỉ, bấm Lưu rồi gửi thử lại.', 'error'],
]);

it('allows five webhook tests a minute per website, whoever presses, and leaves the other tools to each member', function (): void {
    iwhSave();
    iwhServer();
    Http::fake(['*' => Http::response('', 200)]);
    $other = iwhAdmin();

    $first = iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->call('sendTest', 'webhook')->call('sendTest', 'webhook')
        ->call('sendTest', 'webhook')->call('sendTest', 'webhook')->get('toast'));
    [$toast, $tone] = iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->get('toast'), $page->get('toastTone')], $other);

    expect($first)->toBe('Đã gửi một khách liên hệ mẫu (đánh dấu là gửi thử) tới địa chỉ nhận dữ liệu, và địa chỉ đó đã nhận. Hãy mở Zapier, Make hoặc phần mềm của bạn để xem.')
        ->and($toast)->toMatch('/^Bạn vừa gửi thử nhiều lần\. Hãy đợi \d+ giây rồi thử lại\.$/')
        ->and($tone)->toBe('error');
    Http::assertSentCount(5);

    // the same member still has their own minute for another tool
    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'tiktok')->get('toast'), $other))
        ->toBe('TikTok Pixel chưa được bật và lưu với mã hợp lệ. Hãy bật, nhập mã, bấm Lưu rồi gửi thử lại.');
});

it('lets at most two webhook tests wait on a receiver at once across the platform, and frees its slot after a test', function (): void {
    iwhSave();
    iwhServer();
    Http::fake(['*' => Http::response('', 200)]);
    $held = [Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'0', 30), Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'1', 30)];
    expect($held[0]->get())->toBeTrue()->and($held[1]->get())->toBeTrue();

    // both slots taken (tests of other websites): nothing is sent, try again later
    expect(iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->get('toast'), $page->get('toastTone')]))
        ->toBe(['Hệ thống đang bận nên chưa gửi thử. Hãy thử lại sau ít phút.', 'error']);
    Http::assertNothingSent();

    // one slot free: the test sends, then gives the slot back
    $held[1]->release();
    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->get('toast')))
        ->toBe('Đã gửi một khách liên hệ mẫu (đánh dấu là gửi thử) tới địa chỉ nhận dữ liệu, và địa chỉ đó đã nhận. Hãy mở Zapier, Make hoặc phần mềm của bạn để xem.');
    Http::assertSentCount(1);
    $held[0]->release();
    expect(Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'0', 1)->get())->toBeTrue()
        ->and(Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'1', 1)->get())->toBeTrue();
});

it('lets a website keep only one webhook test waiting, so it never holds both platform slots', function (): void {
    iwhSave();
    iwhServer();
    Http::fake(['*' => Http::response('', 200)]);
    $own = Cache::lock(TestEvent::WEBHOOK_SITE_KEY.'1', 30);
    expect($own->get())->toBeTrue();

    // a test of this website is still waiting (another tab, another member): nothing is sent
    expect(iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->get('toast'), $page->get('toastTone')]))
        ->toBe(['Hệ thống đang bận nên chưa gửi thử. Hãy thử lại sau ít phút.', 'error']);
    Http::assertNothingSent();
    expect(iwhFree(TestEvent::WEBHOOK_SLOT_KEY.'0'))->toBeTrue()
        ->and(iwhFree(TestEvent::WEBHOOK_SLOT_KEY.'1'))->toBeTrue();

    // once it has ended, the next test sends and gives the website's turn back
    $own->release();
    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->get('toast')))
        ->toBe('Đã gửi một khách liên hệ mẫu (đánh dấu là gửi thử) tới địa chỉ nhận dữ liệu, và địa chỉ đó đã nhận. Hãy mở Zapier, Make hoặc phần mềm của bạn để xem.');
    Http::assertSentCount(1);
    expect(Cache::lock(TestEvent::WEBHOOK_SITE_KEY.'1', 1)->get())->toBeTrue();
});

it('gives back the website turn and the platform slot when a webhook test breaks off', function (): void {
    iwhSave();
    iwhServer();
    Http::fake(['*' => Http::response('', 200)]);
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            throw new RuntimeException('the lookup broke off');
        }
    });

    expect(fn () => iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
    expect(Cache::lock(TestEvent::WEBHOOK_SITE_KEY.'1', 1)->get())->toBeTrue()
        ->and(Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'0', 1)->get())->toBeTrue()
        ->and(Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'1', 1)->get())->toBeTrue()
        ->and(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);
});

it('sends no webhook test while every place of the long waits is taken, and one as soon as a place is free', function (): void {
    iwhSave();
    iwhServer();
    $free = null;
    Http::fake(function () use (&$free) {
        $free = freeWaitingPlaces();

        return Http::response('', 200);
    });
    $held = holdWaitingPlaces(WaitingPlaces::PLACES);

    expect(iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->get('toast'), $page->get('toastTone')]))
        ->toBe(['Hệ thống đang bận nên chưa gửi thử. Hãy thử lại sau ít phút.', 'error']);
    Http::assertNothingSent();
    // the refusal kept nothing of the website's nor of the platform's
    expect(iwhFree(TestEvent::WEBHOOK_SITE_KEY.'1'))->toBeTrue()->and(iwhFree(TestEvent::WEBHOOK_SLOT_KEY.'0'))->toBeTrue();

    WaitingPlaces::giveBack($held[2]);
    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->get('toastTone')))->not->toBe('error');
    Http::assertSentCount(1);
    // the place was the test's while it waited, and came back with its end
    expect($free)->toBe(0)->and(freeWaitingPlaces())->toBe(1);
});

it('sends no webhook test for a website whose other long waits hold its most places', function (): void {
    iwhSave();
    iwhServer();
    Http::fake(['*' => Http::response('', 200)]);
    $own = array_map(fn (): ?array => WaitingPlaces::take(1, 3600), range(1, WaitingPlaces::PER_SITE));

    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->get('toast')))->toBe(__('admin.int.test_wh.busy'));
    Http::assertNothingSent();
    WaitingPlaces::giveBack($own[0]);
    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->get('toastTone')))->not->toBe('error');
    Http::assertSentCount(1);
});

it('asks for a place only once a webhook test is within its own limits', function (): void {
    iwhSave();
    iwhServer();
    Http::fake(['*' => Http::response('', 200)]);
    holdWaitingPlaces(WaitingPlaces::PLACES);
    $slots = [Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'0', 30), Cache::lock(TestEvent::WEBHOOK_SLOT_KEY.'1', 30)];
    expect($slots[0]->get())->toBeTrue()->and($slots[1]->get())->toBeTrue();

    $send = fn (): string => implode("\n", iwhLogs(fn () => iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook'))));
    expect($send())->toContain('every test slot was taken')->not->toContain('every place for a long wait');
    $slots[0]->release();
    expect($send())->toContain('every place for a long wait was taken');
    Http::assertNothingSent();
});

it('counts long waits of different kinds together: two translations and a webhook test leave no place for a title suggestion', function (): void {
    resetAiLedger();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    iwhSave();
    iwhServer();
    $ai = app(AiGateway::class);
    $translations = [$ai->acquire(AiTask::Translate, 2, 'a'), $ai->acquire(AiTask::Translate, AiGateway::PLATFORM, 'b')];
    expect($translations)->each->not->toBeNull();

    $seen = null;
    $suggest = fn (): array => app(AiSeoRun::class)->run(new SeoSource('page', 'Gia công CNC', body: 'Nhận chi tiết mẫu'), 'vi', 'page:vi', 'Chưa có nội dung.');
    Http::fake(function () use (&$seen, $suggest, $ai) {
        $result = $suggest();
        $seen = [
            'pair' => $result['pair'], 'failed' => $result['failed'], 'message' => $result['message'], 'words' => $result['words'],
            'pause' => $ai->pausedFor(AiTask::SeoPair, 1),
            'rows' => array_map(fn (string $table): int => DB::table($table)->count() + DB::connection('pgsql_admin')->table($table)->count(), ['ai_usage_holds', 'ai_usage_events']),
            'locks free' => array_map(iwhFree(...), ['ai-seo_pair:job:1:page:vi', 'ai-seo_pair:site:1:0', 'ai-seo_pair:slot:0']),
        ];

        return Http::response('', 200);
    });
    expect(iwhPage(fn (Testable $page) => $page->call('sendTest', 'webhook')->get('toastTone')))->not->toBe('error');

    expect($seen)->toBe([
        'pair' => null, 'failed' => false, 'message' => __('entries.seo_ai.err_busy'), 'words' => 0, 'pause' => 0, 'rows' => [0, 0], 'locks free' => [true, true, true],
    ])->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used'))->toBe(0);

    // the webhook test ended: its place is the next one's, whatever it waits for
    expect($ai->acquire(AiTask::SeoPair, 1, 'page:vi'))->not->toBeNull()->and(freeWaitingPlaces())->toBe(0);
});

it('asks to save a new address before testing it', function (): void {
    iwhSave();
    iwhServer();

    $toast = iwhPage(fn (Testable $page) => $page->call('replaceSecret', 'webhook')->set('ids.webhook', IWH_URL_2)->call('sendTest', 'webhook')->get('toast'));

    expect($toast)->toBe('Bạn vừa đổi Gửi khách liên hệ sang phần mềm khác mà chưa lưu. Hãy bấm Lưu rồi gửi thử.');
    Http::assertNothingSent();
});

it('never puts the address or its key into the test’s page, snapshot or logs', function (): void {
    iwhSave();
    iwhServer();
    $key = iwhStored()[1]['key'];
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28 for '.IWH_URL)]);

    $seen = [];
    $logs = iwhLogs(function () use (&$seen): void {
        $seen = iwhPage(fn (Testable $page) => [$page->call('sendTest', 'webhook')->html(), json_encode($page->snapshot, JSON_UNESCAPED_SLASHES)]);
    });

    foreach ([...$seen, implode("\n", $logs)] as $text) {
        expect($text)->not->toContain('/hooks/catch')->not->toContain('zx81yq')->not->toContain($key);
    }
    expect(implode("\n", $logs))->toContain('hooks.zapier.com');
});
