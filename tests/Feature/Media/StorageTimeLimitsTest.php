<?php

use App\Modules\Admin\Jobs\MakeSiteExport;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\LocalServer;

/*
 * The storage disks give up a call that stands still, never one that is slow but moving. Against small servers of
 * the tests' own, with the disks' own options; only the seconds a call may stand still are made short.
 */

/** Seconds by which cURL gives up later a call that had moved something: its speed is taken over the last few. */
const STL_AFTERGLOW = 6.5;

$slowStorage = null;

beforeAll(function () use (&$slowStorage): void {
    $slowStorage = LocalServer::start('slow-fixture-server.php');
});

afterAll(function () use (&$slowStorage): void {
    $slowStorage?->stop();
    $slowStorage = null;
});

beforeEach(function () use (&$slowStorage): void {
    $this->server = $slowStorage;
});

/** The configured disk $name at 127.0.0.1:$port, whose calls may stand still for $still seconds. */
function stlDisk(string $name, int $port, int $still = 2): Filesystem
{
    $disk = config('filesystems.disks.'.$name);
    expect($disk['http']['curl'] ?? [])->toHaveKey(CURLOPT_LOW_SPEED_TIME);
    $disk['http']['curl'][CURLOPT_LOW_SPEED_TIME] = $still;

    return Storage::build(['key' => 'k', 'secret' => 's', 'bucket' => 'b', 'region' => 'auto', 'endpoint' => 'http://127.0.0.1:'.$port] + $disk);
}

it('gives up a call that stands still, after one more try', function (string $name, string $call): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');    // nobody answers what it takes
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
    $disk = stlDisk($name, $port, still: 1);

    $began = hrtime(true);
    $answer = $call === 'upload' ? $disk->put('a.txt', str_repeat('a', 100)) : $disk->get('a.txt');
    $seconds = (hrtime(true) - $began) / 1e9;
    $tries = 0;
    while (@stream_socket_accept($silent, 0) !== false) {
        $tries++;
    }

    expect($answer)->toBeIn([false, null])
        ->and($tries)->toBe(2)
        ->and($seconds)->toBeGreaterThan(1.5)->toBeLessThan(2 * (1 + STL_AFTERGLOW));
})->with(['r2', 'leads', 'exports'])->with(['upload', 'download']);

it('lets a slow download that keeps moving go on past that time', function (): void {
    $began = hrtime(true);
    $bytes = stlDisk('r2', $this->server->ports['gives'])->get('a.txt');

    expect(strlen((string) $bytes))->toBe(4000)
        ->and((hrtime(true) - $began) / 1e9)->toBeGreaterThan(2.5);
});

it('lets a slow upload that keeps moving go on past that time', function (): void {
    $began = hrtime(true);

    expect(stlDisk('exports', $this->server->ports['takes'])->put('a.zip', str_repeat('a', 14 * 1024 * 1024)))->toBeTrue()
        ->and((hrtime(true) - $began) / 1e9)->toBeGreaterThan(3.0);
});

it('holds no whole call to a time, and ends one that stands still twice within the page or the job that waits', function (string $name, Closure $longest): void {
    $disk = config('filesystems.disks.'.$name);

    expect($disk['http'])->not->toHaveKey('timeout')
        ->and($disk['http']['connect_timeout'])->toBeGreaterThan(0)
        ->and(($disk['retries'] + 1) * ($disk['http']['curl'][CURLOPT_LOW_SPEED_TIME] + STL_AFTERGLOW))->toBeLessThan($longest());
})->with([
    'r2' => ['r2', fn (): int => config('octane.max_execution_time')],
    'leads' => ['leads', fn (): int => config('octane.max_execution_time')],
    'exports' => ['exports', fn (): int => new ReflectionClass(MakeSiteExport::class)->getProperty('timeout')->getDefaultValue()],
]);
