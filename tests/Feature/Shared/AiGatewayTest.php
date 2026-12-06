<?php

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/*
 * Shared\Ai\AiGateway (AI P0, docs/notes/ai-platform.md §2.3): the one road of a website's AI calls —
 * which jobs are on, how many parts of one website and of the platform run at once, the units a
 * running part holds, and the pause after repeated failures. The provider is never called here.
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
        ->and(array_map(fn (AiTask $t): string => $t->book(), array_values(array_filter(AiTask::cases(), fn (AiTask $t): bool => $t !== AiTask::ImageGenerate))))
        ->each->toBe('words');
});

it('turns on only translation, and only while its provider has a key', function (): void {
    config(['ai.providers.anthropic.key' => '']);
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse();

    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()
        ->and(AiGateway::enabled(AiTask::SeoPair))->toBeFalse()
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

it('refuses every slot while the cache store\'s locks are not shared, or the store is down', function (): void {
    $ai = app(AiGateway::class);
    config(['cache.stores.array.driver' => 'file']);
    expect($ai->acquire(AiTask::Translate, 1))->toBeNull();

    config(['cache.stores.array.driver' => 'array']);
    Cache::partialMock()->shouldReceive('lock')->andThrow(new RuntimeException('cache down'));
    expect($ai->acquire(AiTask::Translate, 1))->toBeNull();
});

it('holds a part\'s units only when they fit beside the website\'s other running parts', function (): void {
    $ai = app(AiGateway::class);
    $a = $ai->acquire(AiTask::Translate, 1);
    $b = $ai->acquire(AiTask::Translate, 1);

    expect($ai->reserve($a, 60, 100))->toBeTrue()
        ->and(Cache::get(AiSlot::holdKey(AiTask::Translate, 1, 0)))->toBe(60)
        // 60 held by the other part: 50 more do not fit in 100
        ->and($ai->reserve($b, 50, 100))->toBeFalse()
        ->and($ai->reserve($b, 40, 100))->toBeTrue();

    // a finished part's hold goes with it
    $a->release();
    expect(Cache::get(AiSlot::holdKey(AiTask::Translate, 1, 0)))->toBeNull()
        ->and($ai->reserve($b, 100, 100))->toBeTrue();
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
    $ai = app(AiGateway::class);
    $slot = $ai->acquire(AiTask::Translate, 1);
    $read = 0;

    // read 100 left before; another part charged 60 and let its hold go since: 40 left now
    expect($ai->reserve($slot, 50, function () use (&$read): int {
        $read++;

        return 40;
    }))->toBeFalse()
        ->and($read)->toBe(1)
        ->and(Cache::get(AiSlot::holdKey(AiTask::Translate, 1, 0)))->toBeNull();
});

it('lets a database error while reading the book reach the caller, holding nothing and leaving the hold lock free', function (): void {
    $ai = app(AiGateway::class);
    $slot = $ai->acquire(AiTask::Translate, 1);

    expect(fn () => $ai->reserve($slot, 10, fn (): int => throw new QueryException('pgsql', 'select 1', [], new RuntimeException('connection lost'))))
        ->toThrow(QueryException::class);
    expect(Cache::get(AiSlot::holdKey(AiTask::Translate, 1, 0)))->toBeNull()
        ->and(Cache::lock('ai-translate:hold-guard:1', 5)->get())->toBeTrue();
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

it('lets a slot go without an error while the cache store fails, leaving the locks to expire', function (): void {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('release')->once()->andThrow(new RuntimeException('cache down'));
    $slot = new AiSlot(AiTask::Translate, 1, 0, [$lock]);
    Cache::put(AiSlot::holdKey(AiTask::Translate, 1, 0), 10, 60);

    $slot->release();
    $slot->release(); // once only: the lock is not asked twice

    expect(Cache::get(AiSlot::holdKey(AiTask::Translate, 1, 0)))->toBeNull();
});
