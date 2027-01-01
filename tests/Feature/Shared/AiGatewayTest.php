<?php

use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiHold;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Shared\Ai\AiGateway (AI P0, docs/notes/ai-platform.md §2.3): the one road of a website's AI calls —
 * which jobs are on, how many parts of one website and of the platform run at once, the units a
 * running part holds (in the pooled ledger, through Shared\Contracts\AiUsageBook), and the pause
 * after repeated failures. The provider is never called here.
 */

beforeEach(function (): void {
    Cache::flush();
    config(['bs-ai.translate.concurrent' => 2, 'bs-ai.translate.platform' => 3]);
});

it('names every job with the capability its model needs and the book it is counted in', function (): void {
    expect(AiTask::Translate->capability())->toBe('text')
        ->and(AiTask::WritePost->capability())->toBe('text_long')
        ->and(AiTask::Research->capability())->toBe('web_search')
        ->and(AiTask::ImageGenerate->capability())->toBe('image_gen')
        ->and(AiTask::ImageGenerate->book())->toBe('images')
        // a check and the learning of a manner have no name of their own in the ledgers; every other job is recorded as itself
        ->and(array_values(array_filter(AiTask::cases(), fn (AiTask $t): bool => $t->recordedAs() !== $t->value)))->toBe([AiTask::Check, AiTask::LearnVoice])
        ->and([AiTask::Check->recordedAs(), AiTask::LearnVoice->recordedAs()])->toBe(['rewrite', 'write_post'])
        ->and(array_map(fn (AiTask $t): string => $t->book(), array_values(array_filter(AiTask::cases(), fn (AiTask $t): bool => $t !== AiTask::ImageGenerate))))
        ->each->toBe('words');
});

it('turns on only translation and the search title suggestion, and only while their provider has a key', function (): void {
    config(['ai.providers.anthropic.key' => '']);
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()
        ->and(AiGateway::enabled(AiTask::SeoPair))->toBeFalse();

    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()
        ->and(AiGateway::enabled(AiTask::SeoPair))->toBeTrue()
        ->and(AiGateway::enabled(AiTask::WritePost))->toBeFalse()
        ->and(AiGateway::enabled(AiTask::Rewrite))->toBeFalse()
        ->and(AiGateway::enabled(AiTask::Check))->toBeFalse()
        ->and(AiGateway::enabled(AiTask::ImageGenerate))->toBeFalse();
});

it('sends at once no more parts than a website or the platform may run', function (): void {
    expect(AiGateway::parts(AiTask::Translate))->toBe(2);

    config(['bs-ai.translate.platform' => 1]);
    expect(AiGateway::parts(AiTask::Translate))->toBe(1);

    config(['bs-ai.translate.concurrent' => 50, 'bs-ai.translate.platform' => 50]);
    expect(AiGateway::perSite(AiTask::Translate))->toBe(8);

    config(['bs-ai.translate.concurrent' => 0, 'bs-ai.translate.platform' => 0]);
    expect(AiGateway::parts(AiTask::Translate))->toBe(1);
});

it('gives each website its own slots and the platform a shared cap, and frees them on release', function (): void {
    $ai = app(AiGateway::class);

    $a = $ai->acquire(AiTask::Translate, 1);
    $b = $ai->acquire(AiTask::Translate, 1);
    expect($a)->toBeInstanceOf(AiSlot::class)->and($b)->toBeInstanceOf(AiSlot::class)
        ->and([$a->index, $b->index])->toBe([0, 1])
        // the website's two slots are taken
        ->and($ai->acquire(AiTask::Translate, 1))->toBeNull();

    // another website has its own; the platform's third slot is the last one
    $c = $ai->acquire(AiTask::Translate, 2);
    expect($c)->toBeInstanceOf(AiSlot::class)
        ->and($ai->acquire(AiTask::Translate, 3))->toBeNull();

    $a->release();
    $a->release(); // once only
    expect($ai->acquire(AiTask::Translate, 3))->toBeInstanceOf(AiSlot::class);
});

it('lets a part cost nothing only for a written post and the question of a check', function (): void {
    seedTenancy();
    resetAiLedger();
    $ai = app(AiGateway::class);
    foreach ([[AiTask::Translate, AiReserve::Busy], [AiTask::Rewrite, AiReserve::Busy], [AiTask::WritePost, AiReserve::Held], [AiTask::Check, AiReserve::Held]] as [$task, $answer]) {
        $slot = $ai->acquire($task, 1);
        expect(app(Tenancy::class)->enter(1, fn (): AiReserve => $ai->reserve($slot, 0, 100)))->toBe($answer)
            ->and($slot->hold() === null)->toBe($answer === AiReserve::Busy);
        app(Tenancy::class)->enter(1, fn () => $slot->release());
    }
    expect(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});

it('refuses every slot while the cache store\'s locks are not shared, or the store is down', function (): void {
    $ai = app(AiGateway::class);
    config(['cache.stores.array.driver' => 'file']);
    expect($ai->acquire(AiTask::Translate, 1))->toBeNull();

    config(['cache.stores.array.driver' => 'array']);
    Cache::partialMock()->shouldReceive('lock')->andThrow(new RuntimeException('cache down'));
    expect($ai->acquire(AiTask::Translate, 1))->toBeNull();
});

it('holds a part\'s units only when they fit beside the subscription\'s other running parts', function (): void {
    // adapted: a hold is a row of the pooled ledger (ai_usage_holds), committed at once, no longer a
    // cache value; reserve() takes the subscription's limit instead of what was left
    seedTenancy(); // tenant 1: sites 1 and 2
    resetAiLedger();
    $ai = app(AiGateway::class);
    $a = $ai->acquire(AiTask::Translate, 1);
    $b = $ai->acquire(AiTask::Translate, 1);
    $holds = fn (): array => DB::connection('pgsql_admin')->table('ai_usage_holds')->orderBy('id')->pluck('units', 'site_id')->all();

    app(Tenancy::class)->enter(1, function () use ($ai, $a, $b, $holds): void {
        expect($ai->reserve($a, 60, 100))->toBe(AiReserve::Held)
            ->and($a->hold()?->units)->toBe(60)
            ->and($a->hold()?->seconds)->toBe(AiGateway::holdSeconds(AiTask::Translate))
            ->and($holds())->toBe([1 => 60])
            // 60 held by the other part: 50 more do not fit in 100
            ->and($ai->reserve($b, 50, 100))->toBe(AiReserve::Full)
            ->and($b->hold())->toBeNull()
            ->and($ai->reserve($b, 40, 100))->toBe(AiReserve::Held);
    });

    // a finished part's hold goes with it, and the room is the other website's of the same customer
    app(Tenancy::class)->enter(1, fn () => $a->release());
    $c = $ai->acquire(AiTask::Translate, 2);
    expect($holds())->toBe([1 => 40])
        ->and(app(Tenancy::class)->enter(2, fn () => $ai->reserve($c, 61, 100)))->toBe(AiReserve::Full)
        ->and(app(Tenancy::class)->enter(2, fn () => $ai->reserve($c, 60, 100)))->toBe(AiReserve::Held);
    app(Tenancy::class)->enter(1, fn () => $b->release());
    app(Tenancy::class)->enter(2, fn () => $c->release());
    expect($holds())->toBe([]);
});

it('answers «cannot say» when the book cannot be reached, holding nothing', function (): void {
    seedTenancy();
    resetAiLedger();
    $ai = app(AiGateway::class);
    $slot = $ai->acquire(AiTask::Translate, 1);

    // outside a website context the ledger refuses: the caller refuses as busy
    expect($ai->reserve($slot, 10, 100))->toBe(AiReserve::Busy)
        ->and($slot->hold())->toBeNull();
    $slot->release();
});

it('pauses a website after five calls that wrote nothing', function (): void {
    $ai = app(AiGateway::class);
    expect($ai->pausedFor(AiTask::Translate, 1))->toBe(0);

    for ($i = 0; $i < 5; $i++) {
        $ai->failed(AiTask::Translate, 1);
    }
    expect($ai->pausedFor(AiTask::Translate, 1))->toBeGreaterThan(0)
        ->and($ai->pausedFor(AiTask::Translate, 2))->toBe(0);
});

it('reads the book under the hold lock when given a closure, so a charge made since an earlier read is seen', function (): void {
    // adapted to the ledger (PR #1266): the hold reads the pooled book in the database at the moment
    // it is taken, under the subscription's hold lock, so there is no earlier read to pass as a closure
    seedTenancy();
    resetAiLedger();
    $ai = app(AiGateway::class);
    $slot = $ai->acquire(AiTask::Translate, 1);

    // another part (site 2, the same customer) charged 60 of 100 since the editor read 100 left
    app(Tenancy::class)->enter(2, function (): void {
        $ulid = (string) Str::ulid();
        app(AiUsageLedger::class)->settle(new AiAttempt(
            ulid: $ulid, requestUlid: $ulid, attempt: 1, task: 'translate', channelId: 0, keyId: null, status: 'ok',
            period: app(AiUsageBook::class)->period(), book: 'words', units: 60, limit: 100,
        ));
    });

    expect(app(Tenancy::class)->enter(1, fn (): AiReserve => $ai->reserve($slot, 50, 100)))->toBe(AiReserve::Full)
        ->and($slot->hold())->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
    $slot->release();
});

it('lets a database error while reading the book reach the caller, holding nothing and leaving the hold lock free', function (): void {
    // adapted to the ledger (PR #1266): the book is Shared\Contracts\AiUsageBook; a lock wait is «busy»
    $book = new class implements AiUsageBook
    {
        public string $state = 'XX000';

        public function period(): string
        {
            return now()->startOfMonth()->toDateString();
        }

        public function pool(string $book, string $period): array
        {
            return ['used' => 0, 'held' => 0];
        }

        public function hold(AiHold $hold): ?int
        {
            $e = new QueryException('pgsql', 'select 1', [], new RuntimeException('connection lost'));
            $e->errorInfo = [$this->state, 7, 'connection lost'];

            throw $e;
        }

        public function refusedByExpiry(AiHold $hold): bool
        {
            return false;
        }

        public function settle(AiHold $hold, string $attemptUlid, string $status, int $units, ?string $errorCode = null, ?int $latencyMs = null, int $inputTokens = 0, int $outputTokens = 0, int $costMicroUsd = 0, int $cacheReadTokens = 0, int $cacheWriteTokens = 0, ?int $channelId = null, ?int $keyId = null): ?int
        {
            return null;
        }

        public function release(AiHold $hold): void {}
    };
    app()->instance(AiUsageBook::class, $book);
    $ai = app(AiGateway::class);
    $slot = $ai->acquire(AiTask::Translate, 1);

    expect(fn () => $ai->reserve($slot, 10, 100))->toThrow(QueryException::class);
    expect($slot->hold())->toBeNull();

    // waiting too long for another part's hold is «busy», not an error
    $book->state = '55P03';
    expect($ai->reserve($slot, 10, 100))->toBe(AiReserve::Busy)
        ->and($slot->hold())->toBeNull();
    $slot->release();
});

it('runs one part per job at a time, the job\'s lock going with the slot', function (): void {
    $ai = app(AiGateway::class);
    $a = $ai->acquire(AiTask::Translate, 1, '7:en');

    expect($a)->not->toBeNull()
        ->and($ai->acquire(AiTask::Translate, 1, '7:en'))->toBeNull()
        ->and($b = $ai->acquire(AiTask::Translate, 1, '7:ja'))->not->toBeNull();

    $b?->release();
    $a?->release();
    expect($ai->acquire(AiTask::Translate, 1, '7:en'))->not->toBeNull();
});

it('keeps a slot\'s locks past the longest its calls can run, the provider\'s one wait before a retry included', function (AiTask $task, int $budget, int $timeout): void {
    config(["bs-ai.{$task->value}.budget" => $budget, "bs-ai.{$task->value}.timeout" => $timeout, "bs-ai.{$task->value}.platform" => 1]);
    // the budget, one more call of `timeout` after laravel/ai's wait of up to 10 s, then 15 s for the rest
    $seconds = $budget + $timeout + 10 + 15;
    expect(AiGateway::lockSeconds($task))->toBe($seconds)
        ->and(AiGateway::holdSeconds($task))->toBe($seconds + 120);

    $ai = app(AiGateway::class);
    $slot = $ai->acquire($task, 1, 'job');
    expect($slot)->not->toBeNull();
    // a part that never lets go: its job and the platform's one slot stay taken until the locks run out
    $this->travel($seconds - 1)->seconds();
    expect($ai->acquire($task, 1, 'job'))->toBeNull()->and($ai->acquire($task, 2, 'other'))->toBeNull();
    $this->travel(2)->seconds();
    expect($ai->acquire($task, 1, 'job'))->not->toBeNull();
})->with([
    'translation' => [AiTask::Translate, 25, 20],
    'search title and description' => [AiTask::SeoPair, 12, 10],
    'editing a text' => [AiTask::Rewrite, 150, 90],
    'checking a text' => [AiTask::Check, 45, 30],
]);

it('lets a slot go without an error while the cache store fails, leaving the locks to expire', function (): void {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('release')->once()->andThrow(new RuntimeException('cache down'));
    // adapted: the slot holds no cache value any more (its hold lives in the ledger and expires)
    $slot = new AiSlot(AiTask::Translate, 1, 0, [$lock]);

    $slot->release();
    $slot->release(); // once only: the lock is not asked twice

    expect(true)->toBeTrue();
});

it('says of every job whether a web request waits for it or it runs on the queue', function (): void {
    $queued = [AiTask::Rewrite, AiTask::Check, AiTask::LearnVoice, AiTask::WritePost];

    expect(array_values(array_filter(AiTask::cases(), fn (AiTask $task): bool => ! $task->waitsInRequest())))->toBe($queued);
});

it('refuses a job a web request waits for while every place of the long waits is taken, holding nothing', function (AiTask $task): void {
    $ai = app(AiGateway::class);
    $held = holdWaitingPlaces(WaitingPlaces::PLACES);
    expect($ai->acquire($task, 1, 'job'))->toBeNull();

    // one place comes free: the same job of the same website runs, so the refusal kept none of its locks
    WaitingPlaces::giveBack($held[0]);
    config(["bs-ai.{$task->value}.platform" => 1]);
    $slot = $ai->acquire($task, 1, 'job');
    expect($slot)->toBeInstanceOf(AiSlot::class)->and(freeWaitingPlaces())->toBe(0);

    $slot?->release();
    expect(freeWaitingPlaces())->toBe(1);
})->with(['translation' => AiTask::Translate, 'search title and description' => AiTask::SeoPair]);

it('refuses a website whose other long waits hold its most places, and still serves another one', function (): void {
    $ai = app(AiGateway::class);
    foreach (range(1, WaitingPlaces::PER_SITE) as $ignored) {
        expect(WaitingPlaces::take(1, 3600))->toHaveCount(2);
    }

    expect($ai->acquire(AiTask::Translate, 1, 'job'))->toBeNull()
        ->and($ai->acquire(AiTask::Translate, 2, 'job'))->toBeInstanceOf(AiSlot::class);
});

it('never refuses a job of the queue for want of a place, nor takes one for it', function (AiTask $task): void {
    $held = holdWaitingPlaces(WaitingPlaces::PLACES);
    expect(app(AiGateway::class)->acquire($task, 1, 'job'))->toBeInstanceOf(AiSlot::class);

    array_walk($held, WaitingPlaces::giveBack(...));
    expect(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);
})->with([AiTask::WritePost, AiTask::Rewrite, AiTask::Check, AiTask::LearnVoice]);

it('asks for a place only once the job is within its own limits', function (): void {
    config(['bs-ai.translate.concurrent' => 1, 'bs-ai.translate.platform' => 2]);
    $ai = app(AiGateway::class);
    $ai->acquire(AiTask::Translate, 1, 'job');
    $asked = [];
    $cache = Cache::getFacadeRoot();
    Cache::partialMock()->shouldReceive('lock')->andReturnUsing(function (string $name, int $seconds) use ($cache, &$asked): Lock {
        $asked[] = $name;

        return $cache->lock($name, $seconds);
    });
    $places = function () use (&$asked): array {
        return array_values(array_filter($asked, fn (string $name): bool => str_starts_with($name, WaitingPlaces::KEY)));
    };

    // the same job, the website's one slot, then the platform's two
    expect($ai->acquire(AiTask::Translate, 1, 'job'))->toBeNull()->and($ai->acquire(AiTask::Translate, 1, 'other'))->toBeNull()
        ->and($places())->toBe([])
        ->and($ai->acquire(AiTask::Translate, 2))->not->toBeNull()->and($places())->not->toBe([]);
    $asked = [];
    expect($ai->acquire(AiTask::Translate, 3))->toBeNull()->and($asked)->not->toBe([])->and($places())->toBe([]);
});

it('keeps the place of a part that never lets go as long as its slot', function (): void {
    app(AiGateway::class)->acquire(AiTask::Translate, 1);

    $this->travel(AiGateway::lockSeconds(AiTask::Translate) - 1)->seconds();
    expect(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES - 1);
    $this->travel(2)->seconds();
    expect(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);
});

it('lets every lock go when the cache store fails while a place is taken', function (): void {
    $cache = Cache::getFacadeRoot();
    $mock = Cache::partialMock();
    $mock->shouldReceive('lock')->andReturnUsing(fn (string $name, int $seconds): Lock => str_starts_with($name, WaitingPlaces::KEY)
        ? throw new RuntimeException('cache down')
        : $cache->lock($name, $seconds));
    expect(app(AiGateway::class)->acquire(AiTask::SeoPair, 1, 'job'))->toBeNull();

    Cache::swap($cache);
    expect(app(AiGateway::class)->acquire(AiTask::SeoPair, 1, 'job'))->toBeInstanceOf(AiSlot::class);
});
