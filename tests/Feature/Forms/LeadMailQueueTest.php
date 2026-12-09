<?php

use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
 * The new-lead mail leaves through the queue: the visitor's request never waits on SMTP, the worker
 * re-enters the lead's own website before it reads the lead, and the mail carries a button that
 * opens that lead in the admin by its ulid.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');
    config(['services.turnstile.secret_key' => '']);

    app(Tenancy::class)->enter(1, fn () => Form::query()->create([
        'key' => 'contact',
        'name' => ['vi' => 'Liên hệ'],
        'notify_emails' => ['sales@anvinh.test'],
        'status' => 'active',
    ]));
});

function lmqSubmit(): void
{
    test()->post('http://a.test/forms/contact', [
        'name' => 'Khách A',
        'email' => 'khach-a@example.test',
        'phone' => '0900000000',
        'message' => 'Cần báo giá đồ gá',
    ])->assertRedirect()->assertSessionHas('form_success');
}

/** A queued copy of the lead mail as the worker receives it: through serialize, as the queue stores it. */
function lmqQueuedCopy(): NewLeadNotification
{
    $queued = null;
    Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job) use (&$queued): bool {
        if (! $job->notification instanceof NewLeadNotification) {
            return false;
        }
        $queued = $job->notification;

        return true;
    });

    $copy = unserialize(serialize($queued));
    expect($copy)->toBeInstanceOf(NewLeadNotification::class);

    return $copy;
}

it('queues the lead mail instead of sending it while the visitor waits', function (): void {
    Queue::fake();

    lmqSubmit();

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof NewLeadNotification
        && $job->notification->siteId === 1
        && $job->notification->recipients === ['sales@anvinh.test']
        && $job->channels === ['mail']);
    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1);
});

it('keeps what the visitor typed out of the queued job', function (): void {
    Queue::fake();

    lmqSubmit();

    Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job): bool {
        $payload = serialize($job->notification);

        return ! str_contains($payload, 'Cần báo giá')
            && ! str_contains($payload, 'khach-a@example.test')
            && ! str_contains($payload, '0900000000');
    });
});

it('writes the mail inside the lead\'s website, with a button that opens the lead by its ulid', function (): void {
    Queue::fake();
    lmqSubmit();
    $copy = lmqQueuedCopy();
    $lead = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->firstOrFail());

    [$sends, $mail] = app(Tenancy::class)->enter(1, fn (): array => [
        $copy->shouldSend(new AnonymousNotifiable, 'mail'),
        $copy->toMail(new AnonymousNotifiable),
    ]);

    $text = implode("\n", array_map(strval(...), [...$mail->introLines, ...$mail->outroLines]));
    expect($sends)->toBeTrue()
        ->and($text)->toContain('Cần báo giá đồ gá')
        ->and($mail->replyTo[0][0])->toBe('khach-a@example.test')
        ->and($mail->actionUrl)->toBe('http://a.test/admin/forms?lead='.$lead->ulid)
        ->and($mail->actionUrl)->not->toContain('lead='.$lead->id.'&')
        ->and($mail->actionUrl)->not->toEndWith('lead='.$lead->id);
});

it('sends nothing when the worker is inside another website than the lead\'s', function (): void {
    Queue::fake();
    lmqSubmit();
    $copy = lmqQueuedCopy();

    // Site 2 cannot read site 1's lead (RLS + the site scope): the mail is not sent.
    expect(app(Tenancy::class)->enter(2, fn (): bool => $copy->shouldSend(new AnonymousNotifiable, 'mail')))->toBeFalse()
        ->and($copy->middleware(new AnonymousNotifiable, 'mail'))->toHaveCount(1);
});

it('sends nothing for a lead deleted before the worker reached it', function (): void {
    Queue::fake();
    lmqSubmit();
    $copy = lmqQueuedCopy();
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->delete());

    expect(app(Tenancy::class)->enter(1, fn (): bool => $copy->shouldSend(new AnonymousNotifiable, 'mail')))->toBeFalse();
});

it('delivers the lead mail through the queue once the request has committed', function (): void {
    config(['queue.default' => 'sync']);
    Event::fake([NotificationSent::class]);

    lmqSubmit();

    Event::assertDispatched(NotificationSent::class, fn (NotificationSent $sent): bool => $sent->notification instanceof NewLeadNotification
        && $sent->channel === 'mail');
});

it('keeps the visitor\'s confirmation and the lead when the queue cannot take the mail, and logs the notice that did not leave', function (): void {
    Queue::extend('unreachable', fn (): ConnectorInterface => new class implements ConnectorInterface
    {
        public function connect(array $config): NullQueue
        {
            return new class extends NullQueue
            {
                // Through enqueueUsing, as a real queue pushes (it is where a push may wait for a commit).
                public function push($job, $data = '', $queue = null): mixed
                {
                    return $this->enqueueUsing($job, '', $queue, null, function (): never {
                        throw new RuntimeException('queue unreachable');
                    });
                }
            };
        }
    });
    config(['queue.default' => 'unreachable', 'queue.connections.unreachable' => ['driver' => 'unreachable']]);
    // Only the website's notice here: the visitor's own confirmation has its tests (LeadAcknowledgementTest).
    app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->setOff('contact', true));

    lmqSubmit();

    $logged = DB::connection('pgsql_admin')->table('mail_logs')->get(['site_id', 'kind', 'status', 'to_first']);
    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1)
        ->and($logged)->toHaveCount(1)
        ->and((int) $logged->first()->site_id)->toBe(1)
        ->and($logged->first()->kind)->toBe('lead')
        ->and($logged->first()->status)->toBe('failed')
        ->and($logged->first()->to_first)->toBe('sales@anvinh.test');
});

it('queues nothing for a lead whose request was rolled back', function (): void {
    Queue::fake();
    $form = app(Tenancy::class)->enter(1, fn () => Form::query()->where('key', 'contact')->firstOrFail());

    try {
        DB::transaction(function () use ($form): void {
            app(Tenancy::class)->enter(1, fn () => app(SubmitForm::class)->handle(
                $form,
                ['name' => 'Khách A', 'email' => 'khach-a@example.test', 'message' => 'Báo giá'],
                honeypot: null,
                turnstileToken: null,
                meta: ['ip' => '203.0.113.7', 'user_agent' => 'PestUA', 'source_url' => 'https://a.test/lien-he'],
            ));

            throw new RuntimeException('the request failed after the lead was written');
        });
    } catch (RuntimeException) {
    }

    Queue::assertNothingPushed();
    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(0);
});
