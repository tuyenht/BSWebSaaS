<?php

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\LeadsHeldNotification;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Forms\Support\NotifyRecipients;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * The free trial emails the owner for at most `trial.form_submissions_monthly` leads a month (50 in the
 * catalog), read through Entitlement: past it a lead is kept and listed, the visitor sees the usual
 * thank-you, and only the owner's email is not sent. Counted per website, in the website's time zone, the
 * Trash included and spam left out. Every other plan, and a website holding its own value, keeps emailing.
 *
 * And the trial's lead emails go only to verified emails of the website's members, checked again when the
 * email is sent: addresses a form stored before that rule get nothing, and the plan is read at send time.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');
    $admin->table('site_features')->where('feature_key', 'trial.form_submissions_monthly')->delete();
    config(['services.turnstile.secret_key' => '']);

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => Form::query()->create([
            'key' => 'contact',
            'name' => ['vi' => 'Liên hệ'],
            'notify_emails' => ['sales@anvinh.test'],
            'status' => 'active',
        ]));
    }
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'trial.form_submissions_monthly')->delete();
    deleteAllPlans();
});

/** Website $site alone on a plan of its own, the free one (the trial) or a paid one, with its monthly lead limit when given. */
function tlmPlan(int $site, ?int $limit, bool $free = true): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'tlm-'.strtolower((string) Str::ulid()), 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($limit !== null) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.form_submissions_monthly', 'value' => json_encode($limit)]);
    }
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
}

/** $n leads already received by website $site at $at, with $attributes on each. */
function tlmLeads(int $site, int $n, DateTimeInterface $at, array $attributes = []): void
{
    app(Tenancy::class)->enter($site, function () use ($n, $at, $attributes): void {
        $form = Form::query()->firstOrFail();
        for ($i = 0; $i < $n; $i++) {
            FormSubmission::query()->create([
                'form_id' => $form->id, 'data' => ['message' => 'x'], 'name' => "Khách {$i}", 'status' => 'new',
                'created_at' => $at, 'updated_at' => $at, ...$attributes,
            ]);
        }
    });
}

/** A visitor sends website $host's contact form: it always ends with the usual thank-you. */
function tlmPost(string $host = 'a.test'): void
{
    test()->post("http://{$host}/forms/contact", [
        'name' => 'Khách A',
        'email' => 'khach-a@example.test',
        'phone' => '0900000000',
        'message' => 'Cần báo giá đồ gá',
    ])->assertRedirect()->assertSessionHas('form_success')->assertSessionHasNoErrors();
}

/** How many owner emails for a new lead were queued for website $site. */
function tlmMails(int $site = 1): int
{
    return Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof NewLeadNotification
        && $job->notification->siteId === $site)->count();
}

function tlmLeadCount(int $site): int
{
    return app(Tenancy::class)->enter($site, fn (): int => FormSubmission::query()->count());
}

function tlmUsedUp(int $site): bool
{
    return app(Tenancy::class)->enter($site, fn (): bool => app(TrialLeadMails::class)->usedUp());
}

/** An account with a role on website $site, its email verified or not. */
function tlmMember(int $site, bool $verified = true): User
{
    $user = $verified ? User::factory()->create() : User::factory()->unverified()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));

    return $user->fresh();
}

/** Writes website 1's form addresses as stored before the trial rule (no check on the way in). */
function tlmStoreAddresses(array $emails): void
{
    app(Tenancy::class)->enter(1, fn () => Form::query()->update(['notify_emails' => json_encode($emails)]));
}

it('emails the owner for the trial\'s leads up to the month\'s limit, then keeps the leads without the email', function (): void {
    Queue::fake();
    tlmPlan(1, 2);
    tlmLeads(1, 1, now());
    expect(tlmUsedUp(1))->toBeFalse();

    tlmPost(); // the second lead this month: emailed
    expect(tlmMails())->toBe(1)->and(tlmUsedUp(1))->toBeTrue();

    tlmPost(); // the third: kept, the visitor thanked as usual, no email
    tlmPost();
    expect(tlmMails())->toBe(1)
        ->and(tlmLeadCount(1))->toBe(4)
        ->and(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->where('status', 'new')->where('is_spam', false)->count()))->toBe(4);
});

it('emails the trial\'s 50th lead of the month and keeps the 51st without its email', function (): void {
    Queue::fake();
    tlmPlan(1, 50);
    // 49 leads received earlier this month, written in one statement
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        insert into form_submissions (site_id, ulid, form_id, name, status, created_at, updated_at)
        select f.site_id, lpad(f.site_id::text || 'm' || g::text, 26, '0'), f.id, 'Khách ' || g, 'new', ?, ?
        from forms f cross join generate_series(1, 49) g where f.site_id = 1
    SQL, [now(), now()]);
    expect(tlmUsedUp(1))->toBeFalse();

    tlmPost(); // the 50th: emailed
    expect(tlmMails())->toBe(1)->and(tlmUsedUp(1))->toBeTrue();

    tlmPost(); // the 51st: kept, not emailed
    expect(tlmMails())->toBe(1)->and(tlmLeadCount(1))->toBe(51);
});

it('keeps every lead and emails none with a negative limit', function (): void {
    Queue::fake();
    tlmPlan(1, -5);
    expect(tlmUsedUp(1))->toBeTrue();

    tlmPost();
    expect(tlmMails())->toBe(0)->and(tlmLeadCount(1))->toBe(1);
});

it('counts a lead at the month\'s last second in that month, and starts afresh at the next month\'s first', function (): void {
    Queue::fake();
    tlmPlan(1, 2);
    // a lead already stamped at December's first second (Hồ Chí Minh) is December's, never November's
    tlmLeads(1, 1, CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Ho_Chi_Minh')->utc());

    $this->travelTo(CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Ho_Chi_Minh'));
    tlmPost(); // November's first two: emailed
    tlmPost();
    expect(tlmMails())->toBe(2);
    tlmPost(); // November's third, at its last second: past the limit
    expect(tlmMails())->toBe(2);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Ho_Chi_Minh'));
    tlmPost(); // December's second (the stamped one first): emailed, November's three left behind
    expect(tlmMails())->toBe(3);
    tlmPost();
    expect(tlmMails())->toBe(3);
});

it('counts each website\'s leads apart', function (): void {
    Queue::fake();
    tlmPlan(1, 1);
    tlmPlan(2, 1);
    tlmLeads(2, 5, now());
    expect(tlmUsedUp(2))->toBeTrue()->and(tlmUsedUp(1))->toBeFalse();

    tlmPost('a.test');
    tlmPost('b.test');
    expect(tlmMails(1))->toBe(1)->and(tlmMails(2))->toBe(0);

    tlmPost('a.test');
    expect(tlmMails(1))->toBe(1)->and(tlmLeadCount(1))->toBe(2)->and(tlmLeadCount(2))->toBe(6);
});

it('keeps emailing on a paid plan and for a website holding its own value', function (): void {
    Queue::fake();
    tlmPlan(1, null, free: false); // the registry default: no cap
    tlmLeads(1, 3, now());
    tlmPost();
    expect(tlmMails(1))->toBe(1)->and(tlmUsedUp(1))->toBeFalse();

    // a trial website kept at no cap (staff, or billing:keep-existing-features) wins over its plan's 1
    tlmPlan(2, 1);
    DB::connection('pgsql_admin')->table('site_features')->insert([
        'site_id' => 2, 'feature_key' => 'trial.form_submissions_monthly', 'value' => json_encode(FeatureRegistry::LIMIT_MAX),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    tlmLeads(2, 3, now());
    tlmPost('b.test');
    expect(tlmMails(2))->toBe(1)->and(tlmUsedUp(2))->toBeFalse();
});

it('keeps every lead and emails none with a limit of 0', function (): void {
    Queue::fake();
    tlmPlan(1, 0);
    expect(tlmUsedUp(1))->toBeTrue();

    tlmPost();
    expect(tlmMails())->toBe(0)->and(tlmLeadCount(1))->toBe(1);
});

it('counts the month in the website\'s time zone', function (): void {
    Queue::fake();
    tlmPlan(1, 1);
    // 00:30 on 1 December in Hồ Chí Minh (the default zone) is still 30 November in UTC
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:30', 'Asia/Ho_Chi_Minh'));
    tlmLeads(1, 1, CarbonImmutable::parse('2026-11-30 23:30', 'Asia/Ho_Chi_Minh')->utc());

    tlmPost(); // November's lead is last month's: this one is emailed
    expect(tlmMails())->toBe(1);

    tlmPost(); // December's first lead used the month's one email
    expect(tlmMails())->toBe(1);
});

it('counts leads moved to the Trash and leaves spam out', function (): void {
    Queue::fake();
    tlmPlan(1, 2);
    tlmLeads(1, 1, now(), ['deleted_at' => now()]);
    tlmLeads(1, 4, now(), ['status' => 'spam', 'is_spam' => true]);
    tlmLeads(1, 3, now()->subMonthsNoOverflow(2)); // an earlier month

    tlmPost(); // one counted lead before it (the trashed one): emailed
    expect(tlmMails())->toBe(1);

    tlmPost(); // two before it: not emailed
    expect(tlmMails())->toBe(1);
});

it('sends a trial website\'s lead email only to verified emails of its members, whatever the form stored', function (): void {
    config(['queue.default' => 'sync']);
    Event::fake([NotificationSent::class]);
    tlmPlan(1, null);
    $member = tlmMember(1);
    $unverified = tlmMember(1, verified: false);
    $otherSite = tlmMember(2);
    tlmStoreAddresses(['khach.la@example.test', $unverified->email, strtoupper($member->email), $otherSite->email]);

    tlmPost();

    $sent = Event::dispatched(NotificationSent::class, fn (NotificationSent $sent): bool => $sent->notification instanceof NewLeadNotification);
    expect($sent)->toHaveCount(1)
        ->and($sent->first()[0]->notifiable)->toBeInstanceOf(AnonymousNotifiable::class)
        ->and($sent->first()[0]->notifiable->routes['mail'])->toBe([strtoupper($member->email)]);
});

it('sends no lead email when none of a trial website\'s stored addresses is a verified member\'s', function (): void {
    config(['queue.default' => 'sync']);
    Event::fake([NotificationSent::class]);
    tlmPlan(1, null);
    tlmStoreAddresses(['khach.la@example.test']);

    tlmPost();

    Event::assertNotDispatched(NotificationSent::class, fn (NotificationSent $sent): bool => $sent->notification instanceof NewLeadNotification);
    expect(tlmLeadCount(1))->toBe(1);
});

it('keeps every stored address on a paid plan', function (): void {
    config(['queue.default' => 'sync']);
    Event::fake([NotificationSent::class]);
    tlmPlan(1, null, free: false);
    tlmStoreAddresses(['khach.la@example.test', 'ban-hang@example.test']);

    tlmPost();

    Event::assertDispatched(NotificationSent::class, fn (NotificationSent $sent): bool => $sent->notification instanceof NewLeadNotification
        && $sent->notifiable->routes['mail'] === ['khach.la@example.test', 'ban-hang@example.test']);
});

it('reads the plan when the queued email is sent, not when the lead came in', function (): void {
    Queue::fake();
    tlmPlan(1, null, free: false);
    $member = tlmMember(1);
    tlmStoreAddresses(['khach.la@example.test', $member->email]);
    tlmPost();

    $queued = null;
    Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job) use (&$queued): bool {
        if (! $job->notification instanceof NewLeadNotification) {
            return false;
        }
        $queued = $job->notification;

        return true;
    });
    $copy = unserialize(serialize($queued));
    expect($copy->recipients)->toBe(['khach.la@example.test', $member->email]);

    // the website moved to the trial before the worker reached the email
    tlmPlan(1, null);
    $to = (new AnonymousNotifiable)->route('mail', $copy->recipients);
    expect(app(Tenancy::class)->enter(1, fn (): bool => $copy->shouldSend($to, 'mail')))->toBeTrue()
        ->and($to->routes['mail'])->toBe([$member->email]);
});

it('narrows the trial\'s lead email in the queue worker, inside the website its job re-enters', function (): void {
    Queue::fake();
    Event::fake([NotificationSent::class]); // before the first notice: the notification sender keeps the dispatcher it starts with
    tlmPlan(1, null, free: false);
    $member = tlmMember(1);
    tlmStoreAddresses(['khach.la@example.test', $member->email]);
    tlmPost();
    $job = Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof NewLeadNotification)->first();
    expect($job)->toBeInstanceOf(SendQueuedNotifications::class);

    // the website moved to the trial before the worker reached the email
    tlmPlan(1, null);
    expect(app(CurrentSite::class)->hasId())->toBeFalse();
    // a worker's run: the job serialized, read back by CallQueuedHandler and run through its middleware
    // (WithinSite), from outside any website
    $worker = new SyncQueue;
    $worker->setContainer(app());
    $worker->setConnectionName('sync');
    $worker->push($job);

    $sent = Event::dispatched(NotificationSent::class, fn (NotificationSent $sent): bool => $sent->notification instanceof NewLeadNotification);
    expect($sent)->toHaveCount(1)->and($sent->first()[0]->notifiable->routes['mail'])->toBe([$member->email]);
    expect(app(CurrentSite::class)->hasId())->toBeFalse();
});

it('records a trial website\'s failed lead email only for the addresses it was going to', function (): void {
    tlmPlan(1, null);
    $member = tlmMember(1);
    tlmLeads(1, 1, now());
    $notices = app(Tenancy::class)->enter(1, function () use ($member): array {
        $lead = FormSubmission::query()->firstOrFail();
        $form = Form::query()->firstOrFail();
        $to = ['khach.la@example.test', $member->email];

        return [
            (new NewLeadNotification($lead, $form))->forCurrentSite($to),
            (new LeadsHeldNotification('http://a.test/admin/forms'))->forCurrentSite($to),
            (new NewLeadNotification($lead, $form))->forCurrentSite(['khach.la@example.test']), // was going to nobody
        ];
    });
    $logged = fn () => DB::connection('pgsql_admin')->table('mail_logs')->where('site_id', 1)->orderBy('id')
        ->get(['to_first', 'recipient_count'])->map(fn (object $row): array => [$row->to_first, (int) $row->recipient_count])->all();

    // failed for good: the worker calls failed() outside the website
    foreach ($notices as $notice) {
        $notice->failed(new RuntimeException('SMTP refused'));
    }
    expect($logged())->toBe([[$member->email, 1], [$member->email, 1]]);

    // a paid plan's mail was going to every stored address
    tlmPlan(1, null, free: false);
    $notices[0]->failed(new RuntimeException('SMTP refused'));
    expect($logged()[2] ?? null)->toBe(['khach.la@example.test', 2]);
});

it('sends the hour\'s held-leads email of a trial website only to its verified members', function (): void {
    tlmPlan(1, null);
    $member = tlmMember(1);

    [$sends, $to, $none] = app(Tenancy::class)->enter(1, function () use ($member): array {
        $notice = (new LeadsHeldNotification('http://a.test/admin/forms'))->forCurrentSite(['khach.la@example.test', $member->email]);
        $to = (new AnonymousNotifiable)->route('mail', ['khach.la@example.test', $member->email]);
        $nobody = (new AnonymousNotifiable)->route('mail', ['khach.la@example.test']);

        return [$notice->shouldSend($to, 'mail'), $to, $notice->shouldSend($nobody, 'mail')];
    });

    expect($sends)->toBeTrue()->and($to->routes['mail'])->toBe([$member->email])->and($none)->toBeFalse();

    tlmPlan(1, null, free: false);
    $paid = (new AnonymousNotifiable)->route('mail', ['khach.la@example.test']);
    expect(app(Tenancy::class)->enter(1, fn (): bool => (new LeadsHeldNotification('http://a.test/admin/forms'))->forCurrentSite(['khach.la@example.test'])->shouldSend($paid, 'mail')))->toBeTrue()
        ->and($paid->routes['mail'])->toBe(['khach.la@example.test']);
});

it('sends a trial website past its month\'s lead emails no held-leads email either, and one still under it the usual one', function (): void {
    Queue::fake();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 1]);
    tlmPlan(1, 1); // website 1: its one lead email of the month goes to the hour's first lead
    tlmPlan(2, 5); // website 2: room left this month
    $owner = User::factory()->create(['email' => 'sales@anvinh.test']); // the address both forms mail
    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => grantRole($owner, 'admin', ['forms.view', 'forms.manage']));
    }
    $held = fn (int $site): int => Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof LeadsHeldNotification
        && $job->notification->siteId === $site)->count();

    tlmPost();
    tlmPost(); // past the hour's ceiling, and past the month's lead emails: kept, no digest
    expect(tlmMails())->toBe(1)->and($held(1))->toBe(0)->and(tlmLeadCount(1))->toBe(2);

    // the refused hour keeps its mark 5 minutes only: upgraded within the hour, the digest comes back soon
    tlmPlan(1, 10);
    $this->travel(6)->minutes();
    tlmPost();
    expect($held(1))->toBe(1)->and(tlmLeadCount(1))->toBe(3);

    tlmPost('b.test');
    tlmPost('b.test'); // past the hour's ceiling only: the hour's digest, as before
    expect(tlmMails(2))->toBe(1)->and($held(2))->toBe(1)->and(tlmLeadCount(2))->toBe(2);
});

it('rings the bell once an hour for a trial\'s held leads when their email would reach nobody', function (int $limit, bool $toMember, int $rings): void {
    Queue::fake();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 1]);
    tlmPlan(1, $limit);
    $reader = tlmMember(1);
    if ($toMember) {
        tlmStoreAddresses([$reader->email]);
    }
    $bells = fn (): int => DB::connection('pgsql_admin')->table('site_notifications')->where('site_id', 1)->where('kind', 'lead.new')->where('user_id', $reader->id)->count();

    tlmPost();
    $before = $bells();
    tlmPost(); // held
    expect($bells())->toBe($before + $rings)
        ->and(app(Tenancy::class)->enter(1, fn (): int => FormSubmission::query()->where('is_held', true)->count()))->toBe(1);

    tlmPost();
    $this->travel(6)->minutes(); // a refused digest's mark is gone, the bell's is not
    tlmPost();
    expect($bells())->toBe($before + $rings);
})->with([
    'the month\'s lead emails used up' => [1, false, 1],
    'no address of a member' => [10, false, 1],
    'a member gets the email' => [10, true, 0],
]);

it('counts a released lead in the month it came in, and a held one in none', function (): void {
    tlmPlan(1, 1);
    tlmLeads(1, 1, now(), ['status' => 'spam', 'is_spam' => true, 'is_held' => true]);
    expect(tlmUsedUp(1))->toBeFalse();

    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->update(['status' => 'new', 'is_spam' => false, 'is_held' => false]));
    expect(tlmUsedUp(1))->toBeTrue();
});

it('rings the bell for a held lead though one that was not held found first that the email reaches nobody', function (): void {
    Queue::fake();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 2, 'forms.lead_ceilings.owner_mails_per_site_per_hour' => 1]);
    tlmPlan(1, 10); // emails left, to an address of no member
    $reader = tlmMember(1);
    $bells = fn (): int => DB::connection('pgsql_admin')->table('site_notifications')->where('site_id', 1)->where('kind', 'lead.new')->where('user_id', $reader->id)->count();

    tlmPost();
    tlmPost(); // past the hour's emails only: in the inbox, with its own bell
    $before = $bells();
    tlmPost(); // held
    tlmPost();
    expect($bells())->toBe($before + 1)
        ->and(app(Tenancy::class)->enter(1, fn (): int => FormSubmission::query()->where('is_held', true)->count()))->toBe(2);

    // an address verified meanwhile: the digest comes once the 5 minutes are over
    tlmStoreAddresses([$reader->email]);
    $this->travel(6)->minutes();
    tlmPost();
    expect(Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof LeadsHeldNotification))->toHaveCount(1);
});

it('sends nothing from a lead notice of no website, and checks one sent at once inside its own', function (): void {
    tlmPlan(1, null, free: false); // a paid plan would send to every address
    $lead = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->create([
        'form_id' => Form::query()->value('id'), 'data' => ['message' => 'x'], 'name' => 'Khách', 'status' => 'new',
    ]));
    $form = app(Tenancy::class)->enter(1, fn () => Form::query()->firstOrFail());
    expect(app(CurrentSite::class)->hasId())->toBeFalse();

    // no website at all: the plan cannot be read, so nothing is sent
    $to = (new AnonymousNotifiable)->route('mail', ['sales@anvinh.test']);
    expect(app(NotifyRecipients::class)->narrow($to))->toBeFalse()
        ->and((new NewLeadNotification($lead, $form, 0, 'http://a.test/admin/forms'))->forCurrentSite(['sales@anvinh.test'])->shouldSend($to, 'mail'))->toBeFalse()
        ->and((new LeadsHeldNotification('http://a.test/admin/forms'))->forCurrentSite(['sales@anvinh.test'])->shouldSend($to, 'mail'))->toBeFalse()
        ->and($to->routes['mail'])->toBe(['sales@anvinh.test']);

    // a notice built in website 1 (on the trial now) and sent at once, after the website was left: checked in it
    tlmPlan(1, null);
    $member = tlmMember(1);
    $notices = app(Tenancy::class)->enter(1, fn (): array => [
        (new NewLeadNotification($lead, $form, 0, 'http://a.test/admin/forms'))->forCurrentSite(['khach.la@example.test', $member->email]),
        (new LeadsHeldNotification('http://a.test/admin/forms'))->forCurrentSite(['khach.la@example.test', $member->email]),
    ]);
    foreach ($notices as $notice) {
        $to = (new AnonymousNotifiable)->route('mail', ['khach.la@example.test', $member->email]);
        expect($notice->shouldSend($to, 'mail'))->toBeTrue()
            ->and($to->routes['mail'])->toBe([$member->email])
            ->and(app(CurrentSite::class)->hasId())->toBeFalse();

        // checked with another website current, or inside a transaction someone else opened: nothing is sent
        $other = (new AnonymousNotifiable)->route('mail', [$member->email]);
        expect(app(Tenancy::class)->enter(2, fn (): bool => $notice->shouldSend($other, 'mail')))->toBeFalse()
            ->and(DB::transaction(fn (): bool => $notice->shouldSend($other, 'mail')))->toBeFalse();
    }
});

it('counts on the leads indexes that lead with the website, never past the limit', function (): void {
    tlmPlan(1, 50);
    $admin = DB::connection('pgsql_admin');
    // 2,000 leads on each website, one an hour back from 1 December (UTC); 1 in 33 spam, 1 in 40 in the Trash
    $admin->statement(<<<'SQL'
        insert into form_submissions (site_id, ulid, form_id, name, status, created_at, updated_at, deleted_at)
        select f.site_id, lpad(f.site_id::text || 't' || g::text, 26, '0'), f.id, 'Khách ' || g,
               case when g % 33 = 0 then 'spam' when g % 2 = 0 then 'read' else 'new' end,
               timestamptz '2026-12-01 00:00:00+00' - g * interval '1 hour',
               timestamptz '2026-12-01 00:00:00+00' - g * interval '1 hour',
               case when g % 40 = 0 then timestamptz '2026-12-01 12:00:00+00' end
        from forms f cross join generate_series(1, 2000) g
    SQL);
    $admin->statement('analyze form_submissions');
    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', 'UTC'));

    app(Tenancy::class)->enter(1, function (): void {
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent): void {
            if (str_contains($query->sql, 'form_submissions')) {
                $sent[] = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
            }
        });
        // December in Hồ Chí Minh began 7 hours before it did in UTC: 7 leads this month, none in the Trash
        expect(app(TrialLeadMails::class)->usedUp())->toBeFalse();

        expect($sent)->toHaveCount(2); // the kept leads, then the trashed ones
        foreach ($sent as $i => $statement) {
            expect($statement['sql'])->toContain('limit')->toContain('"form_submissions"."site_id" = ?');
            $plan = DB::transaction(function () use ($statement): array {
                DB::statement('SET LOCAL enable_seqscan = off');

                return json_decode((string) array_values((array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$statement['sql'], $statement['bindings']))[0], true)[0]['Plan'];
            });
            $seq = [];
            $scans = [];
            $walk = function (array $node) use (&$walk, &$seq, &$scans): void {
                if ($node['Node Type'] === 'Seq Scan') {
                    $seq[] = $node;
                }
                if (isset($node['Index Name'])) {
                    $scans[] = [(string) $node['Index Name'], (string) ($node['Index Cond'] ?? '')];
                }
                foreach ($node['Plans'] ?? [] as $child) {
                    $walk($child);
                }
            };
            $walk($plan);

            expect($seq)->toBe([])->and($scans)->not->toBe([]);
            foreach ($scans as [$index, $condition]) {
                expect($index)->toBeIn([ // every leads index, each led by site_id
                    'form_submissions_kept_status_created_idx', 'form_submissions_kept_created_idx', 'form_submissions_trash_idx',
                    'form_submissions_live_created_idx', 'form_submissions_status_created_idx',
                ])
                    // the website, and the month from its first moment in Hồ Chí Minh, read as an index range
                    ->and($condition)->toContain('site_id = ')->toContain("'2026-11-30 17:00:00+00'");
                if ($i === 0) { // the kept leads' scan ends the range before January's first moment in Hồ Chí Minh
                    expect($condition)->toContain("'2026-12-31 17:00:00+00'");
                }
            }
        }
    });
});
