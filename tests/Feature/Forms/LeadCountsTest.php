<?php

use App\Modules\Forms\Actions\DeleteForm;
use App\Modules\Forms\Actions\EraseLead;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\LeadCounts;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/*
 * The website's leads per day (LeadCounts, «Khách liên hệ · 7 ngày» on "Tổng quan"): a lead that is
 * not spam counts on the day it came in (the website's time zone), a spam move or a delete for good
 * takes it off, only the last 14 days are kept, and counters:reconcile recounts those days and
 * removes older ones.
 */

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
    Mail::fake();
    // 17:30 UTC is already the next day in Hồ Chí Minh (UTC+7)
    $this->travelTo(CarbonImmutable::parse('2026-12-10 17:30:00', 'UTC'));
});

function lcForm(string $key = 'bao-gia', int $site = 1): Form
{
    return app(Tenancy::class)->enter($site, fn () => Form::query()->create(['key' => $key, 'name' => ['vi' => 'Báo giá'], 'status' => 'active']));
}

function lcSubmit(Form $form, string $name, bool $spam = false, int $site = 1): FormSubmission
{
    return app(Tenancy::class)->enter($site, fn () => app(SubmitForm::class)->handle($form, ['name' => $name, 'message' => 'Báo giá'], honeypot: $spam ? 'bot' : null));
}

/** @return array<int, int> day number => leads, every row the website keeps */
function lcDays(int $site = 1): array
{
    $read = fn (): array => DB::table('site_counters')->where('metric', LeadCounts::DAY)->orderBy('subject_id')->pluck('value', 'subject_id')
        ->map(fn ($v): int => (int) $v)->all();

    return app(CurrentSite::class)->hasId() ? $read() : app(Tenancy::class)->enter($site, $read);
}

function lcToday(int $site = 1): int
{
    return app(Tenancy::class)->enter($site, fn (): int => app(LeadCounts::class)->today());
}

it('counts a lead on its day in the website\'s time zone, never a spam one', function (): void {
    $form = lcForm();
    lcSubmit($form, 'Khách A');
    lcSubmit($form, 'Bot', spam: true);

    $today = lcToday();
    // 2026-12-11 in Hồ Chí Minh: day 20798 since 1970-01-01
    expect($today)->toBe(20798)
        ->and(lcDays())->toBe([$today => 1])
        ->and(lcDays(2))->toBe([]);
});

it('takes a lead off its day when it is marked spam, back when it is not, and when it is erased', function (): void {
    $form = lcForm();
    $lead = lcSubmit($form, 'Khách A');
    lcSubmit($form, 'Khách B');
    $today = lcToday();

    app(Tenancy::class)->enter(1, function () use ($lead): void {
        app(LeadCounts::class)->statusChanging(FormSubmission::query()->whereKey($lead->id), 'spam');
        FormSubmission::query()->whereKey($lead->id)->update(['status' => 'spam']);
    });
    expect(lcDays())->toBe([$today => 1]);

    app(Tenancy::class)->enter(1, function () use ($lead): void {
        app(LeadCounts::class)->statusChanging(FormSubmission::query()->whereKey($lead->id), 'read');
        FormSubmission::query()->whereKey($lead->id)->update(['status' => 'read']);
        // already not spam: another move between kept statuses changes nothing
        app(LeadCounts::class)->statusChanging(FormSubmission::query()->whereKey($lead->id), 'new');
    });
    expect(lcDays())->toBe([$today => 2]);

    expect(app(Tenancy::class)->enter(1, fn (): bool => app(EraseLead::class)->handle($lead->ulid)))->toBeTrue();
    expect(lcDays())->toBe([$today => 1]);
});

it('takes a deleted form\'s leads off their days, and writes nothing for a day no longer kept', function (): void {
    $form = lcForm();
    lcSubmit($form, 'Hôm nay');
    $this->travel(-3)->days();
    lcSubmit($form, '3 ngày trước');
    $this->travel(-20)->days();
    $old = lcSubmit($form, '23 ngày trước');
    $this->travelBack();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 17:30:00', 'UTC'));
    $today = lcToday();

    // the old lead's day is outside the kept window: its row goes on the next reconcile
    expect(lcDays())->toBe([$today - 23 => 1, $today - 3 => 1, $today => 1]);
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(EraseLead::class)->handle($old->ulid)))->toBeTrue();
    expect(lcDays())->toBe([$today - 23 => 1, $today - 3 => 1, $today => 1]);

    expect(app(Tenancy::class)->enter(1, fn (): ?array => app(DeleteForm::class)->handle($form))['deleted'] ?? null)->toBeTrue();
    expect(lcDays())->toBe([$today - 23 => 1, $today - 3 => 0, $today => 0]);
});

it('recounts the last 14 days on the nightly reconcile and removes older rows', function (): void {
    $form = lcForm();
    lcSubmit($form, 'Khách A');
    $today = lcToday();
    app(Tenancy::class)->enter(1, function () use ($today): void {
        app(SiteCounters::class)->add(LeadCounts::DAY, 4, $today);          // drifted
        app(SiteCounters::class)->add(LeadCounts::DAY, 2, $today - 13);     // drifted, oldest kept day
        app(SiteCounters::class)->add(LeadCounts::DAY, 9, $today - 14);     // left the window
    });
    app(Tenancy::class)->enter(2, fn () => app(SiteCounters::class)->add(LeadCounts::DAY, 3, $today - 30));

    Log::spy();
    $this->artisan('counters:reconcile')->assertSuccessful();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Site counter drifted'
        && $context['metric'] === LeadCounts::DAY && $context['subject'] === $today && $context['to'] === 1);

    expect(lcDays())->toBe([$today - 13 => 0, $today => 1])
        ->and(lcDays(2))->toBe([]);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});

it('reads the last seven days and the seven before them in one expression', function (): void {
    $form = lcForm();
    foreach ([0, 0, 6, 7, 13, 14] as $ago) {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 17:30:00', 'UTC')->subDays($ago));
        lcSubmit($form, "Khách {$ago}");
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 17:30:00', 'UTC'));

    $window = app(Tenancy::class)->enter(1, fn (): array => LeadCounts::window(app(SiteCounters::class)->read([], app(LeadCounts::class)->windowSql())['also']));

    expect($window)->toBe(['last' => 3, 'before' => 2]);
});
