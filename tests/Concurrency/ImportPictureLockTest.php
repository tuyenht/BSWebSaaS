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

it('stores nothing while another call holds the picture', function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    Exceptions::fake();
    $address = 'https://93.184.216.34/anh.png';
    // an answer of its own for each call: one that was read is empty for the next
    Http::fake(fn () => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true)));
    $writer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($writer, 'picture-racer', ['media.view', 'media.upload']));
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
        if ($event->connectionName !== 'pgsql_admin' && $event->connection->transactionLevel() === 1) {
            $event->connection->statement("set local lock_timeout = '300ms'");
        }
    });
    $import = fn (): array => array_map(
        static fn ($item): array => [$item->outcome->value, $item->code?->value],
        app(ImportImages::class)->handle(1, new ImportBatch(ImportSource::WpRest, ImportChannel::Mcp, 'old.example', [new ImportedPicture($address)]), $writer->fresh())->items,
    );

    $first = DB::connection('pgsql_admin');
    $first->beginTransaction();
    try {
        $first->insert("insert into import_items (ulid, site_id, item_kind, locale, source_key, source_url, status) values (?, 1, 'media', '', decode(?, 'hex'), ?, 'failed')", [
            (string) Str::ulid(), SourceAddress::of($address)?->key, $address,
        ]);
        $meanwhile = $import();
        $stored = Storage::disk('r2')->allFiles();
    } finally {
        $first->rollBack();
    }

    expect($meanwhile)->toBe([['failed', 'fault']])
        ->and($stored)->toBe([])
        ->and($import())->toBe([['created', null]])
        ->and(Storage::disk('r2')->allFiles())->toHaveCount(1);
});
