<?php

declare(strict_types=1);

use App\Modules\Monitoring\Jobs\SendErrorNotice;
use App\Modules\Monitoring\Listeners\TellOperatorAboutAiCeiling;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * The operator hears, on the monitoring mailer, when an AI provider nears its daily spending ceiling and when it
 * reaches it. The spending side sends each once a day; a mail that cannot be sent is tried again and never throws.
 */

beforeEach(function (): void {
    $this->acnPrefix = enableMonitoring();
    app()->setLocale('en');
});

afterEach(function (): void {
    forgetMonitoringKeys($this->acnPrefix);
});

it('mails the operator the provider, the percent and the ceiling, in the language of the notices', function (string $threshold, int $spent, int $ceiling, string $percent, string $usd): void {
    $before = count(monitoringMails());

    app(TellOperatorAboutAiCeiling::class)->handle(new AiDailyCeilingReached($threshold, 'Claude A', '2027-03-10', $spent, $ceiling));

    $mails = array_slice(monitoringMails(), $before);
    expect($mails)->toHaveCount(1);
    $replace = ['provider' => 'Claude A', 'day' => '2027-03-10', 'percent' => $percent, 'ceiling' => $usd];
    expect($mails[0]->getSubject())->toBe(__("monitoring.ai_ceiling.subject.{$threshold}", $replace, 'vi'))->toContain('Claude A')
        ->and($mails[0]->getTextBody())->toBe(__("monitoring.ai_ceiling.body.{$threshold}", $replace, 'vi'))->toContain("{$percent}%")->toContain("{$usd} USD");
})->with([
    ['near', 8_499_999, 10_000_000, '84', '10'],
    ['reached', 10_512_345, 10_500_000, '100', '10,5'],
    ['reached', 2_469_000_000, 1_234_000_001, '200', '1.234,000001'],
]);

it('says in every language what stops and until when, and fills every blank', function (string $locale, string $hour): void {
    foreach (['near', 'reached'] as $threshold) {
        $body = (string) __("monitoring.ai_ceiling.body.{$threshold}", ['provider' => 'P', 'day' => 'D', 'percent' => '80', 'ceiling' => '10'], $locale);
        expect($body)->toContain('00:00 UTC')->toContain($hour)->toContain((string) __('admin.aic.title', [], $locale))->not->toMatch('/:[a-z]+/');
    }
})->with([['en', '7 a.m.'], ['vi', '7 giờ sáng'], ['ja', '午前7時'], ['zh', '早上 7 点']]);

it('tries a notice that cannot be sent twice more, then writes it to the log, and never throws', function (int $attempt, ?int $wait): void {
    Mail::shouldReceive('mailer')->andThrow(new RuntimeException('down'));
    Log::spy();
    $listener = app(TellOperatorAboutAiCeiling::class)->withFakeQueueInteractions();
    $listener->job->attempts = $attempt;

    $listener->handle(new AiDailyCeilingReached('reached', 'Claude A', '2027-03-10', 5, 5));
    if ($wait === null) {
        $listener->assertNotReleased();
        Log::shouldHaveReceived('warning')->once();
    } else {
        $listener->assertReleased($wait);
        Log::shouldNotHaveReceived('warning');
    }
})->with([[1, 60], [2, 600], [3, null]]);

it('waits on the queue of the notices, never in the request that crossed the ceiling', function (): void {
    Queue::fake();

    event(new AiDailyCeilingReached('reached', 'Claude A', '2027-03-10', 5, 5));
    Queue::assertPushedOn('monitoring', CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === TellOperatorAboutAiCeiling::class && $job->tries === 3);
    expect(Queue::pushed(CallQueuedListener::class))->toHaveCount(1)
        ->and(app(TellOperatorAboutAiCeiling::class)->connection)->toBe(SendErrorNotice::CONNECTION);
});

it('sends nothing while the notices are off', function (): void {
    config(['monitoring.to' => '']);
    Queue::fake();

    event(new AiDailyCeilingReached('reached', 'Claude A', '2027-03-10', 5, 5));
    Queue::assertNothingPushed();
});
