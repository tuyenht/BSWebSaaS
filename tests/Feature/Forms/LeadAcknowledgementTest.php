<?php

use App\Modules\Admin\Listeners\SendLeadAcknowledgement;
use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Admin\Support\Mail\MailKinds;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

/*
 * A visitor who sends a form gets «Xác nhận đã nhận liên hệ» (mail template `contact`): queued, in the
 * page's language, in the website's wording, carrying nothing they wrote but a short name. A website
 * that turned the template off sends nothing, and one address gets at most one every 10 minutes.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs, mail_templates, platform_mail_templates restart identity cascade');
    config(['services.turnstile.secret_key' => '']);

    app(Tenancy::class)->enter(1, fn () => Form::query()->create([
        'key' => 'contact',
        'name' => ['vi' => 'Liên hệ'],
        'notify_emails' => ['sales@anvinh.test'],
        'status' => 'active',
    ]));
});

/**
 * @param  array<string, string>  $override
 */
function lackSubmit(array $override = []): void
{
    test()->post('http://a.test/forms/contact', [
        'name' => 'Khách A',
        'email' => 'khach-a@example.test',
        'phone' => '0900000000',
        'message' => 'Cần báo giá đồ gá',
        ...$override,
    ])->assertRedirect()->assertSessionHas('form_success');
}

/** @return list<SendQueuedNotifications> */
function lackQueued(): array
{
    return Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof LeadAcknowledgementNotification)->values()->all();
}

/** The queued mail as the worker writes it: through serialize, inside the website, in its own language. */
function lackMail(SendQueuedNotifications $job): string
{
    $copy = unserialize(serialize($job->notification));
    expect($copy)->toBeInstanceOf(LeadAcknowledgementNotification::class);

    return app(Tenancy::class)->enter(1, function () use ($copy, $job): string {
        $previous = app()->getLocale();
        app()->setLocale(is_string($copy->locale) ? $copy->locale : $previous);
        try {
            $mail = $copy->toMail($job->notifiables->first());

            return $mail->subject."\n".(string) $mail->render();
        } finally {
            app()->setLocale($previous);
        }
    });
}

it('queues the confirmation to the visitor\'s address, for the website the lead came in on', function (): void {
    Queue::fake();

    lackSubmit();

    $jobs = lackQueued();
    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->notification->tenantSiteId)->toBe(1)
        ->and($jobs[0]->channels)->toBe(['mail'])
        ->and($jobs[0]->notifiables->first())->toBeInstanceOf(AnonymousNotifiable::class)
        ->and($jobs[0]->notifiables->first()->routes['mail'])->toBe('khach-a@example.test')
        ->and(MailKinds::of(LeadAcknowledgementNotification::class))->toBe('lead_ack')
        ->and(in_array('lead_ack', MailKinds::HOLDABLE, true))->toBeTrue();
    // The website's own notice still goes to its people.
    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof NewLeadNotification);
});

it('writes the board\'s wording in the page\'s language and never repeats what the visitor wrote', function (): void {
    Queue::fake();

    lackSubmit();

    $mail = lackMail(lackQueued()[0]);
    expect($mail)->toContain('Khách A')
        ->and($mail)->toContain('Cảm ơn bạn đã liên hệ')
        ->and($mail)->not->toContain('Cần báo giá đồ gá')
        ->and($mail)->not->toContain('0900000000');
});

it('writes in the language of the page the form was sent from', function (): void {
    Queue::fake();

    app(Tenancy::class)->enter(1, function (): void {
        $lead = FormSubmission::query()->create(['form_id' => Form::query()->value('id'), 'data' => [], 'name' => 'Ann', 'email' => 'ann@example.test', 'status' => 'new', 'is_spam' => false]);
        event(new LeadReceived($lead, 'ann@example.test', 'en'));
    });

    $jobs = lackQueued();
    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->notification->locale)->toBe('en')
        ->and(lackMail($jobs[0]))->toContain('Thanks for contacting')
        ->and(lackMail($jobs[0]))->toContain('Ann');
});

it('uses the website\'s own wording of the template', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->put('contact', 'vi', 'Chúng tôi đã nhận thư của {customer_name}', '<p>Chào {customer_name}, An Vinh gọi lại ngay.</p>'));
    Queue::fake();

    lackSubmit();

    expect(lackMail(lackQueued()[0]))->toContain('Chúng tôi đã nhận thư của Khách A')
        ->and(lackMail(lackQueued()[0]))->toContain('An Vinh gọi lại ngay');
});

it('sends nothing when the website turned the template off', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->setOff('contact', true));
    Queue::fake();

    lackSubmit();

    expect(lackQueued())->toBe([]);
    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof NewLeadNotification);
});

it('sends one confirmation per address every 10 minutes, whatever the letter case', function (): void {
    Queue::fake();

    lackSubmit();
    RateLimiter::clear('lead-submit:'.app(Tenancy::class)->enter(1, fn () => Form::query()->value('id')).'|127.0.0.1');
    lackSubmit(['email' => 'KHACH-A@example.test']);
    lackSubmit(['email' => 'khach-b@example.test']);

    $to = array_map(fn (SendQueuedNotifications $job): string => $job->notifiables->first()->routes['mail'], lackQueued());
    expect($to)->toBe(['khach-a@example.test', 'khach-b@example.test'])
        ->and(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(3);
});

it('sends nothing for a lead caught by the honeypot', function (): void {
    Queue::fake();

    test()->post('http://a.test/forms/contact', [
        'name' => 'Bot', 'email' => 'victim@example.test', 'message' => 'x', 'company_website' => 'https://spam.test',
    ])->assertRedirect();

    expect(lackQueued())->toBe([]);
});

it('sends nothing for a lead without an email address', function (): void {
    Queue::fake();

    lackSubmit(['email' => '']);

    expect(lackQueued())->toBe([]);
});

it('greets with a plain word when the name reads like an address', function (string $name, string $expected): void {
    expect(SendLeadAcknowledgement::name($name, 'vi'))->toBe($expected);
})->with([
    'a link' => ['Xem https://spam.test ngay', 'bạn'],
    'a domain' => ['vay-tien.example nhanh', 'bạn'],
    'an email' => ['me@spam.test', 'bạn'],
    'empty' => ['   ', 'bạn'],
    'a plain name' => ['Nguyễn Văn A. Bình', 'Nguyễn Văn A. Bình'],
    'one line' => ["Khách\nA", 'Khách A'],
]);

it('cuts a long name to 60 characters', function (): void {
    expect(mb_strlen(SendLeadAcknowledgement::name(str_repeat('Ánh ', 40), 'vi')))->toBeLessThanOrEqual(60);
});

it('keeps the lead and logs the confirmation that could not be queued', function (): void {
    Queue::extend('unreachable', fn (): ConnectorInterface => new class implements ConnectorInterface
    {
        public function connect(array $config): NullQueue
        {
            return new class extends NullQueue
            {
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

    lackSubmit();

    $kinds = DB::connection('pgsql_admin')->table('mail_logs')->where('status', 'failed')->orderBy('id')->pluck('kind')->all();
    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1)
        ->and($kinds)->toContain('lead_ack');
});
