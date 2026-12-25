<?php

declare(strict_types=1);

use App\Modules\Admin\Notifications\AiTopupDoneNotification;
use App\Modules\Admin\Support\Ai\AskForMoreAi;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Billing\Actions\CloseAiTopupRequest;
use App\Modules\Billing\Actions\RequestAiTopup;
use App\Modules\Billing\Actions\TakeAiTopupRequest;
use App\Modules\Billing\Support\AiTopupDesk;
use App\Modules\Billing\Support\AiTopupFilter;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\AiTopupRequests;
use App\Modules\Billing\Support\AiTopupStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * «Liên hệ để mua thêm»: a member asks for more AI words or images for a website, staff take the request and
 * close it with one line, the asker is told. The table has no row-level security, so these tests hold the
 * walls between websites and between rights that the database does not.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate ai_topup_requests, site_notifications, platform_notifications, users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Queue::fake();
});

/** @param  list<string>  $permissions */
function atMember(int $site = 1, array $permissions = ['settings.manage'], array $with = []): User
{
    $user = User::factory()->create($with);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'role-'.md5(implode($permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function atStaff(string $role = 'billing', string $name = 'Lan'): User
{
    $user = User::factory()->create(['name' => $name]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function atAsk(User $user, int $site = 1, AiTopupKind $kind = AiTopupKind::Words, ?string $message = null): array
{
    return app(Tenancy::class)->enter($site, fn (): array => app(AskForMoreAi::class)->ask($user, $kind, $message));
}

function atMails(): int
{
    return Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof AiTopupDoneNotification)->count();
}

/** @return list<object> */
function atBells(string $table): array
{
    return DB::connection('pgsql_admin')->table($table)->orderBy('user_id')->get()->all();
}

it('keeps a request with what was left, tells every member of staff who handles them, and writes it in the log', function (): void {
    [$admin, $billing, $support] = [atStaff('super_admin'), atStaff('billing'), atStaff('support')];
    $asker = atMember();

    $answer = atAsk($asker, message: "  Cần dịch 40 sản phẩm\r\ntrước thứ Hai\0 ");

    $row = DB::table('ai_topup_requests')->first();
    $log = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.ai_topup.requested')->first();
    $bells = atBells('platform_notifications');
    expect($answer['sent'])->toBeTrue()
        ->and($answer['request'])->not->toHaveKeys(['id', 'left_when_sent', 'by'])
        ->and($answer['request']['code'])->toMatch('/^MT-[2-9A-HJKMNP-Z]{6}$/')
        ->and($row?->message)->toBe("Cần dịch 40 sản phẩm\ntrước thứ Hai")
        ->and($row?->left_when_sent)->toBeInt()
        ->and([$row?->site_id, $row?->tenant_id, $row?->requested_by, $row?->status])->toBe([1, 1, $asker->id, 'new'])
        ->and(array_column($bells, 'user_id'))->toBe([$admin->id, $billing->id, $support->id])
        ->and((new PlatformNotification)->forceFill(['kind' => $bells[0]->kind, 'data' => json_decode($bells[0]->data, true)])->summary())->toBe('Yêu cầu mua thêm từ AI mới — T1')
        ->and($log?->site_id)->toBe(1)
        ->and(json_decode((string) $log?->meta, true))->toEqual(['request' => $answer['request']['ulid'], 'code' => $answer['request']['code'], 'kind' => 'words']);
});

it('gives back the open request instead of a second one, and asks each kind and website on its own', function (): void {
    atStaff();
    $asker = atMember();
    $first = atAsk($asker, message: 'Một');

    $again = atAsk(atMember(), message: 'Hai');
    $images = atAsk($asker, kind: AiTopupKind::Images);
    $elsewhere = atAsk(atMember(2), 2);

    expect($again)->toEqual(['sent' => false, 'request' => $first['request']])
        ->and($images['sent'])->toBeTrue()->and($elsewhere['sent'])->toBeTrue()
        ->and(atBells('platform_notifications'))->toHaveCount(3)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.ai_topup.requested')->count())->toBe(3)
        ->and(collect(atBells('platform_notifications'))->filter(fn (object $n): bool => str_contains($n->data, '"sentence": "images"'))->count())->toBe(1);
});

it('is asked only by whoever may open the plan page of this website', function (): void {
    $writer = atMember(1, ['entries.view']);
    $other = atMember(2);

    expect(fn () => atAsk($writer))->toThrow(AuthorizationException::class)
        ->and(fn () => atAsk($other, 1))->toThrow(AuthorizationException::class)
        ->and(fn () => app(Tenancy::class)->enter(1, fn () => app(RequestAiTopup::class)->handle($writer, AiTopupKind::Words, null, 0)))->toThrow(AuthorizationException::class)
        ->and(DB::table('ai_topup_requests')->count())->toBe(0);
});

it('is not asked by platform staff without a role on the website, whatever the gate lets them do', function (): void {
    $chief = atStaff('super_admin');
    $direct = fn (): array => app(Tenancy::class)->enter(1, fn (): array => app(RequestAiTopup::class)->handle($chief, AiTopupKind::Words, null, 0));

    expect(fn () => atAsk($chief))->toThrow(AuthorizationException::class)
        ->and($direct)->toThrow(AuthorizationException::class)
        ->and(DB::table('ai_topup_requests')->count())->toBe(0)
        ->and(atBells('platform_notifications'))->toBe([]);

    app(Tenancy::class)->enter(1, fn () => grantRole($chief, 'manager', ['settings.manage']));
    app(TeamContext::class)->forget();
    expect(atAsk($chief->fresh() ?? $chief)['sent'])->toBeTrue(); // a member there asks as one
});

it('is not asked with roles read for another website', function (): void {
    $other = atMember(2); // may ask on website 2, has no role on website 1

    expect(fn () => app(Tenancy::class)->enter(1, function () use ($other): array {
        setPermissionsTeamId(2);

        return app(AskForMoreAi::class)->ask($other, AiTopupKind::Words);
    }))->toThrow(AuthorizationException::class)
        ->and(DB::table('ai_topup_requests')->count())->toBe(0);
});

it('lets nobody ask, take or close while support staff are signed in as the member', function (): void {
    $staff = atStaff('support');
    $member = atMember();
    $ulid = atAsk($member)['request']['ulid'];
    request()->setLaravelSession(app('session')->driver());
    auth()->login($member);
    app(SupportSession::class)->start($staff, $member, 1, 'Hỗ trợ kiểm tra lỗi', now()->addMinutes(30));
    $locked = __('admin.support.locked');

    expect(fn () => atAsk($member, kind: AiTopupKind::Images))->toThrow(AuthorizationException::class, $locked)
        ->and(fn () => app(TakeAiTopupRequest::class)->handle($staff, $ulid))->toThrow(AuthorizationException::class, $locked)
        ->and(fn () => app(CloseAiTopupRequest::class)->handle($staff, $ulid, 'Xong'))->toThrow(AuthorizationException::class, $locked)
        ->and(DB::table('ai_topup_requests')->pluck('status')->all())->toBe(['new']);
});

it('cuts a long message and keeps none for a blank one', function (): void {
    atAsk(atMember(), message: str_repeat('ặ', 700));
    atAsk(atMember(2), 2, message: " \n ");

    expect(DB::table('ai_topup_requests')->orderBy('id')->pluck('message')->all())->toBe([str_repeat('ặ', 500), null]);
});

it('shows a website its own requests and never another\'s', function (): void {
    $mine = atAsk(atMember(), message: 'Của A')['request'];
    $theirs = atAsk(atMember(2), 2, message: 'Của B')['request'];
    $read = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => [
        app(AiTopupRequests::class)->open(AiTopupKind::Words)['ulid'] ?? null,
        array_column(app(AiTopupRequests::class)->recent(), 'ulid'),
    ]);

    expect($read(1))->toBe([$mine['ulid'], [$mine['ulid']]])
        ->and($read(2))->toBe([$theirs['ulid'], [$theirs['ulid']]])
        ->and(fn () => app(AiTopupRequests::class)->recent())->toThrow(RuntimeException::class, 'No current site');
});

it('opens the staff\'s side to the three roles and to nobody else', function (): void {
    $ulid = atAsk($asker = atMember())['request']['ulid'];
    app(PlatformAccess::class)->onPlatform(function (): void {
        // support keeps the right to read the AI screen and loses this one
        Role::findByName('support')->revokePermissionTo('platform.ai.requests');
    });
    $refused = [atStaff('support'), $asker, User::factory()->create()];
    foreach ($refused as $person) {
        expect(fn () => app(AiTopupDesk::class)->page($person))->toThrow(AuthorizationException::class)
            ->and(fn () => app(AiTopupDesk::class)->counts($person))->toThrow(AuthorizationException::class)
            ->and(fn () => app(TakeAiTopupRequest::class)->handle($person, $ulid))->toThrow(AuthorizationException::class)
            ->and(fn () => app(CloseAiTopupRequest::class)->handle($person, $ulid, 'Xong'))->toThrow(AuthorizationException::class);
    }
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support')->givePermissionTo('platform.ai.requests'));

    foreach (['super_admin', 'billing', 'support'] as $role) {
        expect(app(AiTopupDesk::class)->page(atStaff($role))['rows'])->toHaveCount(1, $role);
    }
    expect(DB::table('ai_topup_requests')->value('status'))->toBe('new');
});

it('takes a request, closes it with one line, and tells the asker once by bell and by mail', function (): void {
    [$lan, $minh] = [atStaff('support', 'Lan'), atStaff('billing', 'Minh')];
    $asker = atMember();
    $ulid = atAsk($asker)['request']['ulid'];
    $code = DB::table('ai_topup_requests')->value('code');

    $took = app(TakeAiTopupRequest::class)->handle($lan, $ulid);
    $tookAgain = app(TakeAiTopupRequest::class)->handle($lan, $ulid);
    $late = app(TakeAiTopupRequest::class)->handle($minh, $ulid);
    $blank = app(CloseAiTopupRequest::class)->handle($minh, $ulid, " \n ");
    $long = app(CloseAiTopupRequest::class)->handle($minh, $ulid, str_repeat('a', 301));
    $closed = app(CloseAiTopupRequest::class)->handle($minh, $ulid, "Đã cộng <b>50.000</b>\ntừ");
    $twice = app(CloseAiTopupRequest::class)->handle($lan, $ulid, 'Khác');
    $lateTake = app(TakeAiTopupRequest::class)->handle($lan, $ulid);

    $row = DB::table('ai_topup_requests')->first();
    $bells = atBells('site_notifications');
    $bell = (new SiteNotification)->forceFill(['kind' => $bells[0]->kind, 'data' => json_decode($bells[0]->data, true)]);
    $logs = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'billing.ai_topup.%')->orderBy('id')->get();
    expect([$took['done'], $tookAgain['done'], $late['done'], $blank['done'], $long['done'], $closed['done'], $twice['done'], $lateTake['done']])
        ->toBe([true, false, false, false, false, true, false, false])
        ->and($tookAgain['say'])->toBe("Bạn đã nhận yêu cầu {$code} từ trước.")
        ->and($late['say'])->toBe("Lan đã nhận xử lý yêu cầu {$code}.")
        ->and($twice['say'])->toBe("Yêu cầu {$code} đã được Minh đóng.")
        ->and($lateTake['say'])->toBe($twice['say'])
        ->and([$row?->status, $row?->result, $row?->handled_by])->toBe(['done', 'Đã cộng <b>50.000</b> từ', $minh->id])
        ->and($bells)->toHaveCount(1)
        ->and([$bells[0]->site_id, $bells[0]->user_id])->toBe([1, $asker->id])
        ->and($bell->summary())->toBe('Yêu cầu mua thêm từ AI của bạn đã xong: Đã cộng <b>50.000</b> từ')
        ->and(atMails())->toBe(1)
        ->and($logs->pluck('action')->all())->toBe(['billing.ai_topup.taken', 'billing.ai_topup.closed'])
        ->and($logs->pluck('actor_id')->all())->toBe([$lan->id, $minh->id])
        ->and($logs->pluck('meta')->implode(' '))->not->toContain('50.000');
});

it('closes a new request without taking it first, and says who and when', function (): void {
    $staff = atStaff();
    $ulid = atAsk(atMember())['request']['ulid'];

    expect(app(CloseAiTopupRequest::class)->handle($staff, $ulid, 'Xong')['done'])->toBeTrue();
    $row = app(AiTopupDesk::class)->page($staff, AiTopupFilter::Done)['rows'][0];
    expect($row['by'])->toBe('Lan')->and($row['taken_at'])->not->toBeNull()->and($row['closed_at'])->not->toBeNull()
        ->and($row['status'])->toBe(AiTopupStatus::Done)
        ->and(atAsk(atMember())['sent'])->toBeTrue(); // a closed request leaves the way open for a new one
});

it('answers plainly for a request that is not there', function (): void {
    $staff = atStaff();

    expect(app(TakeAiTopupRequest::class)->handle($staff, (string) Str::ulid()))->toBe(['done' => false, 'say' => 'Không tìm thấy yêu cầu này. Hãy tải lại trang.'])
        ->and(app(CloseAiTopupRequest::class)->handle($staff, 'x', 'Xong')['done'])->toBeFalse();
});

it('tells an asker only while they are a member, and nobody once the account is gone', function (string $what): void {
    $staff = atStaff();
    $asker = atMember();
    $ulid = atAsk($asker)['request']['ulid'];
    $admin = DB::connection('pgsql_admin');
    $what === 'left' ? $admin->table('model_has_roles')->where('model_id', $asker->id)->delete() : $admin->table('users')->where('id', $asker->id)->delete();

    expect(app(CloseAiTopupRequest::class)->handle($staff, $ulid, 'Xong')['done'])->toBeTrue()
        ->and(atBells('site_notifications'))->toBe([])->and(atMails())->toBe(0);
})->with(['left', 'gone']);

it('sends each channel as the asker chose', function (bool $bell, bool $mail): void {
    $asker = atMember(1, ['settings.manage'], ['preferences' => ['notifications' => ['system.ai_topup_done' => ['in_app' => $bell, 'mail' => $mail]]]]);
    app(CloseAiTopupRequest::class)->handle(atStaff(), atAsk($asker)['request']['ulid'], 'Xong');

    expect(atBells('site_notifications'))->toHaveCount((int) $bell)->and(atMails())->toBe((int) $mail);
})->with(['the bell alone' => [true, false], 'the mail alone' => [false, true], 'neither' => [false, false]]);

it('tells nobody of a request or a closing that is rolled back', function (): void {
    $staff = atStaff();
    $asker = atMember();
    $undone = fn (Closure $work) => rescue(fn () => DB::transaction(function () use ($work): void {
        $work();
        throw new RuntimeException('undone');
    }), report: false);

    $undone(fn () => atAsk($asker));
    expect(atBells('platform_notifications'))->toBe([])->and(DB::table('ai_topup_requests')->count())->toBe(0);

    $ulid = atAsk($asker)['request']['ulid'];
    $undone(fn () => app(CloseAiTopupRequest::class)->handle($staff, $ulid, 'Xong'));
    expect(atBells('site_notifications'))->toBe([])->and(atMails())->toBe(0)
        ->and(DB::table('ai_topup_requests')->value('status'))->toBe('new');
});

it('writes the result in the mail as plain text, in each language', function (string $locale, string $subject): void {
    app()->setLocale($locale);
    [$mail, $html] = app(Tenancy::class)->enter(1, function (): array {
        $mail = (new AiTopupDoneNotification(1, 'MT-7KQ2XM', AiTopupKind::Images, '[bấm](https://evil.test) <a href="https://evil.test">x</a> **đậm**'))
            ->toMail(User::factory()->create());

        return [$mail, (string) $mail->render()];
    });

    expect($mail->subject)->toBe($subject)
        ->and($html)->toContain('MT-7KQ2XM')->toContain('[bấm]')->toContain('**đậm**')
        // the bare address is there as text: only a real link has its tag
        ->and($html)->not->toContain('<a href="https://evil.test')->not->toContain('<strong>đậm');
})->with([
    ['vi', 'Yêu cầu mua thêm ảnh AI của bạn đã xong'], ['en', 'Your request for more AI images is done'],
    ['ja', 'AI画像の追加購入の依頼が完了しました'], ['zh', '您的 AI 图片加购请求已处理完毕'],
]);

it('asks again who the asker is when the mail leaves', function (): void {
    $mail = new AiTopupDoneNotification(1, 'MT-7KQ2XM', AiTopupKind::Words, 'Xong');

    expect($mail->shouldSend(atMember(), 'mail'))->toBeTrue()->and($mail->shouldSend(atMember(2), 'mail'))->toBeFalse();
});

it('lists the requests newest first in pages, in as many statements for twenty rows as for one', function (): void {
    $staff = atStaff();
    $admin = DB::connection('pgsql_admin');
    $sent = [];
    $add = function (int $n, string $status) use ($admin, &$sent): void {
        $user = User::factory()->create();
        $ulid = (string) Str::ulid();
        $admin->table('ai_topup_requests')->insert([
            'ulid' => $ulid, 'code' => 'MT-'.strtr(str_pad((string) $n, 6, 'A', STR_PAD_LEFT), '01', 'XY'), 'site_id' => 1 + $n % 2, 'tenant_id' => 1, 'kind' => 'words', 'requested_by' => $user->id,
            'status' => $status, ...($status === 'done' ? ['handled_by' => $user->id, 'handled_at' => now(), 'closed_at' => now(), 'result' => 'Xong'] : []),
        ]);
        $sent[] = $ulid;
    };
    $statements = function (Closure $read): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $answer = $read();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$answer, $count];
    };
    $desk = app(AiTopupDesk::class);

    $add(1, 'done');
    $desk->page($staff); // the staff's own rights are read once
    [, $one] = $statements(fn (): array => $desk->page($staff, AiTopupFilter::All));
    foreach (range(2, 23) as $n) {
        $add($n, 'done');
    }
    $add(24, 'new');
    [$first, $twenty] = $statements(fn (): array => $desk->page($staff, AiTopupFilter::All));
    $second = $desk->page($staff, AiTopupFilter::All, $first['next']);

    expect($twenty)->toBeLessThanOrEqual($one)
        ->and([...array_column($first['rows'], 'ulid'), ...array_column($second['rows'], 'ulid')])->toBe(array_reverse($sent))
        ->and($first['rows'])->toHaveCount(20)->and($second['next'])->toBeNull()
        ->and($first['rows'][0])->not->toHaveKey('id')
        ->and($first['rows'][0]['customer'])->toBe('T1')->and($first['rows'][0]['site'])->toBe('A')
        ->and(array_column($desk->page($staff)['rows'], 'ulid'))->toBe([$sent[23]])
        ->and($desk->counts($staff))->toBe(['new' => 1, 'open' => 1, 'done' => 23])
        ->and($desk->page($staff, AiTopupFilter::All, 'nothing')['rows'])->toBe([]);
});

it('leads the staff\'s bell nowhere while the AI screen has no list of requests', function (string $role): void {
    $notice = (new PlatformNotification)->forceFill(['kind' => 'ai.topup_requested', 'data' => ['request' => (string) Str::ulid()]]);
    $this->actingAs(atStaff($role));

    expect(NotificationLink::for($notice))->toBeNull();
})->with(['super_admin', 'billing', 'support']);

it('leads the staff\'s bell to the request once the screen has the list, only for those who may open it', function (): void {
    [$opens, $cannot] = [atStaff('support'), atStaff('billing')];
    // the screen's own answer to «which tabs», with the list open to one of the two
    app()->bind(AiConsoleAccess::class, fn (): object => new class($opens->id)
    {
        public function __construct(private int $opens) {}

        /** @return list<string> */
        public function tabs(User $user): array
        {
            return $user->id === $this->opens ? [AiConsoleAccess::REQUESTS] : [AiConsoleAccess::OVERVIEW];
        }
    });
    $ulid = (string) Str::ulid();
    $notice = (new PlatformNotification)->forceFill(['kind' => 'ai.topup_requested', 'data' => ['request' => $ulid]]);

    $this->actingAs($opens);
    expect(NotificationLink::for($notice))->toBe(['url' => route('platform.ai.index', ['tab' => 'requests', 'yeu-cau' => $ulid], false), 'act' => 'Xem yêu cầu']);
    $this->actingAs($cannot);
    expect(NotificationLink::for($notice))->toBeNull();
});
