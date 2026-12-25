<?php

declare(strict_types=1);

use App\Modules\Shared\Events\MailQuotaReached;
use Illuminate\Support\Facades\Mail;

/*
 * The operator hears, on the monitoring mailer, when a website reaches its abuse ceiling of the
 * shared outbox (its ordinary mails wait for the next day) and when the platform nears its own
 * daily ceiling. A website's 80% / 100% thresholds are not for the operator. The counting side
 * sends each threshold once a day; a mail that cannot be sent never throws.
 */

beforeEach(function (): void {
    $this->mqnPrefix = enableMonitoring();
    app()->setLocale('en');
});

afterEach(function (): void {
    forgetMonitoringKeys($this->mqnPrefix);
});

it('mails the operator when a website reaches its abuse ceiling', function (): void {
    $before = count(monitoringMails());

    event(new MailQuotaReached('site_abuse', 7, '2026-11-26', 300, 30));

    $mails = array_slice(monitoringMails(), $before);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getSubject())->toContain('#7')
        ->and($mails[0]->getTextBody())->toContain('300')
        ->and($mails[0]->getTextBody())->toContain('30');
});

it('names the limit the ceiling was worked out from, never as the one of the website\'s plan', function (string $locale, string $names, string $claim): void {
    // For a website whose plan says 0, an invitation's ceiling comes from the default limit of 30.
    $body = (string) __('monitoring.mail_quota.body.site_abuse', ['site' => 7, 'day' => '2026-11-26', 'count' => 300, 'limit' => 30], $locale);

    expect($body)->toContain($names)->not->toContain($claim)->not->toContain(':limit');
})->with([
    ['en', '30 mails a day its ceiling is worked out from', 'plan'],
    ['vi', '30 thư mỗi ngày dùng để tính trần', 'của gói'],
    ['ja', '計算に使う1日 30 通', 'プラン'],
    ['zh', '所用的每天 30 封', '套餐'],
]);

it('says a website\'s notice comes once a day for each ceiling, as an invitation may have its own', function (string $locale, string $says): void {
    expect((string) __('monitoring.mail_quota.body.site_abuse', [], $locale))->toEndWith($says);
})->with([
    ['en', 'Invitations may have a higher ceiling of their own; each ceiling is told once a day at most.'],
    ['vi', 'Lời mời có thể có trần riêng cao hơn; mỗi trần chỉ báo một lần mỗi ngày.'],
    ['ja', 'お知らせは上限ごとに1日1回までです。'],
    ['zh', '每个上限每天最多通知一次。'],
]);

it('mails the operator when the platform nears its daily ceiling', function (): void {
    $before = count(monitoringMails());

    event(new MailQuotaReached('platform_90', null, '2026-11-26', 900, 1000));

    $mails = array_slice(monitoringMails(), $before);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getTextBody())->toContain('2026-11-26');
});

it('does not mail the operator about a website reaching its own limit', function (string $threshold): void {
    $before = count(monitoringMails());

    event(new MailQuotaReached($threshold, 7, '2026-11-26', 30, 30));

    expect(monitoringMails())->toHaveCount($before);
})->with(['site_80', 'site_100']);

it('never throws when the notice cannot be sent', function (): void {
    config(['mail.mailers.monitoring.transport' => 'smtp', 'mail.mailers.monitoring.port' => 1]);
    Mail::purge('monitoring');

    expect(fn () => event(new MailQuotaReached('site_abuse', 7, '2026-11-26', 300, 30)))->not->toThrow(Throwable::class);
});
