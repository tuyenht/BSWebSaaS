<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * The "in use" rows of pictures in product descriptions against what runs beside their writers, staged
 * on two real connections: the rival runs on pgsql_admin with a short lock_timeout, so nothing here can
 * wait for ever.
 */

beforeEach(function (): void {
    seedTenancy();
    Storage::fake('r2');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://files.test']);
    $this->file = app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => 'a', 'hash' => hash('sha256', 'a'), 'storage_key' => 'aaaaaa/a-ab12.png',
        'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
    ]));
    $this->html = '<p><img src="https://files.test/aaaaaa/a-ab12.png" alt="" /></p>';
    $this->product = app(Tenancy::class)->enter(1, function (): Product {
        $product = Product::query()->create(['status' => 'published']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => '<p>Chữ</p>']);

        return $product;
    });
});

/** Whether the rival could not have its row: it was held. Any other error is thrown. */
function pduLockedOut(Closure $rival): bool
{
    $admin = DB::connection('pgsql_admin');

    try {
        $admin->transaction(function () use ($admin, $rival): void {
            $admin->statement("SET LOCAL lock_timeout = '500ms'");
            $rival($admin);
        });
    } catch (QueryException $e) {
        if (($e->errorInfo[0] ?? null) === '55P03') {   // lock_not_available
            return true;
        }

        throw $e;
    }

    return false;
}

/** Run $rival once, from inside the first statement of the app's connection that $pattern matches. */
function pduDuring(string $pattern, Closure $rival): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($pattern, $rival, &$done): void {
        if (! $done && $query->connectionName !== 'pgsql_admin' && preg_match($pattern, trim($query->sql)) === 1) {
            $done = true;
            $rival();
        }
    });
}

it('keeps a file from being deleted for good between the row being written and the save’s end', function (): void {
    $held = null;
    pduDuring('/^insert into mediables/', function () use (&$held): void {
        $held = pduLockedOut(fn ($admin) => $admin->table('media')->where('id', $this->file->id)->lockForUpdate()->value('id'));
    });
    app(Tenancy::class)->enter(1, fn () => $this->product->translations()->firstOrFail()->update(['description' => $this->html]));

    expect($held)->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('mediables')->where('collection', 'description')->value('media_id'))->toBe($this->file->id)
        // the save is over: the file can be had again
        ->and(pduLockedOut(fn ($admin) => $admin->table('media')->where('id', $this->file->id)->lockForUpdate()->value('id')))->toBeFalse();
});

it('makes the save wait for a delete for good that is not over, and makes no row for the file then', function (): void {
    $admin = DB::connection('pgsql_admin');
    $save = fn () => app(Tenancy::class)->enter(1, function (): void {
        DB::statement("set local lock_timeout = '500ms'");
        $this->product->translations()->firstOrFail()->update(['description' => $this->html]);
    });

    $admin->beginTransaction();
    // should the save ever wait without end, the holder is cut off
    $admin->statement("set local idle_in_transaction_session_timeout = '15s'");
    try {
        $admin->table('media')->where('id', $this->file->id)->delete();
        expect($save)->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $admin->commit();
    }

    $save();
    expect($admin->table('mediables')->where('collection', 'description')->exists())->toBeFalse()
        ->and($admin->table('product_translations')->where('product_id', $this->product->id)->value('description'))->toBe($this->html);
});

it('holds a product against a save from before the command reads its descriptions until its rows are written', function (string $moment): void {
    DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $this->product->id)->update(['description' => $this->html]);
    $held = null;
    pduDuring($moment, function () use (&$held): void {
        // the lock a save takes (ProductSearchWords::lock)
        $held = pduLockedOut(fn ($admin) => $admin->select('select sku from products where id = ? for no key update', [$this->product->id]));
    });

    expect(Artisan::call('catalog:description-usage', ['--apply' => true, '--site' => 1]))->toBe(0)
        ->and($held)->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('mediables')->where('collection', 'description')->count())->toBe(1)
        ->and(pduLockedOut(fn ($admin) => $admin->select('select sku from products where id = ? for no key update', [$this->product->id])))->toBeFalse();
})->with([
    'the descriptions are read' => '/^select product_id, locale, description from product_translations/',
    'the rows are written' => '/^insert into mediables/',
]);

it('holds no product in a dry run', function (): void {
    $held = null;
    pduDuring('/^select product_id, locale, description from product_translations/', function () use (&$held): void {
        $held = pduLockedOut(fn ($admin) => $admin->select('select sku from products where id = ? for no key update', [$this->product->id]));
    });

    expect(Artisan::call('catalog:description-usage', ['--site' => 1]))->toBe(0)->and($held)->toBeFalse();
});
