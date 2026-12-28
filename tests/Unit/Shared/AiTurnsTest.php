<?php

declare(strict_types=1);

use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiTurns;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;

/*
 * The marks of those who found no slot (AiTurns): whether somebody else waits, and nothing about who.
 */

beforeEach(function (): void {
    Container::setInstance($app = new Container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $app->instance('cache', $this->cache = new Repository(new ArrayStore));
    CarbonImmutable::setTestNow('2026-12-25 03:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    Container::setInstance(null);
});

it('sees somebody else wait, never the one who asks, and each job of its own', function (): void {
    [$a, $b] = [AiTurns::who(1, 7), AiTurns::who(2, 7)];
    AiTurns::waits(AiTask::Rewrite, $a);

    expect(AiTurns::othersWait(AiTask::Rewrite, $a))->toBeFalse()
        ->and(AiTurns::othersWait(AiTask::Rewrite, $b))->toBeTrue()
        ->and(AiTurns::othersWait(AiTask::Rewrite, AiTurns::who(1, 8)))->toBeTrue()
        ->and(AiTurns::othersWait(AiTask::Check, $b))->toBeFalse();
    AiTurns::came(AiTask::Rewrite, $a);
    expect(AiTurns::othersWait(AiTask::Rewrite, $b))->toBeFalse();
});

it('still sees another when the one who asks marked last, however many came before', function (): void {
    foreach ([1, 2, 3, 4, 3] as $site) {
        AiTurns::waits(AiTask::Rewrite, AiTurns::who($site, 1));
    }

    expect(AiTurns::othersWait(AiTask::Rewrite, AiTurns::who(3, 1)))->toBeTrue()
        ->and(Cache::get('ai-rewrite:waits'))->toHaveCount(2);
});

it('forgets who no longer tries, after longer than anybody is put back for', function (): void {
    AiTurns::waits(AiTask::Rewrite, AiTurns::who(1, 1));
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(14));
    expect(AiTurns::othersWait(AiTask::Rewrite, AiTurns::who(2, 1)))->toBeTrue();
    AiTurns::waits(AiTask::Rewrite, AiTurns::who(3, 1));
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(6));
    // the first one's time is over, the second one's is not
    expect(AiTurns::othersWait(AiTask::Rewrite, AiTurns::who(3, 1)))->toBeFalse()
        ->and(AiTurns::othersWait(AiTask::Rewrite, AiTurns::who(1, 1)))->toBeTrue();
});
