<?php

use App\Modules\Shared\Support\WaitingPlaces;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Symfony\Component\Yaml\Yaml;

/*
 * Shared\Support\WaitingPlaces: every long wait inside a web request shares one number of places, so pages
 * always have a worker. Each kind of wait has its own test of how it uses them beside its other tests.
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
    expect($held)->each->toBeInstanceOf(Lock::class)
        ->and(WaitingPlaces::take(60))->toBeNull();

    WaitingPlaces::giveBack($held[1]);
    expect(freeWaitingPlaces())->toBe(1)
        ->and(WaitingPlaces::take(60))->toBeInstanceOf(Lock::class)
        ->and(WaitingPlaces::take(60))->toBeNull();
});

it('takes a place back by itself after the time its caller gave, and no sooner', function (): void {
    WaitingPlaces::take(30);
    WaitingPlaces::take(70);

    $this->travel(29)->seconds();
    expect(freeWaitingPlaces())->toBe(1);
    $this->travel(2)->seconds();
    expect(freeWaitingPlaces())->toBe(2);
    $this->travel(40)->seconds();
    expect(freeWaitingPlaces())->toBe(3);
});

it('leaves the place of another wait alone when one that ran out is given back', function (): void {
    $late = WaitingPlaces::take(30);
    $this->travel(31)->seconds();
    holdWaitingPlaces(WaitingPlaces::PLACES);

    WaitingPlaces::giveBack($late);
    expect(freeWaitingPlaces())->toBe(0);
});

it('reports a release that fails, and throws nothing', function (): void {
    Exceptions::fake();
    $place = Mockery::mock(Lock::class);
    $place->shouldReceive('release')->once()->andThrow(new RuntimeException('the cache went away'));

    WaitingPlaces::giveBack($place);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the cache went away');
});

it('gives no place while the locks of the cache store are not shared by every worker', function (): void {
    Exceptions::fake();
    config(['cache.stores.array.driver' => 'file']);

    expect(WaitingPlaces::take(60))->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});
