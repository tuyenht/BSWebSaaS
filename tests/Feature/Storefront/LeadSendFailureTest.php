<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * A lead whose save fails on the server: the visitor gets the form back with what was typed and the
 * «Chưa gửi được» banner with its own retry, nothing of the lead is kept, and the retry stores one.
 * The failed read is a real database error (division by zero), made after the lead's row is written.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Notification::fake();
    Storage::fake('leads');
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    config(['services.turnstile.secret_key' => '']);

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, function (): void {
            $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active', 'notify_emails' => ['sales@anvinh.test']]);
            $form->fields()->createMany([
                ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
                ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Điện thoại'], 'is_required' => true, 'sort_order' => 2],
                ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Bản vẽ'], 'is_required' => false, 'sort_order' => 3,
                    'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 1]],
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

    lsfSend(['drawing' => [UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n")]])
        ->assertRedirect('http://a.test/lien-he')->assertSessionHas('form_send_failed')->assertSessionMissing('form_success');

    expect($fault->on)->toBeFalse()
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
