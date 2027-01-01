<?php

use App\Modules\Shared\Support\WaitingPlaces;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Symfony\Component\Yaml\Yaml;

/*
 * Shared\Support\WaitingPlaces: the long waits it counts share one number of places, so together they leave a
 * worker for pages. Each kind of wait has its own test of how it uses them beside its other tests.
 */

beforeEach(function (): void {
    Cache::flush();
});

it('has one place fewer than production has web workers', function (): void {
    $compose = Yaml::parseFile(base_path('docker-compose.prod.yml'), Yaml::PARSE_CUSTOM_TAGS);
    preg_match_all('/--workers=(\d+)/', (string) json_encode($compose), $workers);

    expect($workers[1])->toBe([(string) (WaitingPlaces::PLACES + 1)]);
});

it('gives its places and then none, without waiting, and a place given back is free again', function (): void {
    $held = holdWaitingPlaces(WaitingPlaces::PLACES);
    expect($held)->each->toHaveCount(2)
        ->and(WaitingPlaces::take(1, 60))->toBeNull();

    WaitingPlaces::giveBack($held[1]);
    expect(freeWaitingPlaces())->toBe(1)
        ->and(WaitingPlaces::take(1, 60))->toHaveCount(2)
        ->and(WaitingPlaces::take(2, 60))->toBeNull();
});

it('lets one website hold all places but one, and another one still gets that', function (): void {
    $own = array_map(fn (): ?array => WaitingPlaces::take(1, 60), range(1, WaitingPlaces::PER_SITE));
    expect($own)->each->toHaveCount(2)->and(WaitingPlaces::PER_SITE)->toBeLessThan(WaitingPlaces::PLACES)
        ->and(WaitingPlaces::take(1, 60))->toBeNull();

    $other = WaitingPlaces::take(2, 60);
    expect($other)->toHaveCount(2);

    // every place is taken: a refusal keeps nothing of the website's own number
    expect(WaitingPlaces::take(3, 60))->toBeNull()->and(Cache::lock(WaitingPlaces::KEY.'site:3:0', 1)->get())->toBeTrue();

    WaitingPlaces::giveBack($own[0]);
    WaitingPlaces::giveBack($other);
    expect(WaitingPlaces::take(1, 60))->toHaveCount(2)->and(WaitingPlaces::take(1, 60))->toBeNull();
});

it('keeps nothing of a website when the cache store fails between its lock and the platform\'s', function (): void {
    $cache = Cache::getFacadeRoot();
    Cache::partialMock()->shouldReceive('lock')->andReturnUsing(fn (string $name, int $seconds): Lock => str_starts_with($name, WaitingPlaces::KEY.'site:')
        ? $cache->lock($name, $seconds)
        : throw new RuntimeException('cache down'));
    expect(fn () => WaitingPlaces::take(1, 60))->toThrow(RuntimeException::class, 'cache down');

    Cache::swap($cache);
    expect(Cache::lock(WaitingPlaces::KEY.'site:1:0', 1)->get())->toBeTrue();
});

it('gives the last lock back first', function (): void {
    $order = [];
    $lock = function (string $name) use (&$order): Lock {
        $mock = Mockery::mock(Lock::class);
        $mock->shouldReceive('release')->once()->andReturnUsing(function () use ($name, &$order): bool {
            $order[] = $name;

            return true;
        });

        return $mock;
    };

    WaitingPlaces::giveBack([$lock('first'), $lock('second'), $lock('last')]);
    expect($order)->toBe(['last', 'second', 'first']);
});

it('takes a place back by itself after the time its caller gave, and no sooner', function (): void {
    WaitingPlaces::take(1, 30);
    WaitingPlaces::take(2, 70);

    $this->travel(29)->seconds();
    expect(freeWaitingPlaces())->toBe(1);
    $this->travel(2)->seconds();
    expect(freeWaitingPlaces())->toBe(2);
    $this->travel(40)->seconds();
    expect(freeWaitingPlaces())->toBe(3);
});

it('leaves the place of another wait alone when one that ran out is given back', function (): void {
    $late = WaitingPlaces::take(1, 30);
    $this->travel(31)->seconds();
    holdWaitingPlaces(WaitingPlaces::PLACES);

    WaitingPlaces::giveBack($late);
    expect(freeWaitingPlaces())->toBe(0);
});

it('reports a release that fails, and throws nothing', function (): void {
    Exceptions::fake();
    $broken = Mockery::mock(Lock::class);
    $broken->shouldReceive('release')->once()->andThrow(new RuntimeException('the cache went away'));
    $good = Mockery::mock(Lock::class);
    $good->shouldReceive('release')->once()->andReturnTrue();

    WaitingPlaces::giveBack([$good, $broken]);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the cache went away');
});

it('gives no place while the locks of the cache store are not shared by every worker', function (): void {
    Exceptions::fake();
    config(['cache.stores.array.driver' => 'file']);

    expect(WaitingPlaces::take(1, 60))->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});
