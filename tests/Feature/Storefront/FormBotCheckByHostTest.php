<?php

use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\LeadsHeldNotification;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Permission;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\TurnstileVerifier;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/*
 * The lead form's bot check follows the host it is posted to. A host the platform's Turnstile
 * widget serves (a platform base domain or a name under it) asks for a Turnstile token solved on
 * that very host; any other host (a customer's own domain, which never passes through our
 * Cloudflare) asks for none, so a real visitor's lead there is never filed as spam. Every host
 * refuses a post sent from another website, counts tries per /64 (failed ones strictly, every one
 * under a higher bound), and has two ceilings per website: submissions per hour, counting only posts
 * that passed the bot check, and owner emails per hour (past that, the lead is kept and only the
 * email is held back).
 *
 * In these tests the sites are a.test and b.test. With the platform base `platform.test` they are
 * customer domains; with the base set to `test` they are hosts the widget serves.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Notification::fake();
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']);

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => Form::query()->create([
            'key' => 'contact',
            'name' => ['vi' => 'Liên hệ'],
            'notify_emails' => ['sales@site'.$site.'.test'],
            'status' => 'active',
        ]));
    }
});

/**
 * @param  array<string, string>  $extra
 * @param  array<string, string>  $headers
 */
function botSend(string $host = 'a.test', array $extra = [], array $headers = [], string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders($headers)
        ->from('http://'.$host.'/lien-he')
        ->post('http://'.$host.'/forms/contact', [
            'name' => 'Khách thật',
            'email' => 'khach@example.test',
            'message' => 'Cần báo giá',
            ...$extra,
        ]);
}

function botLeads(int $site = 1): Collection
{
    return app(Tenancy::class)->enter($site, fn () => FormSubmission::query()->orderBy('id')->get(['id', 'status', 'is_spam'])->map(
        fn (FormSubmission $lead): array => ['status' => $lead->status, 'is_spam' => $lead->is_spam],
    ));
}

/** The platform's widget serves every *.test host. */
function onWidgetHosts(): void
{
    config(['tenancy.base_domains' => ['test'], 'tenancy.primary_base' => 'test']);
}

// --- Turnstile by host ------------------------------------------------------------------------------

it('takes a lead on a customer domain without a token, files it as new and mails the owner', function (): void {
    Http::fake();

    botSend()->assertSessionHasNoErrors()->assertSessionHas('form_success');

    expect(botLeads()->all())->toBe([['status' => 'new', 'is_spam' => false]]);
    Notification::assertSentOnDemand(NewLeadNotification::class);
    Http::assertNothingSent(); // no call to Cloudflare for a host its widget does not serve
});

it('still files a honeypot hit on a customer domain as spam', function (): void {
    botSend(extra: ['company_website' => 'https://bot.example']);

    expect(botLeads()->all())->toBe([['status' => 'spam', 'is_spam' => true]]);
    Notification::assertNothingSent();
});

it('asks for a token on a host the widget serves', function (): void {
    onWidgetHosts();
    Http::fake();

    botSend(); // no token

    expect(botLeads()->all())->toBe([['status' => 'spam', 'is_spam' => true]]);
    Notification::assertNothingSent();
});

it('takes a token solved on the same host, and refuses one solved on another host', function (string $solvedOn, string $status): void {
    onWidgetHosts();
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => $solvedOn])]);

    botSend(extra: ['cf-turnstile-response' => 'a-token']);

    expect(botLeads()->first()['status'])->toBe($status);
    Http::assertSent(fn (HttpRequest $request): bool => $request['response'] === 'a-token');
})->with([
    'same host' => ['a.test', 'new'],
    'same host in capitals' => ['A.TEST', 'new'],
    'another site of the platform' => ['b.test', 'spam'],
]);

// --- Posts from another website ---------------------------------------------------------------------

it('refuses a post sent from another website and gives the form back with what was typed', function (array $headers): void {
    $response = botSend(headers: $headers);

    $response->assertRedirect()->assertSessionHasErrors(['form' => __('forms.cross_site')])
        ->assertSessionHasInput('name', 'Khách thật')->assertSessionHasInput('message', 'Cần báo giá');
    // never back to the other website
    expect($response->headers->get('Location'))->toStartWith('http://a.test/');
    expect(botLeads()->all())->toBe([]);
    Notification::assertNothingSent();
})->with([
    'Sec-Fetch-Site cross-site' => [['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://evil.example/x']],
    'a foreign Origin' => [['Origin' => 'https://evil.example', 'Referer' => 'https://evil.example/x']],
    'a look-alike Origin' => [['Origin' => 'http://a.test.evil.example']],
    'another site of the platform' => [['Origin' => 'http://b.test', 'Sec-Fetch-Site' => 'same-site']],
    'same-site with an opaque Origin (a sibling page that hides itself)' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'null']],
    'same-site with no Origin' => [['Sec-Fetch-Site' => 'same-site']],
]);

it('takes a post from the page itself, and one from a browser that sends neither header', function (array $headers): void {
    botSend(headers: $headers)->assertSessionHasNoErrors()->assertSessionHas('form_success');

    expect(botLeads()->all())->toBe([['status' => 'new', 'is_spam' => false]]);
})->with([
    'same origin' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'http://a.test']],
    'Origin with a port' => [['Origin' => 'https://a.test:443']],
    'no header at all' => [[]],
    'an opaque Origin (privacy setting, sandboxed page)' => [['Origin' => 'null']],
    'typed into the address bar' => [['Sec-Fetch-Site' => 'none']],
    'same-site from this very host' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'http://a.test']],
]);

it('takes a same-site post whose Origin is another of this website\'s own domains', function (): void {
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'www.a.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    botSend(headers: ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://www.a.test'])->assertSessionHasNoErrors()->assertSessionHas('form_success');

    expect(botLeads()->all())->toBe([['status' => 'new', 'is_spam' => false]]);
});

// --- Limits ----------------------------------------------------------------------------------------

it('counts failed tries per /64, so one line cannot dodge the limit by changing its address', function (): void {
    foreach (range(1, 5) as $i) {
        botSend(extra: ['company_website' => 'https://bot.example'], ip: '2001:db8:1:2::'.$i)->assertSessionHasNoErrors();
    }

    botSend(ip: '2001:db8:1:2::99')->assertSessionHasErrors('form');
    botSend(ip: '2001:db8:1:3::1')->assertSessionHasNoErrors(); // the next /64 is someone else

    expect(botLeads())->toHaveCount(6);
});

it('takes six clean leads from one address in a minute (many people share one address on a mobile network)', function (): void {
    foreach (range(1, 6) as $i) {
        botSend(ip: '203.0.113.77')->assertSessionHasNoErrors()->assertSessionHas('form_success');
    }

    expect(botLeads()->all())->toBe(array_fill(0, 6, ['status' => 'new', 'is_spam' => false]));
});

it('never counts a lead held past the website\'s ceiling as a post that failed the checks', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 1]);

    foreach (range(1, 8) as $i) { // one clean, seven held: more than the failures a minute an address may have
        botSend(ip: '203.0.113.79')->assertSessionHasNoErrors()->assertSessionHas('form_success');
    }

    expect(botLeads()->where('status', 'spam'))->toHaveCount(7);
});

it('still bounds clean posts from one address at twenty a minute', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 100]);

    foreach (range(1, 20) as $i) {
        botSend(ip: '203.0.113.78')->assertSessionHasNoErrors();
    }

    botSend(ip: '203.0.113.78')->assertSessionHasErrors('form');
    expect(botLeads())->toHaveCount(20);
});

it('lets no post that fails the bot check use up the website\'s ceiling: a real lead after them is handled as usual', function (string $host): void {
    if ($host === 'widget') {
        onWidgetHosts();
    }
    Http::fake(['*siteverify*' => fn (HttpRequest $request) => Http::response(
        ['success' => $request['response'] === 'good-token', 'hostname' => 'a.test'],
    )]);
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 60]);

    foreach (range(1, 61) as $i) {
        $bot = match (true) {
            $host === 'customer' => ['company_website' => 'https://bot.example/'.$i],
            $i % 2 === 0 => [], // no token
            default => ['cf-turnstile-response' => 'bad-token-'.$i], // one Cloudflare refuses
        };
        botSend(extra: $bot, ip: '198.51.100.'.$i); // one address each: no per-address bucket is in the way
    }
    botSend(extra: $host === 'widget' ? ['cf-turnstile-response' => 'good-token'] : [], ip: '203.0.113.200')->assertSessionHasNoErrors()->assertSessionHas('form_success');

    expect(botLeads()->where('status', 'spam'))->toHaveCount(61)
        ->and(botLeads()->last())->toBe(['status' => 'new', 'is_spam' => false])
        ->and(RateLimiter::attempts('lead-site:1'))->toBe(1);
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 1);
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 0);
})->with([
    'a host the widget serves: no token, or one Cloudflare refuses' => ['widget'],
    'a customer domain: the honeypot filled' => ['customer'],
]);

/** A member of website 1 who may read leads: the bell tells them of each new one. */
function leadReader(): User
{
    $reader = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($reader): void {
        Permission::findOrCreate('forms.view', PermissionRegistry::GUARD);
        $role = Role::findOrCreate('lead-reader', PermissionRegistry::GUARD);
        $role->syncPermissions(['forms.view']);
        $reader->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $reader;
}

it('holds every lead past the website\'s hourly ceiling in «Thư rác», mailed to nobody, with one digest for the hour', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 2]);
    Event::fake([LeadReceived::class]);
    $reader = leadReader();

    foreach (range(1, 4) as $i) {
        botSend(ip: '203.0.113.'.$i)->assertSessionHasNoErrors()->assertSessionHas('form_success'); // a person is never refused
    }

    // stored in «Thư rác», marked held
    expect(botLeads()->all())->toBe([
        ['status' => 'new', 'is_spam' => false],
        ['status' => 'new', 'is_spam' => false],
        ['status' => 'spam', 'is_spam' => true],
        ['status' => 'spam', 'is_spam' => true],
    ])->and(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->orderBy('id')->pluck('is_held')->all()))->toBe([false, false, true, true]);
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 2);
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 1);
    // its button opens the group the held leads are in
    Notification::assertSentOnDemand(LeadsHeldNotification::class, fn (LeadsHeldNotification $notice, array $channels, object $to): bool => str_ends_with((string) $notice->toMail($to)->actionUrl, '/admin/forms?status=spam'));
    Notification::assertSentOnDemand(LeadsHeldNotification::class, fn (LeadsHeldNotification $notice, array $channels, object $to): bool => in_array(__('forms.held_email_kept', ['days' => 30]), $notice->toMail($to)->introLines, true));
    // no bell and no visitor confirmation for the two held leads (the webhook: LeadWebhookTest)
    Notification::assertSentToTimes($reader, SiteNotice::class, 2);
    Event::assertDispatchedTimes(LeadReceived::class, 2);

    // the other website is not touched by this one's ceiling
    botSend('b.test', ip: '203.0.113.9')->assertSessionHasNoErrors();
    expect(botLeads(2)->all())->toBe([['status' => 'new', 'is_spam' => false]]);

    $this->travel(3601)->seconds();
    botSend(ip: '203.0.113.5')->assertSessionHasNoErrors();
    expect(botLeads()->last())->toBe(['status' => 'new', 'is_spam' => false]);
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 4);
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 1);
});

it('holds back the owner\'s email past the website\'s hourly mail ceiling, keeping every lead', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.owner_mails_per_site_per_hour' => 1]);

    botSend(ip: '203.0.113.1')->assertSessionHas('form_success');
    botSend(ip: '203.0.113.2')->assertSessionHas('form_success');
    botSend(ip: '203.0.113.5')->assertSessionHas('form_success');

    expect(botLeads()->all())->toBe(array_fill(0, 3, ['status' => 'new', 'is_spam' => false]));
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 1);
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 1); // one digest, not one per held mail
    // nothing is held yet: the mail never says some contacts are, and opens the whole list
    Notification::assertSentOnDemand(LeadsHeldNotification::class, function (LeadsHeldNotification $notice, array $channels, object $to): bool {
        $mail = $notice->toMail($to);

        return in_array(__('forms.held_email_listed', ['days' => 30]), $mail->introLines, true)
            && ! in_array(__('forms.held_email_kept', ['days' => 30]), $mail->introLines, true)
            && str_ends_with((string) $mail->actionUrl, '/admin/forms');
    });

    // the other website still mails its owner
    botSend('b.test', ip: '203.0.113.3');
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 2);

    $this->travel(3601)->seconds();
    botSend(ip: '203.0.113.4');
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 3);
});

/** The limiter's store fails for the keys that start with $prefix (counters, used tokens). */
function breakCounters(string $prefix): void
{
    Cache::extend('broken-counters', fn () => Cache::repository(new class($prefix) extends ArrayStore
    {
        public function __construct(private string $prefix)
        {
            parent::__construct();
        }

        public function get($key)
        {
            return str_starts_with($key, $this->prefix) ? throw new RuntimeException('counter store down') : parent::get($key);
        }

        public function put($key, $value, $seconds)
        {
            return str_starts_with($key, $this->prefix) ? throw new RuntimeException('counter store down') : parent::put($key, $value, $seconds);
        }

        public function increment($key, $value = 1)
        {
            return str_starts_with($key, $this->prefix) ? throw new RuntimeException('counter store down') : parent::increment($key, $value);
        }
    }));
    config(['cache.stores.broken-counters' => ['driver' => 'broken-counters'], 'cache.limiter' => 'broken-counters']);
    app()->forgetInstance(Limiter::class);
    RateLimiter::clearResolvedInstance();
}

it('takes no lead unchecked when the counter store fails', function (string $prefix): void {
    breakCounters($prefix);

    botSend()->assertServerError();

    expect(botLeads()->all())->toBe([]);
    Notification::assertNothingSent();
})->with([
    'the per-address limit on failed posts' => ['lead-submit:'],
    'the per-address bound on every post' => ['lead-sends:'],
]);

// the website ceiling is counted inside the save: its fault gets the form back to try again, not an error page
it('takes no lead unchecked when the website ceiling counter fails, and gives the form back', function (): void {
    Exceptions::fake();
    breakCounters('lead-site:');

    botSend()->assertRedirect()->assertSessionHas('form_send_failed')->assertSessionMissing('form_success');

    expect(botLeads()->all())->toBe([]);
    Notification::assertNothingSent();
    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the lead but holds back the owner\'s email when the mail counter fails', function (): void {
    Exceptions::fake();
    breakCounters('lead-owner-mail:');

    botSend()->assertSessionHas('form_success');

    expect(botLeads()->all())->toBe([['status' => 'new', 'is_spam' => false]]);
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 0);
    Exceptions::assertReported(RuntimeException::class);
});

// --- One token, one lead ------------------------------------------------------------------------------

it('takes a Turnstile token for one lead only, even from another address', function (): void {
    onWidgetHosts();
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => 'a.test'])]);

    botSend(extra: ['cf-turnstile-response' => 'one-token'], ip: '203.0.113.1');
    botSend(extra: ['cf-turnstile-response' => 'one-token'], ip: '203.0.113.2');

    expect(botLeads()->pluck('status')->all())->toBe(['new', 'spam']);
    Http::assertSentCount(1);
});

it('takes no token a second time for another purpose: one used to sign in files no lead', function (): void {
    onWidgetHosts();
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => 'a.test'])]);

    expect(app(TurnstileVerifier::class)->verify('one-token', '203.0.113.1', hostname: 'a.test'))->toBeTrue();
    botSend(extra: ['cf-turnstile-response' => 'one-token'], ip: '203.0.113.2');

    expect(botLeads()->pluck('status')->all())->toBe(['spam']);
    Http::assertSentCount(1);
});

it('files the lead as spam, never unchecked, when the store of used tokens fails', function (): void {
    Exceptions::fake();
    onWidgetHosts();
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => 'a.test'])]);
    breakCounters('turnstile-used:');

    botSend(extra: ['cf-turnstile-response' => 'a-token']);

    expect(botLeads()->pluck('status')->all())->toBe(['spam']);
    Http::assertNothingSent();
});

// --- A customer domain behind the customer's own Cloudflare -------------------------------------------

it('keeps no per-address bucket when a customer domain is reached through Cloudflare, but counts it and keeps the website ceiling', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 7]);

    foreach (range(1, 7) as $i) {
        botSend(ip: '104.16.0.10')->assertSessionHasNoErrors(); // a Cloudflare edge: every visitor looks alike
    }
    botSend(ip: '2606:4700::1')->assertSessionHasNoErrors(); // the website's ceiling still holds: kept, flagged

    expect(botLeads())->toHaveCount(8)
        ->and(botLeads()->where('is_spam', true)->count())->toBe(1)
        ->and(RateLimiter::attempts('lead-address-unknown:1:'.now()->format('Ymd')))->toBe(8);
});

it('keeps the per-address bucket for a Cloudflare edge address on a host the platform serves', function (): void {
    onWidgetHosts();
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => 'a.test'])]);

    foreach (range(1, 5) as $i) {
        botSend(ip: '104.16.0.10')->assertSessionHasNoErrors(); // no token: each one fails the check
    }

    botSend(extra: ['cf-turnstile-response' => 'token-6'], ip: '104.16.0.10')->assertSessionHasErrors('form');
    expect(RateLimiter::attempts('lead-address-unknown:1:'.now()->format('Ymd')))->toBe(0);
});

it('bounds posts whose address is unknown per website and form a minute, keeping what was typed, and leaves another website alone', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.address_unknown_per_form_per_minute' => 3, 'forms.lead_ceilings.submissions_per_site_per_hour' => 100]);

    foreach (range(1, 3) as $i) {
        botSend(ip: '104.16.0.'.$i)->assertSessionHasNoErrors(); // a Cloudflare edge: every visitor looks alike
    }
    botSend(ip: '2606:4700::9')->assertSessionHasErrors('form')->assertSessionHasInput('name', 'Khách thật');
    expect(botLeads())->toHaveCount(3);

    // another website behind Cloudflare in the same minute is not affected
    botSend('b.test', ip: '104.16.0.1')->assertSessionHasNoErrors();
    expect(botLeads(2))->toHaveCount(1);

    $this->travel(61)->seconds();
    botSend(ip: '104.16.0.1')->assertSessionHasNoErrors();
    expect(botLeads())->toHaveCount(4);
});

it('bounds posts whose address is unknown at twenty a minute by default', function (): void {
    expect(config('forms.lead_ceilings.address_unknown_per_form_per_minute'))->toBe(20);
});

it('rings the bell once an hour for leads held past the ceiling on a form that mails nobody', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 1]);
    app(Tenancy::class)->enter(1, fn () => Form::query()->where('key', 'contact')->update(['notify_emails' => []]));
    $reader = leadReader();

    foreach (range(1, 3) as $i) {
        botSend(ip: '203.0.113.'.$i)->assertSessionHasNoErrors()->assertSessionHas('form_success');
    }

    expect(botLeads()->where('is_spam', true))->toHaveCount(2);
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 0);
    // the clean lead's own bell, then one for the held ones this hour
    Notification::assertSentToTimes($reader, SiteNotice::class, 2);
    Notification::assertSentTo($reader, SiteNotice::class, fn (SiteNotice $notice): bool => $notice->kind === 'lead.new');

    $this->travel(3601)->seconds();
    botSend(ip: '203.0.113.4')->assertSessionHasNoErrors(); // a new hour: clean, its own bell
    botSend(ip: '203.0.113.5')->assertSessionHasNoErrors(); // held: the hour's one bell
    Notification::assertSentToTimes($reader, SiteNotice::class, 4);
});

it('still sends the hour\'s digest for a form that mails when a form that mails nobody had its leads held first', function (): void {
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 1]);
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->where('key', 'contact')->update(['notify_emails' => []]);
        Form::query()->create([
            'key' => 'quote',
            'name' => ['vi' => 'Báo giá'],
            'notify_emails' => ['quote@site1.test'],
            'status' => 'active',
        ]);
    });
    leadReader();

    foreach (range(1, 3) as $i) {
        botSend(ip: '203.0.113.'.$i)->assertSessionHasNoErrors(); // the first is clean, the rest held: the bell's mark
    }
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])->from('http://a.test/bao-gia')
        ->post('http://a.test/forms/quote', ['name' => 'Khách', 'email' => 'k@example.test', 'message' => 'Báo giá'])
        ->assertSessionHasNoErrors();

    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 1);
});
