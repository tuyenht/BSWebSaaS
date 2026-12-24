<?php

use App\Modules\Admin\Listeners\SendLeadAcknowledgement;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\LeadsHeldNotification;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Tracking\Leads\SendLeadConversion;
use App\Modules\Storefront\Tracking\Leads\SendLeadWebhook;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * A lead whose save fails on the server: the visitor gets the form back with what was typed and the
 * «Chưa gửi được» banner with its own retry, nothing of the lead is kept, and the retry stores one.
 * The failed read is a real database error (division by zero), made after the lead's row is written.
 * A fault after the save never undoes the lead, and a lead that is undone never leaves a thank-you.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Notification::fake();
    Storage::fake('leads');
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    config(['services.turnstile.secret_key' => '', 'forms.file_kinds' => ['cad', 'cv', 'img']]);
    enableFormAttachments(1);

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, function (): void {
            $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active', 'notify_emails' => ['sales@anvinh.test']]);
            $form->fields()->createMany([
                ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
                ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Điện thoại'], 'is_required' => true, 'sort_order' => 2],
                ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Bản vẽ'], 'is_required' => false, 'sort_order' => 3,
                    'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 1]],
                ['key' => 'email', 'type' => 'email', 'label' => ['vi' => 'Email'], 'is_required' => false, 'sort_order' => 4],
            ]);
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
            $entry->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he', 'status' => 'published',
                'body' => ['blocks' => [['type' => 'form', 'props' => ['form_key' => 'contact']]]]]);
            SiteRoute::query()->create(['locale' => 'vi', 'path' => '/lien-he', 'entry_id' => $entry->id]);
        });
    }
});

/** The website's own identity, as the page chrome reads it. */
function lsfBrand(int $site, array $brand): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => $brand]));
}

/** The next reads of the members to tell of a new lead fail: the lead's row is already written by then. */
function lsfBreak(stdClass $fault, ?Closure $with = null): void
{
    DB::beforeExecuting(function (string $query) use ($fault, $with): void {
        if ($fault->on && str_contains($query, 'from "users"')) {
            $fault->on = false;
            $with === null ? DB::select('select 1/0') : $with();
        }
    });
}

function lsfSend(array $extra = [], string $host = 'a.test'): TestResponse
{
    return test()->withCookie((string) config('session.cookie'), 'visitor')->from("http://{$host}/lien-he")
        ->post("http://{$host}/forms/contact", ['name' => 'Khách Lan', 'phone' => '0912000111', ...$extra]);
}

function lsfPage(string $host = 'a.test'): string
{
    return (string) test()->get("http://{$host}/lien-he")->assertOk()->getContent();
}

function lsfLeads(): int
{
    return app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count());
}

it('gives the form back with what was typed and the banner, keeps nothing, and a retry stores one lead', function (): void {
    Exceptions::fake();
    lsfBrand(1, ['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567']);
    lsfBrand(2, ['name' => 'Xưởng Khác', 'phone' => '0988 777 666']);
    $fault = (object) ['on' => true];
    lsfBreak($fault);

    lsfSend(['drawing' => [UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n")], 'x' => 'thừa'])
        ->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed')->assertSessionMissing('form_success');

    expect($fault->on)->toBeFalse()
        ->and(session('_old_input'))->toBe(['lead_form' => 'contact', 'name' => 'Khách Lan', 'phone' => '0912000111'])
        ->and(lsfLeads())->toBe(0)
        // the file written for the rolled back lead is gone too
        ->and(Storage::disk('leads')->allFiles())->toBe([]);
    Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), '1/0'));
    Notification::assertNothingSent();

    $html = lsfPage();
    expect($html)
        ->toContain('value="Khách Lan"')
        ->toContain('value="0912000111"')
        ->toContain('<div class="lead-form__fail lead-form__wide" id="lf-contact--failed" role="alert">')
        ->toContain('Chưa gửi được')
        ->toContain('Máy chủ đang bận nên liên hệ chưa tới chúng tôi. Nội dung bạn gõ vẫn còn ở dưới. Bấm Thử lại, hoặc gọi <a href="tel:0901234567">0901 234 567</a>.')
        ->toMatch('#<button type="submit" class="lead-form__fail-retry"[^>]*>.*?Thử lại</button>#s')
        ->toContain('<footer')
        ->toContain('Xưởng Mẫu')
        ->not->toContain('0988');
    expect(substr_count($html, 'role="alert"'))->toBe(1);

    lsfSend()->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_success')->assertSessionMissing('form_send_failed');
    expect(lsfLeads())->toBe(1);
});

it('rolls the lead back on a fault that is not the database\'s, so a retry never gives two', function (): void {
    Exceptions::fake();
    $fault = (object) ['on' => true];
    lsfBreak($fault, fn () => throw new RuntimeException('the notice could not be made'));

    lsfSend()->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed');
    expect(lsfLeads())->toBe(0);
    Exceptions::assertReported(RuntimeException::class);

    lsfSend()->assertSessionHas('form_success');
    expect(lsfLeads())->toBe(1);
});

it('asks to try again in a few seconds on a website with no phone', function (): void {
    Exceptions::fake();
    lsfBrand(2, ['name' => 'Xưởng Khác', 'phone' => '0988 777 666']);
    lsfBreak((object) ['on' => true]);

    lsfSend()->assertSessionHas('form_send_failed');

    expect(lsfPage())
        ->toContain('Bấm Thử lại sau vài giây.')
        ->not->toContain('hoặc gọi')
        ->not->toContain('0988');
});

it('still answers a refused send with its field messages, not the banner', function (): void {
    // nothing reads the session before the page does: reading it from the test would drop the errors
    lsfSend(['name' => ''])->assertRedirect('http://a.test/lien-he');

    expect(lsfPage())
        ->toContain('<p class="lead-form__field-error" id="lf-contact__name--error">Vui lòng nhập họ tên.</p>')
        ->not->toContain('lead-form__fail');
});

/** The next $times queries $when picks fail with a real database error. */
function lsfFailOn(int $times, Closure $when): stdClass
{
    $fault = (object) ['left' => $times];
    DB::beforeExecuting(function (string $query) use ($fault, $when): void {
        if ($fault->left > 0 && $when($query)) {
            $fault->left--;
            DB::select('select 1/0');
        }
    });

    return $fault;
}

/** Site 1's form sends its visitors to a published thank-you page; its path. */
function lsfThankYou(): string
{
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Cảm ơn', 'slug' => 'cam-on', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/cam-on', 'entry_id' => $entry->id]);
        Form::query()->sole()->update(['settings' => ['redirect_entry' => $entry->ulid]]);
    });

    return 'http://a.test/cam-on';
}

function lsfCount(string $key): int
{
    return Cast::int(RateLimiter::attempts($key));
}

/** Ends the request's own server connection just before the first query $when picks (a database or pooler restart). */
function lsfDropOn(Closure $when): stdClass
{
    $drop = (object) ['done' => false];
    DB::beforeExecuting(function (string $query, array $bindings, Connection $connection) use ($drop, $when): void {
        if (! $drop->done && $connection->getName() === 'pgsql' && $when($query)) {
            $drop->done = true;
            $pid = Cast::int($connection->scalar('select pg_backend_pid()'));
            DB::connection('pgsql_admin')->select('select pg_terminate_backend(?, 5000)', [$pid]);   // waits until it is gone
            usleep(100_000);   // and for the pooler to notice
        }
    });

    return $drop;
}

it('shows the banner, never a thank-you, when the connection drops in a read after the save', function (string $read): void {
    Exceptions::fake();
    Bus::fake([SendLeadWebhook::class, SendLeadConversion::class]);
    lsfThankYou();
    $drop = lsfDropOn(fn (string $query): bool => str_contains($query, $read));

    $cookies = ['Cookie' => 'bs_consent=v2.111.vi:abc; __Host-bs_consent=v2.111.vi:abc; _ga=GA1.1.1234567890.1700000000'];
    test()->withHeaders($cookies);
    lsfSend(['x' => 'thừa'])->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed')->assertSessionMissing('form_success');

    expect($drop->done)->toBeTrue()->and(lsfLeads())->toBe(0)->and(lsfCount('lead-site:1'))->toBe(0)
        ->and(session('_old_input'))->toBe(['lead_form' => 'contact', 'name' => 'Khách Lan', 'phone' => '0912000111']);
    Bus::assertNothingDispatched();
    expect(lsfPage())->toContain('Chưa gửi được')->toContain('value="Khách Lan"')->not->toContain('lead-form__sent');

    test()->withHeaders($cookies);
    lsfSend()->assertRedirect('http://a.test/cam-on');
    expect(lsfLeads())->toBe(1);
})->with(['the visitor\'s consent' => 'site_integrations', 'the thank-you page' => '"entries"."ulid"']);

it('shows the banner, never a thank-you, when the connection drops inside the save', function (string $query, array $extra): void {
    Exceptions::fake();
    Bus::fake([SendLeadWebhook::class, SendLeadConversion::class]);
    Event::listen(LeadReceived::class, fn () => DB::select('select 1 as confirmation'));
    $drop = lsfDropOn(fn (string $sql): bool => str_contains($sql, $query));
    RateLimiter::increment('lead-site:1', 3600, 10);   // what other leads of the hour used stays counted

    if ($extra === ['file']) {
        $extra = ['drawing' => [UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n")]];
    }
    lsfSend($extra)->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed')->assertSessionMissing('form_success');

    expect($drop->done)->toBeTrue()->and(lsfLeads())->toBe(0)->and(lsfCount('lead-site:1'))->toBe(10)
        ->and(Storage::disk('leads')->allFiles())->toBe([]);
    Bus::assertNothingDispatched();

    lsfSend($extra)->assertSessionHas('form_success');
    expect(lsfLeads())->toBe(1);
})->with([
    'the visitor\'s confirmation' => ['select 1 as confirmation', ['email' => 'lan@khach.test']],
    'a file kept with the lead' => ['insert into "form_submission_files"', ['file']],
]);

it('keeps the lead, its thank-you and its webhook, and grants no consent, when the consent read after the save fails', function (): void {
    Exceptions::fake();
    Bus::fake([SendLeadWebhook::class, SendLeadConversion::class]);
    $fault = lsfFailOn(1, fn (string $query): bool => str_contains($query, 'site_integrations'));

    test()->withHeaders(['Cookie' => 'bs_consent=v2.111.vi:abc; __Host-bs_consent=v2.111.vi:abc; _ga=GA1.1.1234567890.1700000000']);
    lsfSend()->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_success')->assertSessionMissing('form_send_failed');

    expect($fault->left)->toBe(0)->and(lsfLeads())->toBe(1);
    Exceptions::assertReported(QueryException::class);
    Bus::assertDispatchedTimes(SendLeadWebhook::class, 1);
    Bus::assertDispatchedTimes(SendLeadConversion::class, 1);
    Bus::assertDispatched(SendLeadConversion::class, fn (SendLeadConversion $job): bool => ! $job->lead->ads && ! $job->lead->analytics);
});

it('keeps the lead and falls back to the thank-you card when the thank-you page cannot be read', function (): void {
    Exceptions::fake();
    $page = lsfThankYou();
    $fault = lsfFailOn(1, fn (string $query): bool => str_contains($query, '"entries"."ulid"'));

    lsfSend()->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_success');
    expect($fault->left)->toBe(0)->and(lsfLeads())->toBe(1);
    Exceptions::assertReported(QueryException::class);

    lsfSend()->assertStatus(303)->assertRedirect($page);
    expect(lsfLeads())->toBe(2);
});

it('keeps the lead when a failed query is swallowed on the way to the visitor\'s confirmation mail', function (): void {
    Exceptions::fake();
    Event::listen(LeadReceived::class, fn () => DB::select('select 1/0'));

    lsfSend(['email' => 'lan@khach.test'])->assertSessionHas('form_success')->assertSessionMissing('form_send_failed');

    expect(lsfLeads())->toBe(1);
    Exceptions::assertReported(QueryException::class);
});

it('keeps a lead filed as spam when the failure counter is down', function (): void {
    Exceptions::fake();
    app()->instance(Limiter::class, new class(Cache::store()) extends Limiter
    {
        #[Override]
        public function hit($key, $decaySeconds = 60)
        {
            return str_starts_with($key, 'lead-submit:') ? throw new RuntimeException('counter store down') : parent::hit($key, $decaySeconds);
        }
    });
    RateLimiter::clearResolvedInstance(Limiter::class);

    lsfSend(['company_website' => 'http://spam.test'])->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_success');

    expect(lsfLeads())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

it('gives the weight of a failed save back to the website\'s hour, files counted', function (): void {
    Exceptions::fake();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 3]);
    $fault = lsfFailOn(3, fn (string $query): bool => str_contains($query, 'from "users"'));

    foreach (range(1, 3) as $try) {
        lsfSend(['drawing' => [UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n")]])->assertSessionHas('form_send_failed');
        expect(lsfCount('lead-site:1'))->toBe(0)->and(lsfCount('lead-owner-mail:1'))->toBe(0);
    }
    expect($fault->left)->toBe(0);

    lsfSend()->assertSessionHas('form_success');
    $lead = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->sole());
    expect($lead->status)->toBe('new')->and($lead->is_held)->toBeFalse()->and(lsfCount('lead-site:1'))->toBe(1);
});

it('still sends the hour\'s digest when the first held lead was rolled back', function (): void {
    Exceptions::fake();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 0]);
    $fault = lsfFailOn(1, fn (): bool => Cache::has('lead-owner-digest:1:mail'));

    lsfSend()->assertSessionHas('form_send_failed');
    expect($fault->left)->toBe(0)->and(Cache::has('lead-owner-digest:1:mail'))->toBeFalse();
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 0);

    lsfSend()->assertSessionHas('form_success');
    Notification::assertSentOnDemandTimes(LeadsHeldNotification::class, 1);
});

it('shows the banner, never a thank-you, after a commit that failed, and gives every count back', function (): void {
    Exceptions::fake();
    $fault = lsfFailOn(1, fn (string $query): bool => str_contains($query, 'INSERT INTO site_counters'));
    $mailbox = hash('sha256', SendLeadAcknowledgement::mailbox('lan@khach.test'));

    lsfSend(['email' => 'lan@khach.test'])->assertStatus(500);

    expect($fault->left)->toBe(0)->and(lsfLeads())->toBe(0)
        ->and(lsfCount('lead-site:1'))->toBe(0)
        ->and(lsfCount('lead-owner-mail:1'))->toBe(0)
        ->and(lsfCount('lead-ack:1:'.$mailbox))->toBe(0)
        ->and(lsfCount('lead-ack:any:'.$mailbox))->toBe(0)
        ->and(lsfCount('lead-ack:any-day:'.$mailbox))->toBe(0);
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 0);
    expect(lsfPage())->toContain('Chưa gửi được')->toContain('value="Khách Lan"')->not->toContain('lead-form__sent');

    lsfSend(['email' => 'lan@khach.test'])->assertSessionHas('form_success');
    expect(lsfLeads())->toBe(1);
    // counted once, so the retry's confirmation is not refused as a second one
    expect(lsfCount('lead-ack:1:'.$mailbox))->toBe(1)->and(lsfCount('lead-ack:any-day:'.$mailbox))->toBe(1)->and(lsfCount('lead-site:1'))->toBe(1);
});

it('answers with the banner, not the thank-you page, when a swallowed error aborted the transaction', function (): void {
    lsfThankYou();
    $seen = (object) ['page' => false, 'aborted' => false];
    DB::beforeExecuting(function (string $query) use ($seen): void {
        $seen->page = $seen->page || (str_contains($query, 'exists(select * from "entries"') && str_contains($query, '"type" = ?'));
    });
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($seen): void {
        if ($seen->page && ! $seen->aborted && $event->connection->transactionLevel() === 1) {
            $seen->aborted = true;
            try {
                DB::select('select 1/0');
            } catch (QueryException) {
                // swallowed, as careless code would
            }
        }
    });

    lsfSend()->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed')->assertSessionMissing('form_success');
    expect($seen->aborted)->toBeTrue()->and(lsfLeads())->toBe(0);
});

it('reports a failed insert without the visitor\'s name, phone or words', function (): void {
    foreach (['pgsql', 'pgsql_ledger', 'pgsql_admin'] as $connection) {
        expect(config("database.connections.{$connection}.mask_bindings_in_exception_messages"))->toBeTrue();
    }
    $reported = '';
    try {
        app(Tenancy::class)->enter(1, fn () => Form::query()->sole()->submissions()->create([
            'name' => 'Khách Lan', 'phone' => '0912000111', 'data' => ['message' => 'Cần gấp 200 bánh răng'], 'status' => 'nope',
        ]));
    } catch (QueryException $e) {
        $reported = (string) $e;
    }

    expect($reported)->toContain('insert into "form_submissions"')
        ->not->toContain('Khách Lan')->not->toContain('0912000111')->not->toContain('200 b');
});

it('answers with the banner and takes the retry when the rolled back lead\'s file cannot be deleted either', function (): void {
    Exceptions::fake();
    $disk = Mockery::mock(Storage::disk('leads'))->makePartial();
    $disk->shouldReceive('delete')->andThrow(new RuntimeException('storage down'));
    Storage::set('leads', $disk);
    lsfFailOn(1, fn (string $query): bool => str_contains($query, 'from "users"'));

    lsfSend(['drawing' => [UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n")]])->assertSessionHas('form_send_failed');
    // both faults are told, the storage one does not hide the first
    Exceptions::assertReported(QueryException::class);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'storage down');

    lsfSend()->assertSessionHas('form_success');
    expect(lsfLeads())->toBe(1);
});

/*
 * A browser keeps no chosen file across a page load: after a failed send that carried one, the banner and the
 * file box both say to choose it again. A send without a file says nothing about files.
 */

function lsfDrawing(): array
{
    return [UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n")];
}

/** A second file field on site 1's form, after the drawing. */
function lsfSecondFileField(string $label = 'Ảnh mẫu'): void
{
    app(Tenancy::class)->enter(1, fn () => Form::query()->sole()->fields()->create(['key' => 'photo', 'type' => 'file',
        'label' => ['vi' => $label], 'is_required' => false, 'sort_order' => 5, 'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 1]]));
}

function lsfExpectNothingAboutFiles(string $html): void
{
    expect($html)->toContain('lead-form__fail')
        ->not->toContain('lead-form__fail-files')
        ->not->toContain('--lost')
        ->not->toContain('Chọn lại tệp');
}

it('says to choose the file again, in the banner and under its box, after a failed send that carried one', function (): void {
    Exceptions::fake();
    lsfBreak((object) ['on' => true]);

    lsfSend(['drawing' => lsfDrawing()])->assertSessionHas('form_send_failed');
    // the field's key alone: nothing about the file itself
    expect(session('form_files_lost'))->toBe(['drawing']);

    $html = lsfPage();
    expect($html)
        ->toContain('<span>Tệp bạn đã chọn chưa được giữ lại. Hãy chọn lại tệp ở ô «Bản vẽ» rồi bấm Thử lại.</span></p>')
        ->toMatch('#<p class="lead-form__fail-files"><svg[^>]*aria-hidden="true"#')
        ->toMatch('#aria-describedby="lf-contact__drawing--files lf-contact__drawing--lost"#')
        ->toMatch('#<p class="lead-form__field-error lead-form__field-error--lost" id="lf-contact__drawing--lost"><svg[^>]*aria-hidden="true".*?</svg><span>Chọn lại tệp: lần gửi trước chưa tới nên tệp chưa được giữ lại.</span></p>#s')
        ->not->toContain('aria-invalid')
        ->not->toContain('banh-rang');
    // the sentence comes before the retry button
    expect(strpos($html, 'lead-form__fail-files'))->toBeLessThan(strpos($html, 'lead-form__fail-retry'));
    expect(substr_count($html, 'id="lf-contact__drawing--lost"'))->toBe(1);

    lsfSend()->assertSessionHas('form_success')->assertSessionMissing('form_files_lost');
    expect(lsfPage())->not->toContain('--lost')->not->toContain('lead-form__fail');
});

it('says nothing about files when the failed send carried none', function (): void {
    Exceptions::fake();
    lsfBreak((object) ['on' => true]);

    lsfSend()->assertSessionHas('form_send_failed')->assertSessionMissing('form_files_lost');

    lsfExpectNothingAboutFiles(lsfPage());
});

it('counts an empty file box as no file', function (): void {
    Exceptions::fake();
    lsfBreak((object) ['on' => true]);

    $this->withCookie((string) config('session.cookie'), 'visitor')->call(
        'POST', 'http://a.test/forms/contact', ['name' => 'Khách Lan', 'phone' => '0912000111'], $this->prepareCookiesForRequest(),
        ['drawing' => [['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]]],
        ['HTTP_REFERER' => 'http://a.test/lien-he'],
    )->assertSessionHas('form_send_failed')->assertSessionMissing('form_files_lost');

    lsfExpectNothingAboutFiles(lsfPage());
});

it('says nothing about files on a form with no file field', function (): void {
    Exceptions::fake();
    app(Tenancy::class)->enter(1, fn () => Form::query()->sole()->fields()->where('key', 'drawing')->delete());
    lsfBreak((object) ['on' => true]);

    lsfSend(['drawing' => lsfDrawing()])->assertSessionHas('form_send_failed')->assertSessionMissing('form_files_lost');

    lsfExpectNothingAboutFiles(lsfPage());
});

it('says nothing about files when the field that carried one is no longer a file box on the page', function (Closure $change): void {
    Exceptions::fake();
    lsfBreak((object) ['on' => true]);

    lsfSend(['drawing' => lsfDrawing()])->assertSessionHas('form_files_lost', ['drawing']);
    app(Tenancy::class)->enter(1, fn () => $change(Form::query()->sole()->fields()->where('key', 'drawing')));

    lsfExpectNothingAboutFiles(lsfPage());
})->with([
    'deleted' => [fn (HasMany $field) => $field->delete()],
    'now a text box' => [fn (HasMany $field) => $field->update(['type' => 'text', 'options' => null, 'validation' => null])],
]);

it('says nothing about files when a second failed send carried none', function (): void {
    Exceptions::fake();
    $fault = (object) ['on' => true];
    lsfBreak($fault);
    lsfSend(['drawing' => lsfDrawing()])->assertSessionHas('form_files_lost', ['drawing']);

    $fault->on = true;
    lsfSend()->assertSessionHas('form_send_failed')->assertSessionMissing('form_files_lost');

    lsfExpectNothingAboutFiles(lsfPage());
});

it('says nothing on another form of the page whose file box has the same key', function (): void {
    Exceptions::fake();
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->create(['key' => 'quote', 'name' => ['vi' => 'Báo giá'], 'status' => 'active'])->fields()->create(['key' => 'drawing', 'type' => 'file',
            'label' => ['vi' => 'Bản vẽ báo giá'], 'is_required' => false, 'sort_order' => 1, 'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 1]]);
        Entry::query()->sole()->translations()->sole()->update(['body' => ['blocks' => [
            ['type' => 'form', 'props' => ['form_key' => 'quote']], ['type' => 'form', 'props' => ['form_key' => 'contact']],
        ]]]);
    });
    lsfBreak((object) ['on' => true]);

    lsfSend(['drawing' => lsfDrawing()])->assertSessionHas('form_send_failed');

    expect(lsfPage())
        ->toContain('id="lf-quote__drawing"')
        ->toContain('id="lf-contact__drawing--lost"')
        ->not->toContain('lf-quote__drawing--lost')
        ->not->toContain('«Bản vẽ báo giá»');
});

it('names only the file boxes that carried a file, with their labels escaped', function (bool $both, string $named): void {
    Exceptions::fake();
    lsfSecondFileField('Ảnh <b>"mẫu"</b>');
    lsfBreak((object) ['on' => true]);

    lsfSend(['photo' => lsfDrawing(), ...($both ? ['drawing' => lsfDrawing()] : [])])->assertSessionHas('form_send_failed');

    $html = lsfPage();
    expect($html)->toContain("Hãy chọn lại tệp ở ô {$named} rồi bấm Thử lại.")
        ->toContain('id="lf-contact__photo--lost"')
        ->not->toContain('<b>');
    expect(str_contains($html, 'id="lf-contact__drawing--lost"'))->toBe($both);
})->with([
    'one of two' => [false, '«Ảnh &lt;b&gt;&quot;mẫu&quot;&lt;/b&gt;»'],
    'both' => [true, '«Bản vẽ», «Ảnh &lt;b&gt;&quot;mẫu&quot;&lt;/b&gt;»'],
]);

it('says it on the first copy of the form only', function (): void {
    Exceptions::fake();
    app(Tenancy::class)->enter(1, function (): void {
        $block = ['type' => 'form', 'props' => ['form_key' => 'contact']];
        Entry::query()->sole()->translations()->sole()->update(['body' => ['blocks' => [$block, $block]]]);
    });
    lsfBreak((object) ['on' => true]);

    lsfSend(['drawing' => lsfDrawing()])->assertSessionHas('form_send_failed');

    $html = lsfPage();
    expect(substr_count($html, 'class="lead-form__form"'))->toBe(2)
        ->and(substr_count($html, 'class="lead-form__fail-files"'))->toBe(1)
        ->and(substr_count($html, 'Chọn lại tệp:'))->toBe(1)
        ->and($html)->not->toContain('lf-contact--2__drawing--lost');
});

it('says to choose the file again when the lead is lost after the save', function (string $how): void {
    Exceptions::fake();
    Bus::fake([SendLeadWebhook::class, SendLeadConversion::class]);
    lsfThankYou();
    if ($how === 'dropped') {
        lsfDropOn(fn (string $query): bool => str_contains($query, 'site_integrations'));
        // the consent cookie is what makes that read happen
        test()->withHeaders(['Cookie' => 'bs_consent=v2.111.vi:abc; __Host-bs_consent=v2.111.vi:abc; _ga=GA1.1.1234567890.1700000000']);
    } else {
        $seen = (object) ['page' => false, 'aborted' => false];
        DB::beforeExecuting(function (string $query) use ($seen): void {
            $seen->page = $seen->page || (str_contains($query, 'exists(select * from "entries"') && str_contains($query, '"type" = ?'));
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($seen): void {
            if ($seen->page && ! $seen->aborted && $event->connection->transactionLevel() === 1) {
                $seen->aborted = true;
                try {
                    DB::select('select 1/0');
                } catch (QueryException) {
                    // swallowed, as careless code would
                }
            }
        });
    }

    lsfSend(['drawing' => lsfDrawing()])->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed');

    expect(lsfLeads())->toBe(0)->and(session('form_files_lost'))->toBe(['drawing']);
    expect(lsfPage())->toContain('lead-form__fail-files')->toContain('id="lf-contact__drawing--lost"');
})->with(['dropped', 'rolled back']);
