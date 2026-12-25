<?php

use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportImages;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportSource;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Two calls bring in the same picture at once: the picture's row is taken before anything is stored, so
 * the second waits for the first. Staged on two real connections: the first's row is written on
 * pgsql_admin and left uncommitted while the second call runs with a short lock_timeout.
 */

/** @param  Closure(string): int  $status  what the old website answers for an address */
function iplkReady(Closure $status): Closure
{
    truncateRbac();
    seedTenancy();
    test()->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    Exceptions::fake();
    // an answer of its own for each call: one that was read is empty for the next
    Http::fake(fn (Request $request) => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true), $status($request->url())));
    $writer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($writer, 'picture-racer', ['media.view', 'media.upload']));
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
        if ($event->connectionName !== 'pgsql_admin' && $event->connection->transactionLevel() === 1) {
            $event->connection->statement("set local lock_timeout = '300ms'");
        }
    });

    return fn (string $address): array => array_map(
        static fn ($item): array => [$item->outcome->value, $item->code?->value],
        app(ImportImages::class)->handle(1, new ImportBatch(ImportSource::WpRest, ImportChannel::Mcp, 'old.example', [new ImportedPicture($address)]), $writer->fresh())->items,
    );
}

/** The row of an address no picture could be had from, written on the first call's connection. */
function iplkFailed(string $address): void
{
    DB::connection('pgsql_admin')->insert("insert into import_items (ulid, site_id, item_kind, locale, source_key, source_url, status) values (?, 1, 'media', '', decode(?, 'hex'), ?, 'failed')", [
        (string) Str::ulid(), SourceAddress::of($address)?->key, $address,
    ]);
}

it('stores nothing while another call holds the picture', function (): void {
    $address = 'https://93.184.216.34/anh.png';
    $import = iplkReady(static fn (): int => 200);

    $first = DB::connection('pgsql_admin');
    $first->beginTransaction();
    try {
        iplkFailed($address);
        $meanwhile = $import($address);
        $stored = Storage::disk('r2')->allFiles();
    } finally {
        $first->rollBack();
    }

    expect($meanwhile)->toBe([['failed', 'fault']])
        ->and($stored)->toBe([])
        ->and($import($address))->toBe([['created', null]])
        ->and(Storage::disk('r2')->allFiles())->toHaveCount(1);
});

it('does not wait for another address of the picture that another call holds', function (): void {
    [$original, $written] = ['https://93.184.216.34/anh.png', 'https://93.184.216.34/anh-300x200.png'];
    $import = iplkReady(static fn (string $url): int => $url === $original ? 404 : 200);
    iplkFailed($original);

    $first = DB::connection('pgsql_admin');
    $first->beginTransaction();
    try {
        $first->select("select id from import_items where status = 'failed' for update");
        $meanwhile = $import($written);
    } finally {
        $first->rollBack();
    }
    $left = $first->table('import_items')->orderBy('id')->pluck('status')->all();

    expect($meanwhile)->toBe([['created', null]])
        // the row it did not wait for says what it said
        ->and($left)->toBe(['failed', 'created'])
        ->and($import($written))->toBe([['skipped', 'already_here']]);
});
