<?php

use App\Modules\Admin\Listeners\SendLeadAcknowledgement;
use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Admin\Support\Mail\MailKinds;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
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
    DB::connection('pgsql_admin')->statement('truncate site_modules restart identity cascade');
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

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

/**
 * Whether the worker sends the queued mail: its checks run as they do there, on the copy that went
 * through the queue, inside the website.
 *
 * @return list<bool>
 */
function lackWillSend(): array
{
    return array_map(function (SendQueuedNotifications $job): bool {
        $copy = unserialize(serialize($job->notification));

        return app(Tenancy::class)->enter(1, fn (): bool => $copy->shouldSend($job->notifiables->first(), 'mail'));
    }, lackQueued());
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
    Queue::fake();
    lackSubmit();
    expect(lackWillSend())->toBe([true]);

    // turned off after the form was sent: the worker checks again at send time
    app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->setOff('contact', true));

    expect(lackWillSend())->toBe([false]);
    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof NewLeadNotification);
});

it('sends one confirmation per mailbox every 10 minutes, whatever the letter case or +tag', function (): void {
    Queue::fake();

    lackSubmit();
    RateLimiter::clear('lead-submit:'.app(Tenancy::class)->enter(1, fn () => Form::query()->value('id')).'|127.0.0.1');
    lackSubmit(['email' => 'KHACH-A+2@example.test']);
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
    'a spaced domain' => ['vay tien . com', 'bạn'],
    'a full-width dot' => ['spam。com', 'bạn'],
    'a phone number' => ['Gọi 0909123456', 'bạn'],
    'symbols' => ['Lãi 0% → vay ngay!', 'bạn'],
    'too long' => [str_repeat('Ánh ', 20), 'bạn'],
    'a spaced domain with any ending' => ['spam . club', 'bạn'],
    'a letter that imitates a dot' => ['vaytienꓸcom', 'bạn'],
    'a Latin letter that imitates a dot' => ['vaytienꞏcom', 'bạn'],
    'a Latin ordinal sign' => ['spamºcom', 'bạn'],
    'a Korean letter that imitates a dot' => ['vaytienㆍcom', 'bạn'],
    'a word with a dot' => ['Mr. Bình', 'bạn'],
    'a plain name' => ['Nguyễn Văn A. Bình', 'Nguyễn Văn A. Bình'],
    'an apostrophe' => ["O'Neil Trần", "O'Neil Trần"],
    'initials' => ['Nguyễn T. Ly', 'Nguyễn T. Ly'],
    'a short last word' => ['Lê V. To', 'Lê V. To'],
    'Japanese' => ['山田 太郎', '山田 太郎'],
    'Korean' => ['김민준', '김민준'],
    'one line' => ["Khách\nA", 'Khách A'],
]);

it('greets in the page\'s language when it falls back', function (): void {
    expect(SendLeadAcknowledgement::name('http://x.test', 'en'))->toBe('there');
});

it('counts one mailbox however its address is spelled', function (string $email, string $mailbox): void {
    expect(SendLeadAcknowledgement::mailbox($email))->toBe($mailbox);
})->with([
    'case and spaces' => ['  Khach@Example.TEST ', 'khach@example.test'],
    'a +tag' => ['khach+abc@example.test', 'khach@example.test'],
    'gmail dots' => ['k.h.a.c.h+1@googlemail.com', 'khach@gmail.com'],
    'dots elsewhere kept' => ['k.hach@example.test', 'k.hach@example.test'],
]);

it('sends at most three an hour to one mailbox from the whole platform', function (): void {
    Queue::fake();

    foreach ([1, 2, 3, 4] as $n) {
        // As if each came from another website: only the platform-wide count is left in the way.
        RateLimiter::clear('lead-ack:1:'.hash('sha256', 'victim@example.test'));
        RateLimiter::clear('lead-submit:'.app(Tenancy::class)->enter(1, fn () => Form::query()->value('id')).'|127.0.0.1');
        lackSubmit(['email' => "victim+{$n}@example.test"]);
    }

    expect(lackQueued())->toHaveCount(3);
});

it('sends nothing on a website without the contacts module', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'contacts')->delete();
    app(Tenancy::class)->enter(1, fn () => in_array('contacts', app(Entitlement::class)->entitledModuleKeys(), true))
        && $this->markTestSkipped('site 1 is given contacts by its type in this seed');
    Queue::fake();

    lackSubmit();

    expect(lackWillSend())->toBe([false]);
});

it('drops a confirmation held back for more than a day and a half', function (): void {
    Queue::fake();
    lackSubmit();
    $copy = unserialize(serialize(lackQueued()[0]->notification));
    $to = lackQueued()[0]->notifiables->first();

    $this->travel(35)->hours();
    expect(app(Tenancy::class)->enter(1, fn (): bool => $copy->shouldSend($to, 'mail')))->toBeTrue();
    $this->travel(2)->hours();
    expect(app(Tenancy::class)->enter(1, fn (): bool => $copy->shouldSend($to, 'mail')))->toBeFalse();
});

it('falls back to the original wording when the template cannot be read', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->put('contact', 'vi', 'Chúng tôi đã nhận thư của {customer_name}', '<p>Lời riêng của website</p>'));
    Queue::fake();
    lackSubmit();
    $job = lackQueued()[0];
    $armed = true;
    // the read fails inside the database (as a broken table would), not only in PHP
    DB::beforeExecuting(function (string $query) use (&$armed): void {
        if ($armed && str_contains($query, 'mail_templates')) {
            $armed = false;
            DB::select('select 1 / 0');
        }
    });

    $mail = lackMail($job);

    expect($armed)->toBeFalse()
        ->and($mail)->toContain('Cảm ơn bạn đã liên hệ')
        ->and($mail)->not->toContain('Lời riêng của website');
});

it('sends at most six a day to one mailbox from the whole platform', function (): void {
    Queue::fake();

    foreach (range(1, 7) as $n) {
        // As if each came from another website, hours apart: only the day's count is left in the way.
        RateLimiter::clear('lead-ack:1:'.hash('sha256', 'victim@example.test'));
        RateLimiter::clear('lead-ack:any:'.hash('sha256', 'victim@example.test'));
        RateLimiter::clear('lead-submit:'.app(Tenancy::class)->enter(1, fn () => Form::query()->value('id')).'|127.0.0.1');
        lackSubmit(['email' => "victim+{$n}@example.test"]);
    }

    expect(lackQueued())->toHaveCount(6);
});

it('does not cap a website that sends through its own mail server', function (): void {
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'mail.platform_daily', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('email', 'config', [
        'provider' => 'other', 'method' => 'smtp_password', 'from_address' => 'info@anvinh.test',
        'smtp' => ['host' => 'smtp.anvinh.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => SecretCipher::encrypt('own')],
    ]));
    Queue::fake();

    foreach ([1, 2, 3] as $n) {
        RateLimiter::clear('lead-submit:'.app(Tenancy::class)->enter(1, fn () => Form::query()->value('id')).'|127.0.0.1');
        lackSubmit(['email' => "khach{$n}@example.test"]);
    }

    expect(lackWillSend())->toBe([true, true, true]);
});

it('sends a website no more confirmations a day than its daily mail limit', function (): void {
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'mail.platform_daily', 'value' => '2', 'created_at' => now(), 'updated_at' => now()]);
    Queue::fake();

    foreach ([1, 2, 3] as $n) {
        RateLimiter::clear('lead-submit:'.app(Tenancy::class)->enter(1, fn () => Form::query()->value('id')).'|127.0.0.1');
        lackSubmit(['email' => "khach{$n}@example.test"]);
    }

    expect(lackWillSend())->toBe([true, true, false]);
});

it('counts a mail once in the website\'s day, however often the worker tries it', function (): void {
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'mail.platform_daily', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
    Queue::fake();
    lackSubmit();
    $job = lackQueued()[0];
    $to = $job->notifiables->first();

    // A retry or a held copy starts again from the queued payload (the worker's clones never reach it):
    // two copies of the same mail, each read fresh, keep the one place the first took.
    foreach ([1, 2] as $attempt) {
        $copy = unserialize(serialize($job->notification));
        expect(app(Tenancy::class)->enter(1, fn (): bool => $copy->shouldSend($to, 'mail')))->toBeTrue();
    }
});

it('sends nothing, and keeps the lead, when the website\'s checks cannot be read', function (): void {
    Queue::fake();
    lackSubmit();
    $armed = true;
    DB::beforeExecuting(function (string $query) use (&$armed): void {
        if ($armed && str_contains($query, 'site_settings')) {
            $armed = false;
            DB::select('select 1 / 0');
        }
    });

    expect(lackWillSend())->toBe([false])
        ->and($armed)->toBeFalse()
        ->and(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1);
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
