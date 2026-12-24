<?php

declare(strict_types=1);

use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Signup\Console\PurgeAbuseReports;
use App\Modules\Signup\Notifications\AbuseReportNotification;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Signup\Support\AbuseReportResult;
use App\Modules\Signup\Support\AbuseReports;
use App\Modules\Signup\Support\ReportedWebsite;
use App\Modules\Signup\Support\SignupStore;
use App\Modules\Tenancy\Support\SignupHost;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * «Báo lạm dụng» on the sign-up host: anyone reports a free-trial website; the report is stored first and
 * mailed to the platform's support mailbox when it is one of the website's first reports of that day
 * (AbuseReportDigestTest: the mail about the others). The network's limits and the bot check come before
 * both. The website's owner is told nothing.
 */

beforeEach(function (): void {
    seedTenancy(); // site 1 (a.test) on the free trial, site 2 (b.test) with no plan
    deleteAllPlans();
    Cache::flush();
    Notification::fake();
    config([
        'signup.enabled' => true,
        'signup.store' => null,
        'signup.posts_per_ip_per_minute' => 100,
        'signup.report' => ['per_ip_per_hour' => 50, 'per_website_per_day' => 50, 'mails_per_website_per_day' => 50],
        'services.turnstile.site_key' => '',
        'services.turnstile.secret_key' => '',
        'support.mailbox' => 'hotro@platform.test',
        'admin.brand.name' => 'Nền Tảng Thử',
    ]);
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate abuse_reports restart identity');
    seedPlatformOutbox();
    $plan = $admin->table('plans')->insertGetId([
        'key' => 'ar-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.footer_notice', 'value' => 'true']);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    $GLOBALS['arSession'] = null;
    $GLOBALS['arIp'] = '203.0.113.7';
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate abuse_reports, tenant_history restart identity cascade');
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'email')->delete();
    deleteAllPlans();
    app()->detectEnvironment(fn (): string => 'testing');
});

/** A request on the sign-up host that keeps its session, as a browser does. */
function arSend(string $method, string $query, array $data = []): TestResponse
{
    $test = test();
    $test->withServerVariables(['REMOTE_ADDR' => $GLOBALS['arIp']]);
    if (is_string($GLOBALS['arSession'])) {
        $test->withCookie(SignupHost::SESSION_COOKIE, $GLOBALS['arSession']);
    }
    $url = 'https://signup.test/bao-lam-dung'.$query;
    $response = $method === 'GET' ? $test->get($url) : $test->post($url, $data);
    $id = $response->getCookie(SignupHost::SESSION_COOKIE)?->getValue();
    if (is_string($id) && $id !== '') {
        $GLOBALS['arSession'] = $id;
    }

    return $response;
}

/** @param  array<string, mixed>  $data */
function arReport(array $data = [], string $query = '?website=a.test'): TestResponse
{
    return arSend('POST', $query, $data + ['kind' => 'fraud', 'description' => 'Trang này giả mạo cửa hàng của tôi.', 'email' => 'lan@example.com']);
}

/** The page a send leads back to. */
function arPage(string $query = '?website=a.test'): TestResponse
{
    return arSend('GET', $query)->assertOk();
}

function arCount(): int
{
    return DB::table('abuse_reports')->count();
}

describe('the page', function (): void {
    it('names the looked-up website and offers the five problems, none chosen', function (): void {
        $page = arPage('?website=A.Test.')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeInOrder(['Báo lạm dụng', 'Website đang báo:', '<b>a.test</b>', 'Vấn đề gì?', 'Chọn một mục', 'Giả mạo, lừa đảo', 'Hàng cấm, nội dung vi phạm pháp luật', 'Dùng hình ảnh, thương hiệu của tôi', 'Phát tán mã độc', 'Khác', 'Mô tả thêm', 'Email của bạn', 'Chủ website không thấy ai đã báo.', 'Gửi báo cáo'], false);

        expect((string) $page->headers->get('Cache-Control'))->toContain('no-store')
            ->and($page->getContent())->not->toContain(' selected')->not->toContain('role="alert"');
    });

    it('answers every other address the same way, known or not', function (string $query): void {
        arSend('GET', $query)->assertNotFound()->assertDontSee('b.test');
        arReport(query: $query)->assertNotFound()->assertDontSee('b.test');
        expect(arCount())->toBe(0);
        Notification::assertNothingSent();
    })->with([
        'an unknown website' => '?website=nobody.test',
        'a website that is not on a trial' => '?website=b.test',
        'no website' => '',
        'a raw id' => '?website=1',
        'markup' => '?website=%3Cscript%3E',
        'a list' => '?website[]=a.test',
    ]);

    it('is served, and takes a report, while sign-up is closed', function (): void {
        config(['signup.enabled' => false]);

        arPage()->assertSee('<b>a.test</b>', false);
        arReport()->assertStatus(303)->assertSessionHasNoErrors();
        arPage()->assertSee('Đã nhận báo cáo');
        expect(arCount())->toBe(1);
        Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 1);
    });

    it('takes only a website whose pages are served, as its link is on those pages alone', function (string $status): void {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);

        arSend('GET', '?website=a.test')->assertNotFound();
        arReport()->assertNotFound();
        expect(arCount())->toBe(0);
    })->with(['paused', 'suspended', 'archived']);

    it('is opened only so often a minute by one network, and says so in plain words', function (): void {
        $reports = app(AbuseReports::class);
        foreach (range(1, AbuseReports::LOOKUPS_PER_MINUTE) as $ignored) {
            expect($reports->mayLookUp($GLOBALS['arIp']))->toBeTrue();
        }

        $page = arSend('GET', '?website=a.test&lang=en')->assertStatus(429)->assertHeader('Retry-After', '60');
        expect($page->getContent())->toBe(__('signup.page.error.too_fast', [], 'en'));

        $GLOBALS['arIp'] = '198.51.100.9';
        arPage();
    });

    it('lets a long text be typed whole, so nothing is cut without a word', function (): void {
        expect(arPage()->getContent())->toMatch('/<textarea[^>]*id="su-description"/')->not->toMatch('/<textarea[^>]*maxlength/');
    });

    it('speaks the language of the page the visitor came from, through the send', function (): void {
        arPage('?website=a.test&lang=en')->assertSee('What is wrong?')->assertSee('<html lang="en">', false);

        arReport(query: '?website=a.test&lang=en')->assertRedirect('https://signup.test/bao-lam-dung?website=a.test&lang=en');
        arPage('?website=a.test&lang=en')->assertSee('Report received');
        expect(DB::table('abuse_reports')->value('locale'))->toBe('en');

        arPage('?website=a.test&lang=xx')->assertSee('Vấn đề gì?');
    });
});

describe('a report', function (): void {
    it('is stored, mailed to the support mailbox in the staff’s language, and thanked for', function (): void {
        arReport(query: '?website=a.test&lang=en')->assertStatus(303)->assertSessionHasNoErrors();

        $row = DB::table('abuse_reports')->first();
        expect($row)->toMatchArray([
            'site_id' => 1, 'website_host' => 'a.test', 'kind' => 'fraud',
            'description' => 'Trang này giả mạo cửa hàng của tôi.', 'reporter_email' => 'lan@example.com', 'is_mailed' => true,
        ])->and(Str::isUlid($row->ulid))->toBeTrue();
        Notification::assertSentOnDemand(
            AbuseReportNotification::class,
            fn (AbuseReportNotification $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'hotro@platform.test'
                && $mail->code === $row->ulid && $mail->locale === 'vi' && ! $mail->last,
        );

        arPage()->assertSee('Đã nhận báo cáo')->assertSee('role="status"', false)
            ->assertSee('href="https://a.test/"', false)->assertDontSee('<form', false);
    });

    it('needs only the problem', function (): void {
        arReport(['description' => " \r\n ", 'email' => ''])->assertSessionHasNoErrors();

        expect(DB::table('abuse_reports')->first())->toMatchArray(['description' => null, 'reporter_email' => null]);
    });

    it('is refused with a plain message beside the field, the cursor in the first one, and what was typed kept', function (): void {
        arReport(['kind' => '', 'description' => 'giữ <b>nguyên</b>', 'email' => 'sai']);

        $html = (string) arPage()->getContent();
        expect($html)->toContain('Còn 2 chỗ cần sửa bên dưới.')
            ->toContain('Chọn một mục để chúng tôi biết cần xem gì.')
            ->toContain('giữ &lt;b&gt;nguyên&lt;/b&gt;')->not->toContain('<b>nguyên</b>')
            ->toContain('value="sai"')
            ->and(preg_match('/<select id="su-kind"[^>]*aria-invalid="true" aria-describedby="su-kind-err"[^>]*autofocus/', $html))->toBe(1)
            ->and(substr_count($html, 'autofocus'))->toBe(1)
            ->and(arCount())->toBe(0);
        Notification::assertNothingSent();
    });

    it('takes no problem outside the list and no description past the limit', function (array $data, string $field): void {
        arReport($data)->assertSessionHasErrors($field);
        expect(arCount())->toBe(0);
    })->with([
        'another problem' => [['kind' => 'spam'], 'kind'],
        'a list' => [['kind' => ['fraud']], 'kind'],
        'a long description' => [['description' => str_repeat('ă', AbuseReports::MAX_DESCRIPTION + 1)], 'description'],
        'an address with a second header' => [['email' => "lan@example.com\r\nBcc: all@example.com"], 'email'],
    ]);

    it('counts a line break once and stores no control or broken bytes', function (): void {
        $text = str_repeat("a\r\n", 999).'bc';
        arReport(['description' => $text])->assertSessionHasNoErrors();
        arReport(['description' => "x\0y\x1b\xff"])->assertSessionHasNoErrors();

        expect(DB::table('abuse_reports')->orderBy('id')->pluck('description')->all())->toBe([str_replace("\r\n", "\n", $text), 'xy?']);
    });

    it('sent twice is one report and one mail, and another one is not lost', function (): void {
        arReport();
        arReport()->assertSessionHasNoErrors();
        arPage()->assertSee('Đã nhận báo cáo');
        expect(arCount())->toBe(1);

        arReport(['kind' => 'other']);
        $this->travel(11)->minutes();
        arReport();
        expect(arCount())->toBe(3);
        Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 3);
    });

    it('from another person is another report, however much alike the two are', function (): void {
        $bare = ['description' => '', 'email' => ''];
        arReport($bare);
        $GLOBALS['arSession'] = null; // another browser, on the same network
        arReport($bare);
        arReport($bare); // pressed twice there
        arPage()->assertSee('Đã nhận báo cáo');

        expect(arCount())->toBe(2);
        Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 2);
    });

    it('is stored on every send of a browser that keeps no cookie', function (): void {
        arReport()->assertSessionHasNoErrors();
        $GLOBALS['arSession'] = null;
        arReport()->assertSessionHasNoErrors();

        expect(arCount())->toBe(2);
    });

    it('is about one website and one problem: the same words about another are not a repeat', function (): void {
        $key = fn (string $sender, int $site, AbuseReportKind $kind, ?string $text, ?string $email): string => AbuseReports::sameKey($sender, $site, $kind, $text, $email);
        $keys = [
            $key('s1', 1, AbuseReportKind::Fraud, 'x', null), $key('s2', 1, AbuseReportKind::Fraud, 'x', null),
            $key('s1', 2, AbuseReportKind::Fraud, 'x', null), $key('s1', 1, AbuseReportKind::Other, 'x', null),
            $key('s1', 1, AbuseReportKind::Fraud, null, 'x'), $key('s1', 1, AbuseReportKind::Fraud, null, null),
        ];

        expect(array_unique($keys))->toHaveCount(6)->and($key('s1', 1, AbuseReportKind::Fraud, 'x', null))->toBe($keys[0]);
    });

    it('whose first send was never stored is taken when it is sent again', function (): void {
        SignupStore::repository()->put(AbuseReports::sameKey('browser', 1, AbuseReportKind::Other, 'một', null), (string) Str::ulid(), 600);

        app(AbuseReports::class)->send(new ReportedWebsite(1, 'a.test', 'https://a.test/'), AbuseReportKind::Other, 'một', null, 'vi', '203.0.113.7', 'browser');
        expect(arCount())->toBe(1);
    });

    it('tells the website nothing', function (): void {
        $notices = DB::connection('pgsql_admin')->table('site_notifications')->count();
        $log = DB::connection('pgsql_admin')->table('audit_logs')->count();
        arReport();

        expect(DB::connection('pgsql_admin')->table('site_notifications')->count())->toBe($notices)
            ->and(DB::connection('pgsql_admin')->table('audit_logs')->count())->toBe($log);
    });
});

describe('limits', function (): void {
    it('stops a network over its hour, keeps what was typed, and lets another network through', function (): void {
        config(['signup.report.per_ip_per_hour' => 1]);
        arReport();
        arReport(['description' => 'Lần hai']);

        arPage()->assertSee('Mạng bạn đang dùng đã gửi nhiều báo cáo trong giờ qua. Hãy thử lại sau một giờ.')
            ->assertSee('name="description" value="Lần hai"', false)->assertSee('Gửi lại');
        expect(arCount())->toBe(1);
        Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 1);

        $GLOBALS['arIp'] = '198.51.100.9';
        arReport(['description' => 'Lần hai']);
        expect(arCount())->toBe(2);
    });

    it('counts the network’s share again when the report is stored, for posts sent at once', function (): void {
        config(['signup.report.per_ip_per_hour' => 2]);
        $send = fn (string $text): AbuseReportResult => app(AbuseReports::class)
            ->send(new ReportedWebsite(1, 'a.test', 'https://a.test/'), AbuseReportKind::Other, $text, null, 'vi', '203.0.113.7', 'browser');

        // each of the three had been told it may send
        expect([$send('một'), $send('hai'), $send('ba')])->toBe([AbuseReportResult::Kept, AbuseReportResult::Kept, AbuseReportResult::NetworkLimit])
            ->and(arCount())->toBe(2);
    });

    it('keeps the reports about one website up to a high ceiling a day, then says to come back tomorrow', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00:00+00:00'));
        config(['signup.report.per_website_per_day' => 2]);
        Log::spy();
        foreach ([1, 2, 3, 4] as $n) {
            $GLOBALS['arIp'] = '198.51.100.'.$n;
            arReport(['description' => 'Lần '.$n]);
        }

        arPage()->assertSee(__('signup.report.website_limit'))->assertDontSee('Hãy thử lại')
            ->assertSee('name="description" value="Lần 4"', false);
        expect(arCount())->toBe(2);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'no more are taken today'))->once();

        $this->travelTo(CarbonImmutable::parse('2026-12-24 17:00:00+00:00')); // midnight in Vietnam
        arReport(['description' => 'Lần 5']);
        expect(arCount())->toBe(3);
    });

    it('mails only so many reports about one website a day, says so in the last, and keeps the rest as not mailed', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 16:50:00+00:00')); // 23:50 in Vietnam
        config(['signup.report.mails_per_website_per_day' => 2]);
        Log::spy();
        foreach ([1, 2, 3, 4] as $n) {
            arReport(['description' => 'Lần '.$n]);
        }

        expect(DB::table('abuse_reports')->orderBy('id')->pluck('is_mailed', 'description')->all())
            ->toBe(['Lần 1' => true, 'Lần 2' => true, 'Lần 3' => false, 'Lần 4' => false]);
        Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 2);
        Notification::assertSentOnDemand(AbuseReportNotification::class, fn (AbuseReportNotification $mail): bool => $mail->last && $mail->description === 'Lần 2');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'without a mail of their own') && $context['website'] === 'a.test')->once();

        $this->travel(15)->minutes(); // the next day there
        arReport(['description' => 'Lần 5']);
        Notification::assertSentOnDemand(AbuseReportNotification::class, fn (AbuseReportNotification $mail): bool => ! $mail->last && $mail->description === 'Lần 5');
    });

    it('gives the place of a lost mail to no other report, and says that the day’s mails ended', function (): void {
        config(['signup.report.mails_per_website_per_day' => 2]);
        Log::spy();
        arReport(['description' => 'Lần 1']);
        app(AbuseReports::class)->keepAsUnmailed((string) DB::table('abuse_reports')->value('ulid'));
        foreach ([2, 3, 4] as $n) {
            arReport(['description' => 'Lần '.$n]);
        }

        expect(DB::table('abuse_reports')->orderBy('ulid')->pluck('is_mailed', 'description')->all())
            ->toBe(['Lần 1' => false, 'Lần 2' => true, 'Lần 3' => false, 'Lần 4' => false]);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'without a mail of their own')
            && $context['report'] === DB::table('abuse_reports')->where('description', 'Lần 3')->value('ulid'))->once();
        Log::shouldHaveReceived('warning')->once();
    });

    it('mails none past the first reports of the day, though the address was set only then, and says so once', function (): void {
        config(['signup.report.mails_per_website_per_day' => 1, 'support.mailbox' => '', 'mail.from.address' => '']);
        Log::spy();
        arReport(['description' => 'Lần 1']);
        arReport(['description' => 'Lần 2']);
        config(['support.mailbox' => 'hotro@platform.test']);
        arReport(['description' => 'Lần 3']);

        expect(DB::table('abuse_reports')->pluck('is_mailed')->all())->toBe([false, false, false]);
        Notification::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'without a mail of their own'))->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'no support address or no outbox'))->once();
    });

    it('counts the form posts of a network a minute with the sign-up ones, and keeps what was typed', function (): void {
        config(['signup.posts_per_ip_per_minute' => 1]);
        arReport();
        arReport(['description' => 'Lần hai'])->assertRedirect('https://signup.test/bao-lam-dung?website=a.test');

        arPage()->assertSee(__('signup.page.error.too_fast'))->assertSee('value="Lần hai"', false);
        expect(arCount())->toBe(1);
    });

    it('has a default for every limit', function (): void {
        expect((require config_path('signup.php'))['report'])->toBe(['per_ip_per_hour' => 5, 'per_website_per_day' => 1000, 'mails_per_website_per_day' => 10]);
    });
});

describe('the bot check', function (): void {
    beforeEach(function (): void {
        config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    });

    it('stores and mails nothing when it fails, and lets the person send again', function (array $answer): void {
        Http::fake(['*' => Http::response($answer)]);
        expect(arPage()->getContent())->toContain('data-sitekey="site-key"');

        arReport(['cf-turnstile-response' => 'token']);
        arPage()->assertSee('Chưa gửi được báo cáo.')->assertSee('data-sitekey="site-key"', false)->assertSee('name="kind" value="fraud"', false);
        expect(arCount())->toBe(0);
        Notification::assertNothingSent();
    })->with([
        'rejected' => [['success' => false]],
        'solved on another host' => [['success' => true, 'hostname' => 'a.test']],
    ]);

    it('lets a report through when it passes', function (): void {
        Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'signup.test'])]);

        arReport(['cf-turnstile-response' => 'token']);
        expect(arCount())->toBe(1);
    });

    it('without its keys closes the page, stores nothing, and is logged once a day', function (string $missing): void {
        config(['services.turnstile.'.$missing => '']);
        app()->detectEnvironment(fn (): string => 'production');
        Log::spy();
        $logged = fn (int $times) => Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'the bot check has no keys'))->times($times);

        arSend('GET', '?website=a.test')->assertNotFound()->assertCookieMissing(SignupHost::SESSION_COOKIE);
        arReport()->assertNotFound();
        expect(arCount())->toBe(0);
        $logged(1);

        $this->travel(25)->hours();
        arSend('GET', '?website=a.test')->assertNotFound();
        $logged(2);

        config(['services.turnstile.'.$missing => 'set']);
        arSend('GET', '?website=a.test')->assertOk();
    })->with(['site_key', 'secret_key']);

    it('asks Cloudflare nothing for a network over its limit', function (): void {
        Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'signup.test'])]);
        config(['signup.report.per_ip_per_hour' => 1]);
        arReport(['cf-turnstile-response' => 'token']);
        arReport(['cf-turnstile-response' => 'token', 'kind' => 'other']);

        Http::assertSentCount(1);
    });
});

describe('the mail', function (): void {
    it('is not needed for the report to be kept', function (bool $address): void {
        Log::spy();
        $address
            ? DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'email')->delete()
            : config(['support.mailbox' => '', 'mail.from.address' => '']);
        arReport()->assertSessionHasNoErrors();
        arReport(['kind' => 'other']);

        expect(DB::table('abuse_reports')->pluck('is_mailed')->all())->toBe([false, false]);
        Notification::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'no support address or no outbox'))->once();
        arPage()->assertSee('Đã nhận báo cáo');
    })->with(['no address' => [false], 'an address but no outbox' => [true]]);

    it('failing to be queued loses nothing', function (): void {
        Exceptions::fake();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('queue down'));
        arReport();

        // still the whole report, now as one no mail told of
        expect(DB::table('abuse_reports')->get()->all())->toHaveCount(1)
            ->and(DB::table('abuse_reports')->first())->toMatchArray([
                'site_id' => 1, 'website_host' => 'a.test', 'kind' => 'fraud', 'locale' => 'vi', 'is_mailed' => false,
                'description' => 'Trang này giả mạo cửa hàng của tôi.', 'reporter_email' => 'lan@example.com',
            ]);
        Exceptions::assertReported(RuntimeException::class);
        arPage()->assertSee('Đã nhận báo cáo');
    });

    it('is queued encrypted, with retries', function (): void {
        $mail = new AbuseReportNotification('01X', 'a.test', AbuseReportKind::Fraud, null, null, CarbonImmutable::now(), false);

        expect($mail)->toBeInstanceOf(ShouldQueue::class)->toBeInstanceOf(ShouldBeEncrypted::class)
            ->and($mail->tries)->toBe(3)->and($mail->backoff())->toHaveCount(2);
    });

    it('carries the whole report as typed, never as markup, and the reporter only as Reply-To', function (): void {
        app()->setLocale('vi');
        app()->instance(TenantMailer::class, new class
        {
            public function applyPlatform(): bool
            {
                return true;
            }
        });
        $mail = new AbuseReportNotification(
            '01ABUSECODE', 'a.test', AbuseReportKind::Malware,
            "Dòng một [bấm đây](https://evil.example)\n\n<img src=x> **đậm**\n# To",
            'lan@example.com', CarbonImmutable::parse('2026-12-24 03:00:00+00:00'), true,
        );
        $message = $mail->toMail(new AnonymousNotifiable);
        $html = (string) $message->render();

        expect($message->subject)->toBe('Báo lạm dụng: a.test (Phát tán mã độc)')
            ->and($message->from)->toBe([])
            ->and($message->replyTo)->toBe([['lan@example.com', null]])
            ->and($html)->toContain('[bấm đây](https://evil.example)')->toContain('&lt;img src=x&gt; **đậm**')->toContain('# To')
            ->toContain('lan@example.com')->toContain('01ABUSECODE')->toContain('10:00 24/12/2026')->toContain('Đây là thư cuối trong hôm nay về website này.')->toContain('đến mức tối đa của một ngày')
            ->not->toContain('href="https://evil.example"')->not->toContain('<img src=x')->not->toContain('<strong>đậm')
            ->and((new AbuseReportNotification('01X', 'a.test', AbuseReportKind::Other, null, null, CarbonImmutable::now(), false))->toMail(new AnonymousNotifiable)->replyTo)->toBe([]);
    });

    it('given up on is logged by the report’s code and the kind of fault, never its message', function (): void {
        Log::spy();
        (new AbuseReportNotification('01X', 'a.test', AbuseReportKind::Other, 'chữ của người báo', 'lan@example.com', CarbonImmutable::now(), false))
            ->failed(new RuntimeException('smtp://user:secret@outbox'));

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message, 'secret')
            && $context === ['report' => '01X', 'error' => RuntimeException::class]);
    });

    it('fails, to be tried again, while the platform has no outbox', function (): void {
        app()->instance(TenantMailer::class, new class
        {
            public function applyPlatform(): bool
            {
                return false;
            }
        });

        expect(fn () => (new AbuseReportNotification('01X', 'a.test', AbuseReportKind::Other, null, null, CarbonImmutable::now(), false))->toMail(new AnonymousNotifiable))
            ->toThrow(RuntimeException::class);
    });
});

describe('the deletion by age', function (): void {
    it('deletes the reports older than 12 months, batch after batch, and no other', function (): void {
        $row = fn (CarbonImmutable $at): array => ['ulid' => (string) Str::ulid(), 'site_id' => 1, 'website_host' => 'a.test', 'kind' => 'other', 'locale' => 'vi', 'created_at' => $at];
        $edge = CarbonImmutable::now()->subMonthsNoOverflow(PurgeAbuseReports::KEEP_MONTHS);
        DB::table('abuse_reports')->insert([...array_map(fn (int $day): array => $row($edge->subDays($day)), [1, 2, 3, 4, 5]), $row($edge->addDay()), $row(CarbonImmutable::now())]);

        $this->artisan('abuse-reports:purge', ['--batch' => 2])->expectsOutput('Deleted 5 abuse report(s) older than 12 months.')->assertSuccessful();

        expect(arCount())->toBe(2);
    });

    it('runs once a night on one machine', function (): void {
        $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'abuse-reports:purge')));

        expect($events)->toHaveCount(1)
            ->and($events[0]->expression)->toBe('25 3 * * *')
            ->and($events[0]->onOneServer)->toBeTrue()
            ->and($events[0]->withoutOverlapping)->toBeTrue();
    });
});
